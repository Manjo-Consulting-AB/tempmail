<?php

declare(strict_types=1);

/**
 * Regression coverage for the canonical Email Storage service and the ingestion
 * adapters migrated onto it (#197, epic #169 step 9/10).
 *
 * Run with:  php tests/email_storage_test.php
 *
 * Exits 0 when every check passes, 1 otherwise. No database, no network, no
 * credentials and no IMAP server are needed: the harness in
 * tests/lib/email_storage_harness.php brings a SQLite database and a throwaway
 * docroot holding copies of the shipped code.
 *
 * What is under test is the shipped code, not a restatement of it:
 *
 *   - sections 1–7b call the real EmailStorage::store() (the probe docroot's
 *     copy, so its attachments/ is the throwaway one) against a real PDO;
 *   - section 9 runs parse.php as the separate CLI process production runs it
 *     as, and asserts its exit code and its streams: the pipe target must print
 *     nothing at all, because Exim turns any output into a bounce;
 *   - section 11 scans the repository itself and asserts that the two
 *     ingestion INSERTs exist in the Email Storage service and nowhere else,
 *     which is the invariant the #199 audit established.
 *
 * The two dialect stand-ins the harness installs (TIMESTAMPDIFF and the
 * information_schema probe) are documented there; the SQL that uses them is
 * shipped verbatim.
 */

$msRepoRoot = dirname(__DIR__);

// Same guard the check_*.php scripts use, plus the one extension this suite
// cannot do without: it brings its own SQLite database so that it can run
// without MySQL, but there is no second choice of driver to fall back on.
if (php_sapi_name() !== 'cli') {
    fwrite(STDERR, "This script is intended to be run from the CLI.\n");
    exit(1);
}
if (!extension_loaded('pdo_sqlite')) {
    fwrite(STDERR, "This suite needs the pdo_sqlite extension (it brings its own SQLite database so it needs no MySQL).\n");
    exit(1);
}

// The service files answer a direct HTTP request with a 403 unless this is
// defined — the guard that keeps them from being endpoints. Defining it is what
// a real entrypoint does before it loads them.
if (!defined('TEMPMAIL_APP')) {
    define('TEMPMAIL_APP', true);
}

require __DIR__ . '/lib/email_storage_harness.php';

// What is in the repository's own attachments/ before anything runs. Asserted
// unchanged at the end: every file this suite creates belongs in the throwaway
// docroot, and the probe's copies exist precisely so that stays true.
$msRepoAttachmentsBefore = ms_test_storage_files($msRepoRoot);

$msProbe = ms_test_storage_probe_build($msRepoRoot);

// The retention-hold library (epic #369, step 3/5) sits at the repository root
// and EmailStorage loads it through dirname(__DIR__). Stage it beside the probe
// copies — the same way the harness stages the service itself — so both this
// process and parse.php's subprocess resolve the same file.
if (!copy($msRepoRoot . '/retention_hold.php', $msProbe . '/retention_hold.php')) {
    throw new RuntimeException('Could not copy retention_hold.php into the storage probe docroot');
}
$msSqlite = ms_test_storage_sqlite($msProbe);

// Global scope on purpose: the stub config.php's $config/$pdo have to land in
// the global scope, exactly as the real config.php's do when a page requires it.
// Everything the code under test reaches for as a global — logMessage,
// proUserIsPro, tableHasColumn, sanitizeLocalPart, updateStat, $config — is
// defined by it.
$GLOBALS['MS_TEST_SQLITE'] = $msSqlite;
require $msProbe . '/config.php';

// The suite's own connection to the same file, with the MySQL dialect the
// shipped SQL expects. Assigning it to $pdo is what points the globals above at
// this connection, as the Pushover suite does.
$pdo = ms_test_storage_db($msSqlite);

// retention_holds (migrate_retention_holds.php, epic #369), translated to
// SQLite. The shared harness schema predates the table, so the suite that
// exercises the hold brings it — created here, in the same database the
// service and parse.php's subprocess both open.
$pdo->exec(<<<'SQL'
CREATE TABLE retention_holds (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    pro_user_id INTEGER NOT NULL,
    started_at TEXT NOT NULL,
    ends_at TEXT NOT NULL,
    ended_at TEXT NULL
);
SQL);

// The classes under test are the probe docroot's copies: EmailStorage resolves
// attachments/ from its own __DIR__, so loading the repository's own class would
// write this suite's attachment files into the repository.
require_once $msProbe . '/EmailStorage/EmailStorage.php';
require_once $msProbe . '/EmailStorage/PostStorageWebhooks.php';
require_once $msProbe . '/php_imap_processor.php';

// Even a fatal mid-suite leaves nothing behind in /tmp.
register_shutdown_function(static function () use ($msProbe): void {
    ms_test_cleanup($msProbe);
});

$msStorage = new EmailStorage($pdo, true);

/** Store one fixture email; $overrides are ms_test_incoming()'s fields. */
$msStore = static function (array $overrides = [], array $options = []) use ($msStorage): StorageResult {
    return $msStorage->store(ms_test_incoming($overrides), $options);
};

/** The row store() reported, as an array (empty when the id is unusable). */
$msRowOf = static function (?StorageResult $result) use ($pdo): array {
    if ($result === null || $result->storedEmailId === null) {
        return [];
    }
    return ms_test_stored_email($pdo, $result->storedEmailId) ?? [];
};

$msAddress = static fn(string $localPart): string => $localPart . '@' . MS_TEST_EMAIL_DOMAIN;

echo "Mail Shield — Email Storage service and ingestion adapters (#197)\n";
echo "probe docroot: {$msProbe}\n";
echo 'MIME parser staged: ' . (ms_test_has_mime_parser() ? 'yes (composer install found)' : 'no (composer install has not been run)') . "\n";

// ---------------------------------------------------------------------
// Fixtures
// ---------------------------------------------------------------------

$msProUser = ms_test_seed_user($pdo, 'storer@example.com', 'pro');
ms_test_set_ttl($pdo, $msProUser, 3);

$msProLocal = 'store0001';
$msProAddress = ms_test_seed_address($pdo, $msProLocal, ['pro_user_id' => $msProUser, 'is_personal' => 1]);

// A temporary address: no owner, so the retention comes from the address itself.
$msFreeLocal = 'store0002';
$msFreeAddress = ms_test_seed_address($pdo, $msFreeLocal, ['pro_user_id' => null, 'is_personal' => 0]);
$msFreeExpiry = ms_test_address_expiry($pdo, $msFreeAddress);

$msReceived = new DateTimeImmutable('2026-09-20 12:00:00');

// ---------------------------------------------------------------------
// 1. Successful persistence
// ---------------------------------------------------------------------

ms_test_section('1. Successful email persistence');

$msBefore = ms_test_count($pdo, 'stored_emails');
$msResult = $msStore([
    'toAddress' => $msAddress($msProLocal),
    'receivedAt' => $msReceived,
    'fromAddress' => 'sender@example.com',
    'subject' => 'Stored fixture',
    'bodyText' => 'Plain body.',
    'bodyHtml' => '<p>Plain body.</p>',
    'tempEmailId' => $msProAddress,
    'proUserId' => $msProUser,
]);

ms_test_check('1a. store() reports the email as stored', $msResult->isStored(), 'status=' . $msResult->status);
ms_test_check(
    '1b. store() returns the id of the new row',
    is_int($msResult->storedEmailId) && $msResult->storedEmailId > 0,
    'storedEmailId=' . ms_test_dump($msResult->storedEmailId)
);
ms_test_check('1c. the call added exactly one stored_emails row', ms_test_count($pdo, 'stored_emails') === $msBefore + 1);
ms_test_check('1d. the reported row is readable', $msRowOf($msResult) !== []);

$msRow = $msRowOf($msResult);
ms_test_same('1e. recipient is stored as the full address', $msAddress($msProLocal), $msRow['to_address'] ?? null);
ms_test_same('1f. sender is stored as the adapter supplied it', 'sender@example.com', $msRow['from_address'] ?? null);
ms_test_same('1g. subject is stored', 'Stored fixture', $msRow['subject'] ?? null);
ms_test_same('1h. both bodies are stored as the adapter sanitized them', ['Plain body.', '<p>Plain body.</p>'], [$msRow['body_text'] ?? null, $msRow['body_html'] ?? null]);
ms_test_same('1i. received_at is formatted from the DTO timestamp', '2026-09-20 12:00:00', $msRow['received_at'] ?? null);
ms_test_same('1j. temp_email_id links the row to the address', $msProAddress, (int) ($msRow['temp_email_id'] ?? 0));
ms_test_same(
    '1k. a Pro address is retained for pro_users.address_ttl_days from received_at',
    '2026-09-23 12:00:00',
    $msRow['expires_at'] ?? null
);

// Persistence-time normalization: the value a duplicate check compares is the
// value the row receives.
$msRow = $msRowOf($msStore([
    'toAddress' => $msAddress($msProLocal),
    'receivedAt' => $msReceived,
    'fromAddress' => null,
    'subject' => '',
    'bodyText' => null,
    'tempEmailId' => $msProAddress,
    'proUserId' => $msProUser,
]));
ms_test_same('1l. an absent sender is stored as an empty string', '', $msRow['from_address'] ?? null);
ms_test_same('1m. an empty subject becomes (no subject)', '(no subject)', $msRow['subject'] ?? null);
ms_test_same('1n. an absent body stays NULL rather than becoming empty', null, $msRow['body_text'] ?? null);

// Retention for an address no Pro account owns: the address' own expiry.
$msRow = $msRowOf($msStore([
    'toAddress' => $msAddress($msFreeLocal),
    'receivedAt' => $msReceived,
    'tempEmailId' => $msFreeAddress,
]));
ms_test_same('1o. a temporary address keeps its own expiry', $msFreeExpiry, $msRow['expires_at'] ?? null);
ms_test_same('1p. temp_email_id is still the address row', $msFreeAddress, (int) ($msRow['temp_email_id'] ?? 0));
ms_test_same('1q. emails_processed counts every stored email', 3, ms_test_stat($pdo, 'emails_processed'));

// Pro has ended but the account's longer window is still stored: the mail gets
// the one-day window of an account without Pro.
$msLapsedUser = ms_test_seed_user($pdo, 'lapsed@example.com', 'pro');
ms_test_set_ttl($pdo, $msLapsedUser, 7);
$pdo->prepare('UPDATE pro_users SET pro_expires_at = ? WHERE id = ?')->execute([date('Y-m-d H:i:s', time() - 3600), $msLapsedUser]);
$msLapsedAddress = ms_test_seed_address($pdo, 'lapsed0001', ['pro_user_id' => $msLapsedUser, 'is_personal' => 1]);
$msRow = $msRowOf($msStore([
    'toAddress' => $msAddress('lapsed0001'),
    'receivedAt' => $msReceived,
    'tempEmailId' => $msLapsedAddress,
    'proUserId' => $msLapsedUser,
]));
ms_test_same('1q2. a stored address_ttl_days above one day does not apply once Pro has ended', '2026-09-21 12:00:00', $msRow['expires_at'] ?? null);

// The Message-ID (#229): the adapter hands it over as it arrived and the service
// normalizes it before it reaches the row. One row per case, so a stored NULL
// and a stored value are told apart by the column itself.
$msStoredMessageId = static function (?string $messageId) use ($msStorage, $pdo, $msAddress, $msProLocal, $msReceived): ?string {
    $result = $msStorage->store(new IncomingEmail(
        toAddress: $msAddress($msProLocal),
        receivedAt: $msReceived,
        messageId: $messageId,
    ));
    $row = $result->storedEmailId !== null ? ms_test_stored_email($pdo, $result->storedEmailId) : null;

    return $row['message_id'] ?? null;
};

ms_test_same(
    '1r. one pair of angle brackets is stripped from the stored Message-ID',
    'abc.123@example.com',
    $msStoredMessageId('<abc.123@example.com>')
);
ms_test_same('1s. the whitespace around a Message-ID is trimmed', 'xyz@example.com', $msStoredMessageId('  xyz@example.com  '));
ms_test_same('1t. an absent Message-ID is stored as NULL', null, $msStoredMessageId(null));
ms_test_same('1u. an empty pair of angle brackets is not an id', null, $msStoredMessageId('<>'));
ms_test_same('1v. a value longer than the column holds is stored as NULL', null, $msStoredMessageId(str_repeat('a', 300)));
ms_test_same('1w. a value containing a space is stored as NULL', null, $msStoredMessageId('has space@example.com'));

// ---------------------------------------------------------------------
// 2. Successful attachment persistence
// ---------------------------------------------------------------------

ms_test_section('2. Successful attachment persistence');

$msAttachmentBytes = 'attachment bytes';
$msResult = $msStore([
    'toAddress' => $msAddress($msProLocal),
    'receivedAt' => $msReceived,
    'attachments' => [new EmailAttachment('report.txt', $msAttachmentBytes, 'text/plain', 'cid-1')],
]);
$msRow = $msRowOf($msResult);
$msAttachments = ms_test_attachment_rows($pdo, (int) $msResult->storedEmailId);

ms_test_same('2a. a stored attachment is not a warning', [], $msResult->attachmentWarnings);
ms_test_check('2b. the attachment has one email_attachments row', count($msAttachments) === 1, 'rows=' . count($msAttachments));
ms_test_same('2c. the filename is stored as supplied', 'report.txt', $msAttachments[0]['filename'] ?? null);
ms_test_same(
    '2d. file_path is the attachments/ relative path the download endpoints resolve',
    'attachments/' . basename((string) ($msAttachments[0]['file_path'] ?? '')),
    $msAttachments[0]['file_path'] ?? null
);
ms_test_check(
    '2e. the file exists at that path inside the docroot',
    is_file($msProbe . '/' . (string) ($msAttachments[0]['file_path'] ?? 'x')),
    'missing ' . (string) ($msAttachments[0]['file_path'] ?? '')
);
ms_test_same(
    '2f. the stored file holds the attachment bytes',
    $msAttachmentBytes,
    (string) @file_get_contents($msProbe . '/' . (string) ($msAttachments[0]['file_path'] ?? 'x'))
);
ms_test_same('2g. mime_type is stored', 'text/plain', $msAttachments[0]['mime_type'] ?? null);
ms_test_same('2h. file_size is the byte length of the data', strlen($msAttachmentBytes), (int) ($msAttachments[0]['file_size'] ?? -1));
ms_test_same('2i. content_id is stored, so an inline cid: reference still resolves', 'cid-1', $msAttachments[0]['content_id'] ?? null);
ms_test_same('2j. attachments_processed counts the stored attachment', 1, ms_test_stat($pdo, 'attachments_processed'));
ms_test_check('2k. the attachment is linked to its email row', $msRow !== [] && (int) ($msAttachments[0]['email_id'] ?? 0) === (int) $msResult->storedEmailId);

// A filename the storage layer has to sanitize for the filesystem, but must
// keep for the user: the disk name and the stored name have parted ways (#219).
$msResult = $msStore([
    'toAddress' => $msAddress($msProLocal),
    'receivedAt' => $msReceived,
    'attachments' => [new EmailAttachment('we ird/na me.txt', 'x', null, null)],
]);
$msAttachments = ms_test_attachment_rows($pdo, (int) $msResult->storedEmailId);
ms_test_same('2l. a supplied path is dropped and the name is otherwise kept for display', 'na me.txt', $msAttachments[0]['filename'] ?? null);
ms_test_check(
    '2l2. the disk name is still sanitized, so file_path is unchanged',
    str_ends_with((string) ($msAttachments[0]['file_path'] ?? ''), '_we_ird_na_me.txt'),
    'file_path=' . (string) ($msAttachments[0]['file_path'] ?? '')
);

// A multibyte name survives verbatim for display; the disk name still folds
// every non-ASCII byte to one underscore each.
$msMultibyteName = 'Offert ÅÄÖ.pdf';
$msResult = $msStore([
    'toAddress' => $msAddress($msProLocal),
    'receivedAt' => $msReceived,
    'attachments' => [new EmailAttachment($msMultibyteName, 'x', null, null)],
]);
$msAttachments = ms_test_attachment_rows($pdo, (int) $msResult->storedEmailId);
ms_test_same('2m. a multibyte filename is stored as the sender wrote it', $msMultibyteName, $msAttachments[0]['filename'] ?? null);
ms_test_check(
    '2m2. the disk name still folds each multibyte character to underscores',
    str_ends_with((string) ($msAttachments[0]['file_path'] ?? ''), '_' . preg_replace('/[^A-Za-z0-9._-]/', '_', $msMultibyteName)),
    'file_path=' . (string) ($msAttachments[0]['file_path'] ?? '')
);

// Control characters cannot reach a header, so they are stripped.
$msResult = $msStore([
    'toAddress' => $msAddress($msProLocal),
    'receivedAt' => $msReceived,
    'attachments' => [new EmailAttachment("a\tb\x00.txt", 'x', null, null)],
]);
$msAttachments = ms_test_attachment_rows($pdo, (int) $msResult->storedEmailId);
ms_test_same('2n. control characters are stripped from the stored filename', 'ab.txt', $msAttachments[0]['filename'] ?? null);

// ---------------------------------------------------------------------
// 3. The duplicate rule: opt-in, and off by default
// ---------------------------------------------------------------------

ms_test_section('3. Duplicate submission (#191 rule): opt-in, off by default');

$msNoCheck = [
    'toAddress' => $msAddress($msProLocal),
    'receivedAt' => $msReceived,
    'fromAddress' => 'duplicate@example.com',
    'subject' => 'No-check fixture',
];
$msFirst = $msStore($msNoCheck);
$msSecond = $msStore($msNoCheck);
ms_test_check('3a. with the option off, the second identical message is stored too', $msFirst->isStored() && $msSecond->isStored(), 'statuses=' . $msFirst->status . '/' . $msSecond->status);
ms_test_same('3b. with the option off, both rows are there', 2, ms_test_count($pdo, 'stored_emails', 'subject = ?', ['No-check fixture']));

$msOptIn = [EmailStorage::OPTION_DETECT_DUPLICATES => true];
$msDuplicateSubject = 'Opt-in fixture';
$msFirst = $msStore(array_merge($msNoCheck, ['subject' => $msDuplicateSubject]), $msOptIn);
ms_test_check('3c. with the option on, the first message is stored', $msFirst->isStored(), 'status=' . $msFirst->status);

$msFilesBefore = count(ms_test_storage_files($msProbe));
$msStatsBefore = ms_test_stat($pdo, 'emails_processed');
$msSecond = $msStore(array_merge($msNoCheck, ['subject' => $msDuplicateSubject, 'attachments' => [new EmailAttachment('dupe.txt', 'x', null, null)]]), $msOptIn);
ms_test_same('3d. with the option on, the second identical message is a duplicate', StorageResult::STATUS_DUPLICATE, $msSecond->status);
ms_test_same('3e. a duplicate reports no stored row id', null, $msSecond->storedEmailId);
ms_test_same('3f. a duplicate writes no row', 1, ms_test_count($pdo, 'stored_emails', 'subject = ?', [$msDuplicateSubject]));
ms_test_same('3g. a duplicate writes no attachment file', $msFilesBefore, count(ms_test_storage_files($msProbe)));
ms_test_same('3h. a duplicate moves no statistic', $msStatsBefore, ms_test_stat($pdo, 'emails_processed'));

$msLater = $msStore(array_merge($msNoCheck, ['subject' => $msDuplicateSubject, 'receivedAt' => $msReceived->modify('+10 minutes')]), $msOptIn);
ms_test_check('3i. the rule is a five-minute window: the same message ten minutes later is stored', $msLater->isStored(), 'status=' . $msLater->status);
$msOtherSubject = $msStore(array_merge($msNoCheck, ['subject' => 'Opt-in fixture, other subject']), $msOptIn);
ms_test_check('3j. the rule keys on the subject: a different one is stored', $msOtherSubject->isStored(), 'status=' . $msOtherSubject->status);
$msOtherSender = $msStore(array_merge($msNoCheck, ['subject' => $msDuplicateSubject, 'fromAddress' => 'another@example.com']), $msOptIn);
ms_test_check('3k. the rule keys on the sender: a different one is stored', $msOtherSender->isStored(), 'status=' . $msOtherSender->status);

// The exact rule (#212, step 18) is a second, separate option: a row with the
// same recipient and the same normalized Message-ID already stored makes the
// message a duplicate. It is what keeps a redelivery — the pipe exits 75 and
// Exim retries the same message — from being stored twice.
//
// ms_test_incoming() carries no Message-ID, so these checks build their DTOs
// directly, the way section 1 does for the normalization cases.
$msMessageIdOption = [EmailStorage::OPTION_DEDUPLICATE_MESSAGE_ID => true];
$msRedeliveredId = 'redelivered.1@example.com';

/** Store one fixture for $localPart carrying $messageId, under $options. */
$msStoreMessaged = static function (string $localPart, ?string $messageId, string $subject, array $options) use ($msStorage, $msReceived, $msAddress): StorageResult {
    return $msStorage->store(new IncomingEmail(
        toAddress: $msAddress($localPart),
        receivedAt: $msReceived,
        fromAddress: 'sender@example.com',
        subject: $subject,
        messageId: $messageId,
    ), $options);
};

$msFirst = $msStoreMessaged($msProLocal, $msRedeliveredId, 'Message-ID fixture', $msMessageIdOption);
ms_test_check('3l. with the Message-ID rule on, the first delivery is stored', $msFirst->isStored(), 'status=' . $msFirst->status);

$msFilesBefore = count(ms_test_storage_files($msProbe));
$msStatsBefore = ms_test_stat($pdo, 'emails_processed');
$msSecond = $msStoreMessaged($msProLocal, $msRedeliveredId, 'Message-ID fixture', $msMessageIdOption);
ms_test_same('3m. the same Message-ID to the same recipient is a duplicate', StorageResult::STATUS_DUPLICATE, $msSecond->status);
ms_test_same('3n. a duplicate reports no stored row id', null, $msSecond->storedEmailId);
ms_test_same(
    '3o. exactly one row carries that Message-ID for that recipient',
    1,
    ms_test_count($pdo, 'stored_emails', 'to_address = ? AND message_id = ?', [$msAddress($msProLocal), $msRedeliveredId])
);
ms_test_same('3o2. a duplicate moves no statistic', $msStatsBefore, ms_test_stat($pdo, 'emails_processed'));
ms_test_same('3o3. a duplicate writes no attachment file', $msFilesBefore, count(ms_test_storage_files($msProbe)));

// Scoped per recipient on purpose: one message sent to two of our addresses is
// stored for both.
$msElsewhere = $msStoreMessaged($msFreeLocal, $msRedeliveredId, 'Message-ID fixture', $msMessageIdOption);
ms_test_check('3p. the same Message-ID for another recipient is stored', $msElsewhere->isStored(), 'status=' . $msElsewhere->status);
ms_test_same(
    '3q. so two rows carry that Message-ID, one per recipient',
    2,
    ms_test_count($pdo, 'stored_emails', 'message_id = ?', [$msRedeliveredId])
);

// A message with no usable Message-ID is never a duplicate: the rule keys on a
// value, and NULL is not one.
$msNoId = $msStoreMessaged($msProLocal, null, 'No Message-ID fixture', $msMessageIdOption);
$msNoIdAgain = $msStoreMessaged($msProLocal, null, 'No Message-ID fixture', $msMessageIdOption);
ms_test_check('3r. with no Message-ID, both deliveries are stored', $msNoId->isStored() && $msNoIdAgain->isStored(), 'statuses=' . $msNoId->status . '/' . $msNoIdAgain->status);
ms_test_same(
    '3s. and both rows are there, with a NULL Message-ID',
    2,
    ms_test_count($pdo, 'stored_emails', 'subject = ? AND message_id IS NULL', ['No Message-ID fixture'])
);

// Off by default: without the option the same Message-ID writes a second row,
// which is what the service did before this rule existed.
$msOffFirst = $msStoreMessaged($msProLocal, 'off-by-default@example.com', 'Message-ID off fixture', []);
$msOffSecond = $msStoreMessaged($msProLocal, 'off-by-default@example.com', 'Message-ID off fixture', []);
ms_test_check('3t. with the option off, the same Message-ID is stored twice', $msOffFirst->isStored() && $msOffSecond->isStored(), 'statuses=' . $msOffFirst->status . '/' . $msOffSecond->status);
ms_test_same(
    '3u. and both rows are there',
    2,
    ms_test_count($pdo, 'stored_emails', 'message_id = ?', ['off-by-default@example.com'])
);

// ---------------------------------------------------------------------
// 4. Invalid / rejected input
// ---------------------------------------------------------------------

ms_test_section('4. Invalid and rejected input');

$msBefore = ms_test_count($pdo, 'stored_emails');
$msBadRecipients = [
    'not-an-address',
    'store0001@',
    'bad!part@manjo.me',
    str_repeat('a', 65) . '@manjo.me',
];
foreach ($msBadRecipients as $msBad) {
    $msResult = $msStore(['toAddress' => $msBad, 'receivedAt' => $msReceived]);
    ms_test_same('4a. rejected: ' . $msBad, StorageResult::STATUS_REJECTED, $msResult->status);
}
ms_test_same('4b. no row was written for any unusable recipient', $msBefore, ms_test_count($pdo, 'stored_emails'));
ms_test_check('4c. a rejection carries a diagnostic message', $msResult->message !== null && $msResult->message !== '', 'message=' . ms_test_dump($msResult->message));

// The recipient gate is opt-in: with it off, an unknown address still stores
// the message with no ownership, which is what the IMAP path and the Python
// fallback have always done.
$msUnknown = $msStore(['toAddress' => $msAddress('unknown99'), 'receivedAt' => $msReceived]);
ms_test_check('4d. with the gate off, an unknown recipient is stored anyway', $msUnknown->isStored(), 'status=' . $msUnknown->status);
$msRow = $msRowOf($msUnknown);
ms_test_same('4e. an unknown recipient leaves temp_email_id NULL', null, $msRow['temp_email_id'] ?? null);

$msGate = [EmailStorage::OPTION_REJECT_UNKNOWN_RECIPIENT => true];
$msUnknown = $msStore(['toAddress' => $msAddress('unknown99'), 'receivedAt' => $msReceived], $msGate);
ms_test_same('4f. with the gate on, an unknown recipient is rejected', StorageResult::STATUS_REJECTED, $msUnknown->status);

$msExpiredLocal = 'store0004';
$msExpiredAddress = ms_test_seed_address($pdo, $msExpiredLocal, ['pro_user_id' => $msProUser, 'is_personal' => 1]);
ms_test_expire_address($pdo, $msExpiredAddress);
$msExpired = $msStore(['toAddress' => $msAddress($msExpiredLocal), 'receivedAt' => $msReceived], $msGate);
ms_test_same('4g. with the gate on, an expired recipient is rejected', StorageResult::STATUS_REJECTED, $msExpired->status);

$msLive = $msStore(['toAddress' => $msAddress($msProLocal), 'receivedAt' => $msReceived], $msGate);
ms_test_check('4h. with the gate on, a live recipient is still stored', $msLive->isStored(), 'status=' . $msLive->status);

// ---------------------------------------------------------------------
// 5. Database failure and rollback
// ---------------------------------------------------------------------

ms_test_section('5. Database failure and rollback');

$msFailTrigger = 'ms_test_fail_stored_emails';
$pdo->exec("CREATE TRIGGER {$msFailTrigger} BEFORE INSERT ON stored_emails BEGIN SELECT RAISE(ABORT, 'probe: forced stored_emails failure'); END");

$msBefore = ms_test_count($pdo, 'stored_emails');
$msStatsBefore = ms_test_stat($pdo, 'emails_processed');
$msFilesBefore = count(ms_test_storage_files($msProbe));

$msResult = $msStore([
    'toAddress' => $msAddress($msProLocal),
    'receivedAt' => $msReceived,
    'attachments' => [new EmailAttachment('never.txt', 'x', null, null)],
]);

$msLeftTransactionOpen = $pdo->inTransaction();
if ($msLeftTransactionOpen) {
    // So the rest of the suite can still run; asserted below, not swallowed.
    $pdo->rollBack();
}
$pdo->exec("DROP TRIGGER {$msFailTrigger}");

ms_test_same('5a. a failed insert is reported as failed, not as a verdict about the message', StorageResult::STATUS_FAILED, $msResult->status);
ms_test_same('5b. a failed insert reports no stored row id', null, $msResult->storedEmailId);
ms_test_same('5c. a failed insert wrote no row', $msBefore, ms_test_count($pdo, 'stored_emails'));
ms_test_check('5d. the service rolled its own transaction back instead of leaving it open', $msLeftTransactionOpen === false);
ms_test_same('5e. a failed insert attempts no attachment', $msFilesBefore, count(ms_test_storage_files($msProbe)));
ms_test_same('5f. a failed insert moves no statistic', $msStatsBefore, ms_test_stat($pdo, 'emails_processed'));

$msResult = $msStore(['toAddress' => $msAddress($msProLocal), 'receivedAt' => $msReceived]);
ms_test_check('5g. storage works again once the database does', $msResult->isStored(), 'status=' . $msResult->status);

// ---------------------------------------------------------------------
// 6. Attachment failure: the email is kept, the attachment leaves nothing
// ---------------------------------------------------------------------

ms_test_section('6. Attachment persistence failure (#191 semantics)');

$msFailAttachment = 'ms_test_fail_attachment';
$pdo->exec("CREATE TRIGGER {$msFailAttachment} BEFORE INSERT ON email_attachments WHEN NEW.filename = 'broken.txt' BEGIN SELECT RAISE(ABORT, 'probe: forced attachment failure'); END");

$msFilesBefore = count(ms_test_storage_files($msProbe));
$msStatsBefore = ms_test_stat($pdo, 'attachments_processed');
ms_test_forget_logs();

$msResult = $msStore([
    'toAddress' => $msAddress($msProLocal),
    'receivedAt' => $msReceived,
    'attachments' => [
        new EmailAttachment('good.txt', 'good bytes', 'text/plain', null),
        new EmailAttachment('broken.txt', 'broken bytes', 'text/plain', null),
    ],
]);

$pdo->exec("DROP TRIGGER {$msFailAttachment}");

ms_test_check('6a. the email is stored even though one attachment failed', $msResult->isStored(), 'status=' . $msResult->status);
ms_test_check('6b. the failing attachment is reported as a warning', count($msResult->attachmentWarnings) === 1, ms_test_dump($msResult->attachmentWarnings));
ms_test_check(
    '6c. the warning names the attachment that failed',
    str_contains((string) ($msResult->attachmentWarnings[0] ?? ''), 'broken.txt'),
    ms_test_dump($msResult->attachmentWarnings)
);
$msRow = $msRowOf($msResult);
ms_test_check('6d. the email row is there', $msRow !== []);
$msAttachments = ms_test_attachment_rows($pdo, (int) $msResult->storedEmailId);
ms_test_same('6e. only the attachment that succeeded has a row', ['good.txt'], array_column($msAttachments, 'filename'));
ms_test_same(
    '6f. the failed attachment left no file behind, and the good one did',
    $msFilesBefore + 1,
    count(ms_test_storage_files($msProbe))
);
ms_test_check(
    '6g. the surviving file is the successful attachment',
    (string) @file_get_contents($msProbe . '/' . (string) ($msAttachments[0]['file_path'] ?? 'x')) === 'good bytes'
);
ms_test_same('6h. only the stored attachment is counted', $msStatsBefore + 1, ms_test_stat($pdo, 'attachments_processed'));
ms_test_check('6i. the failure is logged as a warning', ms_test_logged('kept an email whose attachment failed'));

// The same thing with a transaction the *caller* opened: the service joins it
// instead of opening a second one, and the attachment still rolls back on its
// own without taking the email with it.
$pdo->exec("CREATE TRIGGER {$msFailAttachment} BEFORE INSERT ON email_attachments WHEN NEW.filename = 'broken.txt' BEGIN SELECT RAISE(ABORT, 'probe: forced attachment failure'); END");
$msFilesBefore = count(ms_test_storage_files($msProbe));

$pdo->beginTransaction();
$msResult = $msStore([
    'toAddress' => $msAddress($msProLocal),
    'receivedAt' => $msReceived,
    'subject' => 'Caller transaction fixture',
    'attachments' => [new EmailAttachment('broken.txt', 'broken bytes', 'text/plain', null)],
]);
$msStillInCallersTransaction = $pdo->inTransaction();
$pdo->commit();
$pdo->exec("DROP TRIGGER {$msFailAttachment}");

ms_test_check('6j. the service leaves the caller to commit its own transaction', $msStillInCallersTransaction && !$pdo->inTransaction());
ms_test_check('6k. the email row survives the commit made by the caller', $msRowOf($msResult) !== []);
ms_test_same(
    '6l. the failed attachment has no row even inside a caller transaction',
    [],
    ms_test_attachment_rows($pdo, (int) $msResult->storedEmailId)
);
ms_test_same('6m. and no file', $msFilesBefore, count(ms_test_storage_files($msProbe)));

// ---------------------------------------------------------------------
// 7. Post-storage listeners
// ---------------------------------------------------------------------

ms_test_section('7. Post-storage processing');

$msContexts = [];
$msListenerStorage = new EmailStorage($pdo, true);
$msListenerStorage->onStored(static function (array $stored): void {
    throw new RuntimeException('probe: forced listener failure');
});
$msListenerStorage->onStored(static function (array $stored) use (&$msContexts): void {
    $msContexts[] = $stored;
});

ms_test_forget_logs();
$msResult = $msListenerStorage->store(ms_test_incoming([
    'toAddress' => $msAddress($msProLocal),
    'receivedAt' => $msReceived,
    'subject' => 'Listener fixture',
]), []);

ms_test_check('7a. a throwing listener does not roll the stored email back', $msResult->isStored() && $msRowOf($msResult) !== [], 'status=' . $msResult->status);
ms_test_check('7b. the listener after the failing one still ran', count($msContexts) === 1, 'runs=' . count($msContexts));
ms_test_check('7c. the listener failure is logged as a warning', ms_test_logged('post-storage listener failed'));
ms_test_same(
    '7d. a listener receives the values the service wrote',
    [
        'to_address' => $msAddress($msProLocal),
        'subject' => 'Listener fixture',
        'temp_email_id' => $msProAddress,
        'pro_user_id' => $msProUser,
    ],
    array_intersect_key($msContexts[0] ?? [], array_flip(['to_address', 'subject', 'temp_email_id', 'pro_user_id']))
);

// The one consumer that exists: the Pro webhook listener, registered on the
// service, queuing for a Pro address the same way the paths always did.
// Routing is per hook and per address since epic #251, and dispatch queues
// nothing without its schema — so the consumer needs the routing tables and a
// link from the hook to the address it should fire for.
if (!tableHasColumn('pro_webhook_addresses', 'webhook_id')) {
    $pdo->exec(ms_test_webhook_address_schema());
}

$msHookId = ms_test_seed_webhook($pdo, $msProUser, 'pushover', 'all', 'Probe Pushover');
$msNotifyLocal = 'store0007';
$msNotifyAddress = ms_test_seed_address($pdo, $msNotifyLocal, ['pro_user_id' => $msProUser, 'is_personal' => 1]);
$msLinkNotify = $pdo->prepare('INSERT INTO pro_webhook_addresses (webhook_id, temp_email_id, created_at) VALUES (?, ?, ?)');
$msLinkNotify->execute([$msHookId, $msNotifyAddress, date('Y-m-d H:i:s')]);

$msConsumerStorage = new EmailStorage($pdo, true);
PostStorageWebhooks::attach($msConsumerStorage, $config, $pdo, true);
$msResult = $msConsumerStorage->store(ms_test_incoming([
    'toAddress' => $msAddress($msNotifyLocal),
    'receivedAt' => $msReceived,
]), []);

ms_test_check('7e. the webhook consumer runs through the service for a stored email', $msResult->isStored(), 'status=' . $msResult->status);
ms_test_same('7f. the Pushover webhook linked to this address is queued', 1, ms_test_deliveries($pdo, $msProUser)[$msHookId] ?? 0);

$msConsumerStorage->store(ms_test_incoming([
    'toAddress' => $msAddress($msProLocal),
    'receivedAt' => $msReceived,
]), []);
ms_test_same(
    '7g. Pushover stays opt-in per address through the service',
    1,
    ms_test_deliveries($pdo, $msProUser)[$msHookId] ?? 0
);

// ---------------------------------------------------------------------
// 7b. Mailbox quota (MailboxQuota)
// ---------------------------------------------------------------------

ms_test_section('7b. Mailbox quota (MailboxQuota)');

// The probe docroot's copy, and the probe docroot's own attachments/ directory:
// every file these checks create or delete has to stay inside the throwaway
// docroot, exactly as sections 1–7 keep theirs.
require_once $msProbe . '/EmailStorage/MailboxQuota.php';
$msQuotaAttachments = ms_test_storage_attachments_dir($msProbe);

/**
 * Store one 31-byte fixture for $localPart and return its store() result
 * together with the onStored() context a listener would be handed.
 *
 * The 31 bytes are the subject 'q' plus a body of exactly 30 'a' characters,
 * with no HTML part — so "usage" and "what was deleted" can be reasoned about
 * without reading a byte count back out of the database. Distinct receivedAt
 * values make "oldest" unambiguous.
 *
 * @return array{0: StorageResult, 1: array<string, mixed>}
 */
$msQuotaStore = static function (
    string $localPart,
    DateTimeImmutable $receivedAt,
    ?int $tempEmailId,
    ?int $proUserId,
    array $attachments = []
) use ($msStorage, $msAddress): array {
    $result = $msStorage->store(ms_test_incoming([
        'toAddress' => $msAddress($localPart),
        'receivedAt' => $receivedAt,
        'subject' => 'q',
        'bodyText' => str_repeat('a', 30),
        'bodyHtml' => null,
        'attachments' => $attachments,
    ]));

    return [$result, [
        'stored_email_id' => $result->storedEmailId,
        'temp_email_id' => $tempEmailId,
        'pro_user_id' => $proUserId,
    ]];
};

$msQuotaReceived = new DateTimeImmutable('2026-09-21 09:00:00');

// An address outside every scope below, seeded first: no check may touch it.
$msQuotaOtherLocal = 'quota0000';
$msQuotaOtherAddress = ms_test_seed_address($pdo, $msQuotaOtherLocal, ['pro_user_id' => null, 'is_personal' => 0]);
[$msQuotaOtherResult] = $msQuotaStore($msQuotaOtherLocal, $msQuotaReceived, $msQuotaOtherAddress, null);
$msQuotaOtherEmailId = (int) $msQuotaOtherResult->storedEmailId;
ms_test_check(
    '7b1. the unrelated address seeded for the scope checks stored its mail',
    $msQuotaOtherResult->isStored() && $msQuotaOtherEmailId > 0,
    'status=' . $msQuotaOtherResult->status
);

// An anonymous address, quota 70, three 31-byte messages: the third takes the
// scope to 93, so the oldest goes and the two newest stay at 62. An anonymous
// address is always on the Free limit, so that is the one passed here.
$msQuotaAnonLocal = 'quota0001';
$msQuotaAnonAddress = ms_test_seed_address($pdo, $msQuotaAnonLocal, ['pro_user_id' => null, 'is_personal' => 0]);
$msQuotaAnon = new MailboxQuota($pdo, $msQuotaAttachments, 70, 100);

$msQuotaAnonIds = [];
$msQuotaAnonDeleted = 0;
for ($msQuotaIndex = 0; $msQuotaIndex < 3; $msQuotaIndex++) {
    [$msQuotaResult, $msQuotaContext] = $msQuotaStore(
        $msQuotaAnonLocal,
        $msQuotaReceived->modify('+' . $msQuotaIndex . ' minutes'),
        $msQuotaAnonAddress,
        null
    );
    $msQuotaAnonIds[] = (int) $msQuotaResult->storedEmailId;
    $msQuotaAnonDeleted = $msQuotaAnon->enforce($msQuotaContext);
}

ms_test_same('7b2. over quota, exactly one message is deleted', 1, $msQuotaAnonDeleted);
ms_test_check(
    '7b3. the oldest message is the one deleted',
    ms_test_stored_email($pdo, $msQuotaAnonIds[0]) === null,
    'id=' . $msQuotaAnonIds[0]
);
ms_test_check(
    '7b4. the two newest messages stay, which is 62 of the 70 bytes',
    ms_test_stored_email($pdo, $msQuotaAnonIds[1]) !== null && ms_test_stored_email($pdo, $msQuotaAnonIds[2]) !== null
);
ms_test_same('7b5. the address is left with two rows', 2, ms_test_count($pdo, 'stored_emails', 'temp_email_id = ?', [$msQuotaAnonAddress]));

// The message just stored is never the one deleted, even when it alone is
// heavier than the whole quota.
$msQuotaNewLocal = 'quota0002';
$msQuotaNewAddress = ms_test_seed_address($pdo, $msQuotaNewLocal, ['pro_user_id' => null, 'is_personal' => 0]);
$msQuotaNew = new MailboxQuota($pdo, $msQuotaAttachments, 10, 100);
[$msQuotaNewResult, $msQuotaNewContext] = $msQuotaStore($msQuotaNewLocal, $msQuotaReceived, $msQuotaNewAddress, null);
$msQuotaNewId = (int) $msQuotaNewResult->storedEmailId;
ms_test_same('7b6. a quota below the message itself deletes nothing', 0, $msQuotaNew->enforce($msQuotaNewContext));
ms_test_check('7b7. the message just stored survives', ms_test_stored_email($pdo, $msQuotaNewId) !== null, 'id=' . $msQuotaNewId);

// User scope: two addresses of one account share the quota, so the oldest
// message of the account goes even though its own address also holds the newest.
$msQuotaUserId = ms_test_seed_user($pdo, 'quota@example.com', 'pro');
$msQuotaALocal = 'quota0003';
$msQuotaBLocal = 'quota0004';
$msQuotaAAddress = ms_test_seed_address($pdo, $msQuotaALocal, ['pro_user_id' => $msQuotaUserId, 'is_personal' => 1]);
$msQuotaBAddress = ms_test_seed_address($pdo, $msQuotaBLocal, ['pro_user_id' => $msQuotaUserId, 'is_personal' => 1]);
// The account is Pro, so the 70-byte limit is its Pro one; the Free limit is
// deliberately lower, so a code path that read the wrong one would over-delete
// and fail the checks below rather than pass them by accident.
$msQuotaUser = new MailboxQuota($pdo, $msQuotaAttachments, 10, 70);

[$msQuotaFirstResult, $msQuotaFirstContext] = $msQuotaStore($msQuotaALocal, $msQuotaReceived, $msQuotaAAddress, $msQuotaUserId);
$msQuotaUser->enforce($msQuotaFirstContext);
[$msQuotaSecondResult, $msQuotaSecondContext] = $msQuotaStore($msQuotaBLocal, $msQuotaReceived->modify('+1 minute'), $msQuotaBAddress, $msQuotaUserId);
$msQuotaUser->enforce($msQuotaSecondContext);
[$msQuotaThirdResult, $msQuotaThirdContext] = $msQuotaStore($msQuotaALocal, $msQuotaReceived->modify('+2 minutes'), $msQuotaAAddress, $msQuotaUserId);
$msQuotaUserDeleted = $msQuotaUser->enforce($msQuotaThirdContext);

ms_test_same('7b8. the account-wide quota deletes the account\'s oldest message', 1, $msQuotaUserDeleted);
ms_test_check(
    '7b9. that is the first message, on the account\'s other address',
    ms_test_stored_email($pdo, (int) $msQuotaFirstResult->storedEmailId) === null
);
ms_test_check(
    '7b10. the message on the second address and the newest one stay',
    ms_test_stored_email($pdo, (int) $msQuotaSecondResult->storedEmailId) !== null
        && ms_test_stored_email($pdo, (int) $msQuotaThirdResult->storedEmailId) !== null
);

// Attachments count too: the oldest message carries a 4-byte one on top of its
// 31 bytes, so the three messages weigh 97 against a quota of 74 and the oldest
// goes — its row, its email_attachments row and its file.
$msQuotaAttachmentLocal = 'quota0005';
$msQuotaAttachmentAddress = ms_test_seed_address($pdo, $msQuotaAttachmentLocal, ['pro_user_id' => null, 'is_personal' => 0]);
$msQuotaAttached = new MailboxQuota($pdo, $msQuotaAttachments, 74, 100);
$msQuotaFilesBefore = count(ms_test_storage_files($msProbe));

[$msQuotaAttachedResult, $msQuotaAttachedContext] = $msQuotaStore(
    $msQuotaAttachmentLocal,
    $msQuotaReceived,
    $msQuotaAttachmentAddress,
    null,
    [new EmailAttachment('x.txt', 'xxxx', 'text/plain', null)]
);
$msQuotaAttachedRows = ms_test_attachment_rows($pdo, (int) $msQuotaAttachedResult->storedEmailId);
$msQuotaAttachedPath = (string) ($msQuotaAttachedRows[0]['file_path'] ?? '');
$msQuotaAttached->enforce($msQuotaAttachedContext);

[$msQuotaKeptResult, $msQuotaKeptContext] = $msQuotaStore($msQuotaAttachmentLocal, $msQuotaReceived->modify('+1 minute'), $msQuotaAttachmentAddress, null);
$msQuotaAttached->enforce($msQuotaKeptContext);
[$msQuotaNewestResult, $msQuotaNewestContext] = $msQuotaStore($msQuotaAttachmentLocal, $msQuotaReceived->modify('+2 minutes'), $msQuotaAttachmentAddress, null);
$msQuotaAttachedDeleted = $msQuotaAttached->enforce($msQuotaNewestContext);

ms_test_same('7b11. an attachment weighs on the quota: one message is deleted', 1, $msQuotaAttachedDeleted);
ms_test_check(
    '7b12. the deleted message\'s row is gone',
    ms_test_stored_email($pdo, (int) $msQuotaAttachedResult->storedEmailId) === null
);
ms_test_same('7b13. its email_attachments row is gone', [], ms_test_attachment_rows($pdo, (int) $msQuotaAttachedResult->storedEmailId));
ms_test_check(
    '7b14. its file is gone from the attachments directory',
    $msQuotaAttachedPath !== '' && !is_file($msProbe . '/' . $msQuotaAttachedPath),
    'path=' . $msQuotaAttachedPath
);
ms_test_same('7b15. and the directory is back to the file count it had before', $msQuotaFilesBefore, count(ms_test_storage_files($msProbe)));
ms_test_check(
    '7b16. the two remaining messages are intact',
    ms_test_stored_email($pdo, (int) $msQuotaKeptResult->storedEmailId) !== null
        && ms_test_stored_email($pdo, (int) $msQuotaNewestResult->storedEmailId) !== null
);

// Nothing outside the scope was touched: the unrelated address seeded at the
// top still holds its mail, and only its own.
ms_test_check(
    '7b17. mail of an unrelated address survived every check above',
    ms_test_stored_email($pdo, $msQuotaOtherEmailId) !== null,
    'id=' . $msQuotaOtherEmailId
);
ms_test_same(
    '7b18. and it is still the only row that address has',
    1,
    ms_test_count($pdo, 'stored_emails', 'temp_email_id = ?', [$msQuotaOtherAddress])
);

// The limit depends on the tier (#340), and which one applied is read off how
// many messages were deleted. Every block below stores the same three 31-byte
// messages, which weigh 93 bytes together: over a Free limit of 10 and under a
// Pro limit of 100. So 2 deletions mean the Free limit was applied, 0 means the
// Pro limit was.

/**
 * Store three 31-byte messages into $localPart, enforcing $quota after each,
 * and return how many rows were deleted across the three calls.
 */
$msTierRun = static function (
    MailboxQuota $quota,
    string $localPart,
    int $tempEmailId,
    ?int $proUserId,
    DateTimeImmutable $from
) use ($msQuotaStore): int {
    $deleted = 0;
    for ($i = 0; $i < 3; $i++) {
        [, $context] = $msQuotaStore($localPart, $from->modify('+' . $i . ' minutes'), $tempEmailId, $proUserId);
        $deleted += $quota->enforce($context);
    }
    return $deleted;
};

// A Regular account: the Free limit, even though the Pro limit is the larger.
$msTierRegularUserId = ms_test_seed_user($pdo, 'tier-free@example.com', 'regular');
$msTierRegularLocal = 'tier0001';
$msTierRegularAddress = ms_test_seed_address($pdo, $msTierRegularLocal, ['pro_user_id' => $msTierRegularUserId, 'is_personal' => 1]);
$msTierRegularDeleted = $msTierRun(new MailboxQuota($pdo, $msQuotaAttachments, 10, 100), $msTierRegularLocal, $msTierRegularAddress, $msTierRegularUserId, $msQuotaReceived);

ms_test_same('7b19. a Regular account is trimmed to the Free limit', 2, $msTierRegularDeleted);
ms_test_same(
    '7b20. leaving only the message just stored',
    1,
    ms_test_count($pdo, 'stored_emails', 'temp_email_id = ?', [$msTierRegularAddress])
);

// A Pro account: the same three messages fit, so nothing is deleted.
$msTierProUserId = ms_test_seed_user($pdo, 'tier-pro@example.com', 'pro');
$msTierProLocal = 'tier0002';
$msTierProAddress = ms_test_seed_address($pdo, $msTierProLocal, ['pro_user_id' => $msTierProUserId, 'is_personal' => 1]);
$msTierPro = new MailboxQuota($pdo, $msQuotaAttachments, 10, 100);
$msTierProDeleted = $msTierRun($msTierPro, $msTierProLocal, $msTierProAddress, $msTierProUserId, $msQuotaReceived);

ms_test_same('7b21. a Pro account is not trimmed under the Pro limit', 0, $msTierProDeleted);
ms_test_same(
    '7b22. so it still holds all three messages',
    3,
    ms_test_count($pdo, 'stored_emails', 'temp_email_id = ?', [$msTierProAddress])
);

// The tier is read when the message is enforced, not when the listener is
// built: the same account, its plan gone, is trimmed by the next message.
$pdo->prepare("UPDATE pro_users SET account_type = 'regular' WHERE id = ?")->execute([$msTierProUserId]);
[, $msTierDowngradedContext] = $msQuotaStore($msTierProLocal, $msQuotaReceived->modify('+3 minutes'), $msTierProAddress, $msTierProUserId);
$msTierDowngradedDeleted = $msTierPro->enforce($msTierDowngradedContext);

ms_test_same('7b23. a downgraded account is trimmed to the Free limit on its next message', 3, $msTierDowngradedDeleted);
ms_test_same(
    '7b24. and only the message just stored is left',
    1,
    ms_test_count($pdo, 'stored_emails', 'temp_email_id = ?', [$msTierProAddress])
);

// An anonymous address has no account and so no tier: the Free limit, even
// with a Pro limit in hand.
$msTierAnonLocal = 'tier0003';
$msTierAnonAddress = ms_test_seed_address($pdo, $msTierAnonLocal, ['pro_user_id' => null, 'is_personal' => 0]);
$msTierAnonDeleted = $msTierRun(new MailboxQuota($pdo, $msQuotaAttachments, 10, 100), $msTierAnonLocal, $msTierAnonAddress, null, $msQuotaReceived);

ms_test_same('7b25. an anonymous address is trimmed to the Free limit', 2, $msTierAnonDeleted);
ms_test_same(
    '7b26. leaving only the message just stored',
    1,
    ms_test_count($pdo, 'stored_emails', 'temp_email_id = ?', [$msTierAnonAddress])
);

// A tier lookup that fails must fall back to the Pro limit — a listener may
// never delete a paying account's mail because it could not read a tier — and
// say so with the account id. proUserIsPro() answers "not Pro" on an error it
// catches, so the failing lookup is supplied here.
$msTierBrokenUserId = ms_test_seed_user($pdo, 'tier-broken@example.com', 'regular');
$msTierBrokenLocal = 'tier0004';
$msTierBrokenAddress = ms_test_seed_address($pdo, $msTierBrokenLocal, ['pro_user_id' => $msTierBrokenUserId, 'is_personal' => 1]);
$msTierBroken = new MailboxQuota(
    $pdo,
    $msQuotaAttachments,
    10,
    100,
    static function (int $userId): bool {
        throw new RuntimeException('tier lookup failed');
    }
);

ms_test_forget_logs();
$msTierBrokenDeleted = $msTierRun($msTierBroken, $msTierBrokenLocal, $msTierBrokenAddress, $msTierBrokenUserId, $msQuotaReceived);

ms_test_same('7b27. a failed tier lookup trims nothing, i.e. the Pro limit is used', 0, $msTierBrokenDeleted);
ms_test_same(
    '7b28. so every message survives the failed lookup',
    3,
    ms_test_count($pdo, 'stored_emails', 'temp_email_id = ?', [$msTierBrokenAddress])
);

$msTierWarned = false;
foreach ($GLOBALS['ms_test_logs'] as $msTierLogEntry) {
    if ($msTierLogEntry['level'] === 'WARNING'
        && str_contains((string) $msTierLogEntry['message'], 'Pro quota')
        && (int) ($msTierLogEntry['context']['user_id'] ?? 0) === $msTierBrokenUserId
    ) {
        $msTierWarned = true;
        break;
    }
}
ms_test_check('7b29. and the fallback is logged as a WARNING naming the account', $msTierWarned);

// A nonsensical configuration — 0, which is what a missing or unparsable env
// var leaves behind — falls back to the shipped limits rather than trimming
// everything: 93 bytes is under both, so nothing is deleted.
$msTierDefaultsLocal = 'tier0005';
$msTierDefaultsAddress = ms_test_seed_address($pdo, $msTierDefaultsLocal, ['pro_user_id' => null, 'is_personal' => 0]);
$msTierDefaultsDeleted = $msTierRun(new MailboxQuota($pdo, $msQuotaAttachments, 0, 0), $msTierDefaultsLocal, $msTierDefaultsAddress, null, $msQuotaReceived);

ms_test_same('7b30. a nonsensical (0-byte) configuration falls back to the shipped limits', 0, $msTierDefaultsDeleted);

// ---------------------------------------------------------------------
// 7c. Retention hold (#369, step 3/5)
// ---------------------------------------------------------------------

ms_test_section('7c. Retention hold extends new Sticky mail (#369, step 3/5)');

/**
 * Store one fixture for $localPart at $receivedAt and return
 * [StorageResult, stored row]. Every hold case goes through the real store()
 * path, so what the row receives is what the service decided.
 *
 * @return array{0: StorageResult, 1: array<string,mixed>}
 */
$msHoldStore = static function (string $localPart, DateTimeImmutable $receivedAt) use ($msStorage, $msAddress, $pdo): array {
    $result = $msStorage->store(ms_test_incoming([
        'toAddress' => $msAddress($localPart),
        'receivedAt' => $receivedAt,
        'subject' => 'Hold fixture',
    ]));
    $row = $result->storedEmailId !== null ? (ms_test_stored_email($pdo, (int) $result->storedEmailId) ?? []) : [];

    return [$result, $row];
};

/** Whole days between a stored row's received_at and expires_at. */
$msHoldWindow = static function (array $row): ?int {
    $from = strtotime((string) ($row['received_at'] ?? ''));
    $to = strtotime((string) ($row['expires_at'] ?? ''));
    return ($from === false || $to === false) ? null : (int) round(($to - $from) / 86400);
};

$msHoldReceived = new DateTimeImmutable('2026-09-25 08:00:00');
$msHoldNow = new DateTimeImmutable('now');
$msHoldInsert = $pdo->prepare('INSERT INTO retention_holds (pro_user_id, started_at, ends_at, ended_at) VALUES (?, ?, ?, ?)');
$msHoldAt = static fn(DateTimeImmutable $when): string => $when->format('Y-m-d H:i:s');

// A Pro account with an active hold and a Sticky address: the hold's 30 days
// beat the account's 3-day TTL, so the message is retained for the hold window.
$msHoldProUser = ms_test_seed_user($pdo, 'hold-pro@example.com', 'pro');
ms_test_set_ttl($pdo, $msHoldProUser, 3);
ms_test_seed_address($pdo, 'hold0001', ['pro_user_id' => $msHoldProUser, 'is_personal' => 1]);
$msHoldInsert->execute([$msHoldProUser, $msHoldAt($msHoldNow), $msHoldAt($msHoldNow->modify('+30 days')), null]);

[$msHoldResult, $msHoldStored] = $msHoldStore('hold0001', $msHoldReceived);
ms_test_check('7c1. the message is stored during a hold', $msHoldResult->isStored() && $msHoldStored !== [], 'status=' . $msHoldResult->status);
ms_test_same('7c2. an active hold retains new Sticky mail for the hold window', 30, $msHoldWindow($msHoldStored));

// The same shape with no hold row at all: exactly the old behaviour.
$msHoldPlainUser = ms_test_seed_user($pdo, 'hold-plain@example.com', 'pro');
ms_test_set_ttl($pdo, $msHoldPlainUser, 3);
ms_test_seed_address($pdo, 'hold0002', ['pro_user_id' => $msHoldPlainUser, 'is_personal' => 1]);

[, $msHoldStored] = $msHoldStore('hold0002', $msHoldReceived);
ms_test_same('7c3. without a hold the Pro window is unchanged', 3, $msHoldWindow($msHoldStored));

// A hold that has ended early, and one whose window has passed: neither is
// active, so both leave the plain TTL in place.
$msHoldStaleUser = ms_test_seed_user($pdo, 'hold-stale@example.com', 'pro');
ms_test_set_ttl($pdo, $msHoldStaleUser, 3);
ms_test_seed_address($pdo, 'hold0003', ['pro_user_id' => $msHoldStaleUser, 'is_personal' => 1]);
$msHoldInsert->execute([$msHoldStaleUser, $msHoldAt($msHoldNow), $msHoldAt($msHoldNow->modify('+30 days')), $msHoldAt($msHoldNow)]);
$msHoldInsert->execute([$msHoldStaleUser, $msHoldAt($msHoldNow->modify('-60 days')), $msHoldAt($msHoldNow->modify('-30 days')), null]);

[, $msHoldStored] = $msHoldStore('hold0003', $msHoldReceived);
ms_test_same('7c4. a hold ended early or expired is no hold at all', 3, $msHoldWindow($msHoldStored));

// A Timed address of a holding account is not extended: the hold covers Sticky
// mail only.
ms_test_seed_address($pdo, 'hold0004', ['pro_user_id' => $msHoldProUser, 'is_personal' => 0]);

[, $msHoldStored] = $msHoldStore('hold0004', $msHoldReceived);
ms_test_same('7c5. a Timed address is untouched by its owner\'s hold', 3, $msHoldWindow($msHoldStored));

// An owner who has dropped to Regular keeps an active hold row, but no longer
// qualifies: the extension needs a Pro owner.
$msHoldRegularUser = ms_test_seed_user($pdo, 'hold-regular@example.com', 'regular');
ms_test_set_ttl($pdo, $msHoldRegularUser, 3);
ms_test_seed_address($pdo, 'hold0005', ['pro_user_id' => $msHoldRegularUser, 'is_personal' => 1]);
$msHoldInsert->execute([$msHoldRegularUser, $msHoldAt($msHoldNow), $msHoldAt($msHoldNow->modify('+30 days')), null]);

[, $msHoldStored] = $msHoldStore('hold0005', $msHoldReceived);
ms_test_same('7c6. a lapsed owner gets the one-day window of an account without Pro, hold row or not', 1, $msHoldWindow($msHoldStored));

// The table absent (`migrate_retention_holds.php` has not run): the hold lookup
// fails open, so the message is stored with the normal TTL exactly as before.
ms_test_seed_address($pdo, 'hold0006', ['pro_user_id' => $msHoldProUser, 'is_personal' => 1]);
$pdo->exec('DROP TABLE retention_holds');

[$msHoldResult, $msHoldStored] = $msHoldStore('hold0006', $msHoldReceived);
ms_test_check('7c7. with the table dropped the message is still stored', $msHoldResult->isStored() && $msHoldStored !== [], 'status=' . $msHoldResult->status);
ms_test_same('7c8. and it keeps the plain Pro window', 3, $msHoldWindow($msHoldStored));

// ---------------------------------------------------------------------
// 9. DirectAdmin pipe adapter (parse.php)
// ---------------------------------------------------------------------

ms_test_section('9. DirectAdmin pipe adapter (parse.php)');

$msEnv = ms_test_storage_env($msProbe);
$msPipeLocal = 'store0009';
$msPipeAddress = ms_test_seed_address($pdo, $msPipeLocal, ['pro_user_id' => $msProUser, 'is_personal' => 1]);

$msEml = static function (string $toAddress, string $subject, string $body): string {
    return implode("\r\n", [
        'Date: Wed, 23 Sep 2026 10:00:00 +0200',
        'From: Sender Name <sender@example.com>',
        'To: <' . $toAddress . '>',
        'Subject: ' . $subject,
        'Message-ID: <probe-' . md5($subject . $body) . '@example.com>',
        'MIME-Version: 1.0',
        'Content-Type: text/plain; charset=utf-8',
        '',
        $body,
        '',
    ]);
};

$msRun = ms_test_cli_php($msProbe, 'parse.php', $msEml($msAddress($msPipeLocal), 'Pipe fixture', 'Hello from the pipe.'), $msEnv + ['LOCAL_PART' => $msPipeLocal]);
ms_test_same('9a. a deliverable message exits 0', 0, $msRun['exit']);
ms_test_same('9b. the pipe target prints nothing on stdout', '', $msRun['stdout']);
ms_test_same('9c. the pipe target prints nothing on stderr (any output would bounce the mail)', '', $msRun['stderr']);

$msRow = $pdo->query('SELECT * FROM stored_emails ORDER BY id DESC LIMIT 1')->fetch(PDO::FETCH_ASSOC) ?: [];
ms_test_same('9d. the message is filed under the recipient address', $msAddress($msPipeLocal), $msRow['to_address'] ?? null);
ms_test_same('9e. ownership is resolved for the recipient', $msPipeAddress, (int) ($msRow['temp_email_id'] ?? 0));
ms_test_same(
    '9f. received_at is the pipe clock and the retention is the Pro window',
    3 * 86400,
    strtotime((string) ($msRow['expires_at'] ?? '')) - strtotime((string) ($msRow['received_at'] ?? ''))
);

if (ms_test_has_mime_parser()) {
    ms_test_same('9g. the parsed From header is stored', 'sender@example.com', $msRow['from_address'] ?? null);
    ms_test_same('9h. the parsed subject is stored', 'Pipe fixture', $msRow['subject'] ?? null);
    // Trimmed: the parser keeps the message's trailing line break, which is
    // not what "the body reached the row" is about.
    ms_test_same('9i. the parsed body is stored', 'Hello from the pipe.', trim((string) ($msRow['body_text'] ?? '')));
    // The fixture's own Message-ID, without the angle brackets the header
    // carries and the service strips (#229).
    ms_test_same(
        '9i2. the fixture Message-ID reaches the row without its angle brackets',
        'probe-' . md5('Pipe fixture' . 'Hello from the pipe.') . '@example.com',
        $msRow['message_id'] ?? null
    );
} else {
    ms_test_skip('9g. the parsed From header is stored', 'run composer install so MailParser has its MIME parser');
    ms_test_skip('9h. the parsed subject is stored', 'run composer install so MailParser has its MIME parser');
    ms_test_skip('9i. the parsed body is stored', 'run composer install so MailParser has its MIME parser');
    ms_test_skip('9i2. the fixture Message-ID reaches the row without its angle brackets', 'run composer install so MailParser has its MIME parser');
}

// A permanent rejection is exit 1 and no row: unknown recipient, expired
// recipient, an unusable local part, and an empty message.
$msBefore = ms_test_count($pdo, 'stored_emails');
foreach ([
    '9j. an unknown recipient is a permanent rejection' => ['LOCAL_PART' => 'unknown99'],
    '9k. an unusable local part is a permanent rejection' => ['LOCAL_PART' => 'BAD!PART'],
] as $msLabel => $msExtra) {
    $msRun = ms_test_cli_php($msProbe, 'parse.php', $msEml($msAddress($msPipeLocal), 'Pipe fixture', 'Body.'), $msEnv + $msExtra);
    ms_test_same($msLabel, 1, $msRun['exit']);
    ms_test_check($msLabel . ' (the reason is reported on stderr)', $msRun['stderr'] !== '');
}

$msExpiredPipeLocal = 'store0010';
$msExpiredPipeAddress = ms_test_seed_address($pdo, $msExpiredPipeLocal, ['pro_user_id' => $msProUser, 'is_personal' => 1]);
ms_test_expire_address($pdo, $msExpiredPipeAddress);
$msRun = ms_test_cli_php($msProbe, 'parse.php', $msEml($msAddress($msExpiredPipeLocal), 'Pipe fixture', 'Body.'), $msEnv + ['LOCAL_PART' => $msExpiredPipeLocal]);
ms_test_same('9l. an expired recipient is a permanent rejection', 1, $msRun['exit']);

$msRun = ms_test_cli_php($msProbe, 'parse.php', '', $msEnv + ['LOCAL_PART' => $msPipeLocal]);
ms_test_same('9m. an empty message on stdin is a permanent rejection', 1, $msRun['exit']);

ms_test_same('9n. none of the rejected deliveries wrote a row', $msBefore, ms_test_count($pdo, 'stored_emails'));

// The recipient sources the script documents, in the priority order it uses.
$msArgvLocal = 'store0011';
ms_test_seed_address($pdo, $msArgvLocal, ['pro_user_id' => $msProUser, 'is_personal' => 1]);
$msRun = ms_test_cli_php($msProbe, 'parse.php', $msEml($msAddress($msArgvLocal), 'Pipe argv fixture', 'Body.'), $msEnv + ['LOCAL_PART' => 'unknown99'], [$msArgvLocal]);
ms_test_same('9o. argv[1] is used when the pipe command supplies it', 0, $msRun['exit']);
ms_test_same(
    '9p. and it wins over LOCAL_PART',
    $msAddress($msArgvLocal),
    (string) $pdo->query('SELECT to_address FROM stored_emails ORDER BY id DESC LIMIT 1')->fetchColumn()
);

$msRun = ms_test_cli_php($msProbe, 'parse.php', $msEml($msAddress($msPipeLocal), 'Pipe RECIPIENT fixture', 'Body.'), $msEnv + ['RECIPIENT' => $msAddress($msPipeLocal)]);
ms_test_same('9q. the full RECIPIENT address is accepted too', 0, $msRun['exit']);

// A redelivery (#212, step 18): Exim hands the very same message to the pipe a
// second time after a run that exited 75 (#215). Both deliveries are accepted —
// a duplicate is not a failure, so bouncing it would be wrong — and only one
// row exists. The fixture's own Message-ID is what the rule keys on, so the
// assertions about the row need the MIME parser; the exit codes and the two
// streams do not, which is why only the count is conditional.
$msRedeliverySubject = 'Pipe redelivery fixture';
$msRedeliveryEml = $msEml($msAddress($msPipeLocal), $msRedeliverySubject, 'Redelivered body.');
$msFirstDelivery = ms_test_cli_php($msProbe, 'parse.php', $msRedeliveryEml, $msEnv + ['LOCAL_PART' => $msPipeLocal]);
$msRedelivery = ms_test_cli_php($msProbe, 'parse.php', $msRedeliveryEml, $msEnv + ['LOCAL_PART' => $msPipeLocal]);

ms_test_same('9q2. the first delivery of the fixture exits 0', 0, $msFirstDelivery['exit']);
ms_test_same('9q3. the redelivery exits 0 as well, so Exim does not bounce it', 0, $msRedelivery['exit']);
ms_test_same('9q4. the redelivery prints nothing on stdout', '', $msRedelivery['stdout']);
ms_test_same('9q5. the redelivery prints nothing on stderr (any output would bounce the mail)', '', $msRedelivery['stderr']);

if (ms_test_has_mime_parser()) {
    ms_test_same(
        '9q6. only one stored_emails row carries the redelivered message',
        1,
        ms_test_count($pdo, 'stored_emails', 'to_address = ? AND subject = ?', [$msAddress($msPipeLocal), $msRedeliverySubject])
    );
} else {
    ms_test_skip('9q6. only one stored_emails row carries the redelivered message', 'run composer install so MailParser supplies the Message-ID the rule keys on');
}

// End to end: a message carrying an attachment is stored with it, and the file
// lands in the docroot's attachments/ (which the teardown removes).
if (ms_test_has_mime_parser()) {
    $msEmlWithAttachment = implode("\r\n", [
        'From: Sender Name <sender@example.com>',
        'To: <' . $msAddress($msPipeLocal) . '>',
        'Subject: Pipe attachment fixture',
        'MIME-Version: 1.0',
        'Content-Type: multipart/mixed; boundary="PROBE-BOUNDARY"',
        '',
        '--PROBE-BOUNDARY',
        'Content-Type: text/plain; charset=utf-8',
        '',
        'Body with an attachment.',
        '',
        '--PROBE-BOUNDARY',
        'Content-Type: application/octet-stream; name="probe.txt"',
        'Content-Disposition: attachment; filename="probe.txt"',
        'Content-Transfer-Encoding: base64',
        '',
        base64_encode('probe attachment bytes'),
        '',
        '--PROBE-BOUNDARY--',
        '',
    ]);
    $msRun = ms_test_cli_php($msProbe, 'parse.php', $msEmlWithAttachment, $msEnv + ['LOCAL_PART' => $msPipeLocal]);
    ms_test_same('9r. a message with an attachment still exits 0', 0, $msRun['exit']);
    $msEmailId = (int) $pdo->query('SELECT id FROM stored_emails ORDER BY id DESC LIMIT 1')->fetchColumn();
    $msAttachments = ms_test_attachment_rows($pdo, $msEmailId);
    ms_test_same('9s. the attachment is stored with the email', ['probe.txt'], array_column($msAttachments, 'filename'));
    ms_test_check(
        '9t. its bytes are on disk in the docroot',
        (string) @file_get_contents($msProbe . '/' . (string) ($msAttachments[0]['file_path'] ?? 'x')) === 'probe attachment bytes'
    );
} else {
    ms_test_skip('9r–9t. an attachment survives the pipe end to end', 'run composer install so MailParser can decode the part');
}

// An inline image that carries no filename at all still survives, because the
// HTML body references it by Content-ID: dropping it would leave the <img
// src="cid:…"> in the stored body with nothing to resolve to (#217).
if (ms_test_has_mime_parser()) {
    $msEmlWithInlineImage = implode("\r\n", [
        'From: Sender Name <sender@example.com>',
        'To: <' . $msAddress($msPipeLocal) . '>',
        'Subject: Pipe inline image fixture',
        'MIME-Version: 1.0',
        'Content-Type: multipart/related; boundary="PROBE-INLINE-BOUNDARY"',
        '',
        '--PROBE-INLINE-BOUNDARY',
        'Content-Type: text/html; charset=utf-8',
        '',
        '<p>Body with an inline image <img src="cid:logo123"></p>',
        '',
        '--PROBE-INLINE-BOUNDARY',
        'Content-Type: image/png',
        'Content-ID: <logo123>',
        'Content-Disposition: inline',
        'Content-Transfer-Encoding: base64',
        '',
        base64_encode('inline image bytes'),
        '',
        '--PROBE-INLINE-BOUNDARY--',
        '',
    ]);
    $msRun = ms_test_cli_php($msProbe, 'parse.php', $msEmlWithInlineImage, $msEnv + ['LOCAL_PART' => $msPipeLocal]);
    ms_test_same('9v. a message with a nameless inline image exits 0', 0, $msRun['exit']);
    $msInlineEmailId = (int) $pdo->query('SELECT id FROM stored_emails ORDER BY id DESC LIMIT 1')->fetchColumn();
    $msInlineAttachments = ms_test_attachment_rows($pdo, $msInlineEmailId);
    ms_test_same('9w. the inline image is stored as one attachment', 1, count($msInlineAttachments));
    ms_test_same('9x. it keeps the Content-ID the body refers to', 'logo123', (string) ($msInlineAttachments[0]['content_id'] ?? ''));
    ms_test_same('9y. it is named after its MIME type', 'inline-image.png', (string) ($msInlineAttachments[0]['filename'] ?? ''));
    ms_test_same('9z. and its MIME type is unchanged', 'image/png', (string) ($msInlineAttachments[0]['mime_type'] ?? ''));
} else {
    ms_test_skip('9v–9z. a nameless inline image survives the pipe end to end', 'run composer install so MailParser can decode the part');
}

// An attachment is the sender's bytes, not the parser's idea of text: a
// `text/*` part is charset-converted to UTF-8 by getContent(), so a latin-1
// .txt/.csv/.ics would be saved with different bytes than were attached (#212).
// The three bytes below are åäö in ISO-8859-1.
if (ms_test_has_mime_parser()) {
    $msLatin1Bytes = "\xE5\xE4\xF6";
    $msEmlWithLatin1Attachment = implode("\r\n", [
        'From: Sender Name <sender@example.com>',
        'To: <' . $msAddress($msPipeLocal) . '>',
        'Subject: Pipe latin-1 attachment fixture',
        'MIME-Version: 1.0',
        'Content-Type: multipart/mixed; boundary="PROBE-CHARSET-BOUNDARY"',
        '',
        '--PROBE-CHARSET-BOUNDARY',
        'Content-Type: text/plain; charset=utf-8',
        '',
        'Body with a latin-1 attachment.',
        '',
        '--PROBE-CHARSET-BOUNDARY',
        'Content-Type: text/plain; charset=ISO-8859-1; name="latin1.txt"',
        'Content-Disposition: attachment; filename="latin1.txt"',
        'Content-Transfer-Encoding: base64',
        '',
        base64_encode($msLatin1Bytes),
        '',
        '--PROBE-CHARSET-BOUNDARY--',
        '',
    ]);
    $msRun = ms_test_cli_php($msProbe, 'parse.php', $msEmlWithLatin1Attachment, $msEnv + ['LOCAL_PART' => $msPipeLocal]);
    ms_test_same('9aa. a message with a text/plain attachment exits 0', 0, $msRun['exit']);
    $msLatin1EmailId = (int) $pdo->query('SELECT id FROM stored_emails ORDER BY id DESC LIMIT 1')->fetchColumn();
    $msLatin1Attachments = ms_test_attachment_rows($pdo, $msLatin1EmailId);
    ms_test_same(
        '9ab. a text/plain attachment is saved byte-identical to the attached bytes, not charset-converted',
        $msLatin1Bytes,
        (string) @file_get_contents($msProbe . '/' . (string) ($msLatin1Attachments[0]['file_path'] ?? 'x'))
    );
} else {
    ms_test_skip('9aa–9ab. a text/plain attachment keeps the attached bytes', 'run composer install so MailParser can decode the part');
}

// The size gate (#212): at most 10 MB (10485760 bytes) of raw message, measured
// on everything stdin delivers. One byte more is a permanent rejection decided
// before the recipient is even looked at — so the same LOCAL_PART as 9a is
// deliverable, and the rejection has to come from the size alone.
$msSizeLimitBytes = 10485760;
$msSizedEml = static function (string $toAddress, string $subject, int $totalBytes) use ($msEml): string {
    // $msEml's header block plus its trailing line break is the only other
    // content, so padding the body by the difference hits $totalBytes exactly.
    return $msEml($toAddress, $subject, str_repeat('a', $totalBytes - strlen($msEml($toAddress, $subject, ''))));
};

$msOversizeSubject = 'Pipe oversize fixture';
$msSizeBefore = ms_test_count($pdo, 'stored_emails');
$msRun = ms_test_cli_php(
    $msProbe,
    'parse.php',
    $msSizedEml($msAddress($msPipeLocal), $msOversizeSubject, $msSizeLimitBytes + 1),
    $msEnv + ['LOCAL_PART' => $msPipeLocal]
);
ms_test_same('9ac. a message one byte over the size limit is a permanent rejection', 1, $msRun['exit']);
ms_test_check(
    '9ad. the size reason is reported on stderr',
    str_contains($msRun['stderr'], 'exceeds the maximum size')
);
ms_test_same('9ae. the oversize message wrote no row', $msSizeBefore, ms_test_count($pdo, 'stored_emails'));
// The row count alone cannot tell which message a stray row came from; the
// subject only survives the round trip when MailParser is installed, so a row
// under this subject would be a second, independent way of failing.
ms_test_same(
    '9ae. (nothing carries the oversize message subject either)',
    0,
    ms_test_count($pdo, 'stored_emails', 'subject = ?', [$msOversizeSubject])
);

$msRun = ms_test_cli_php(
    $msProbe,
    'parse.php',
    $msSizedEml($msAddress($msPipeLocal), 'Pipe exact-limit fixture', $msSizeLimitBytes),
    $msEnv + ['LOCAL_PART' => $msPipeLocal]
);
ms_test_same('9af. a message exactly at the size limit is still stored', 0, $msRun['exit']);

// A *temporary* failure must defer, not bounce: the pipe exits 75 (EX_TEMPFAIL)
// and still prints nothing at all, so the DirectAdmin/Exim pipe transport —
// which bounces on any output, whatever the exit code — retries the delivery
// later instead. Hiding the table the service writes to is how an outage looks
// from inside the script: the lookup in step 3 still resolves, the store fails.
$pdo->exec('ALTER TABLE stored_emails RENAME TO stored_emails_hidden');
try {
    $msRun = ms_test_cli_php(
        $msProbe,
        'parse.php',
        $msEml($msAddress($msPipeLocal), 'Pipe store failure fixture', 'Body.'),
        $msEnv + ['LOCAL_PART' => $msPipeLocal]
    );
} finally {
    // Put it back before any later check runs, even if the assertions fail.
    $pdo->exec('ALTER TABLE stored_emails_hidden RENAME TO stored_emails');
}
ms_test_same('9u. a store failure exits 75 so Exim defers the delivery', 75, $msRun['exit']);
ms_test_same('9u. (a deferred run prints nothing on stdout)', '', $msRun['stdout']);
ms_test_same('9u. (a deferred run prints nothing on stderr)', '', $msRun['stderr']);

// ---------------------------------------------------------------------
// 10. The pipe when the MIME library is unusable, or fails on a message
// ---------------------------------------------------------------------

ms_test_section('10. Unusable MIME library and unparsable messages');

// Subprocess log lines go to a file, so they can be read back.
$msConfig = (string) file_get_contents($msProbe . '/config.php');
file_put_contents($msProbe . '/config.php', str_replace(
    "function logMessage(\$level, \$message, \$context = null) {\n",
    "function logMessage(\$level, \$message, \$context = null) {\n    file_put_contents(__DIR__ . '/probe_logs.jsonl', json_encode([(string) \$level, (string) \$message, \$context]) . \"\\n\", FILE_APPEND);\n",
    $msConfig
));

// Replace vendor/ (a symlink or the harness stand-in) with what each case needs.
$msVendor = static function (?string $autoload) use ($msProbe): void {
    ms_test_rrmdir($msProbe . '/vendor');
    if ($autoload !== null) {
        mkdir($msProbe . '/vendor', 0700);
        file_put_contents($msProbe . '/vendor/autoload.php', $autoload);
    }
};
$msDeliver = static function (string $eml) use ($msProbe, $msEnv, $msPipeLocal): array {
    @unlink($msProbe . '/probe_logs.jsonl');
    $run = ms_test_cli_php($msProbe, 'parse.php', $eml, $msEnv + ['LOCAL_PART' => $msPipeLocal]);
    $run['logs'] = (string) @file_get_contents($msProbe . '/probe_logs.jsonl');
    return $run;
};

$msDeferCases = [
    '10a. no vendor/' => null,
    '10b. vendor/ missing a file the autoloader requires' => "<?php require __DIR__ . '/composer/autoload_real.php';\n",
    '10c. a library that fails on any message' => "<?php namespace ZBateson\\MailMimeParser; class MailMimeParser { public function parse(\$r, \$a) { throw new \\Error('broken install'); } }\n",
];
foreach ($msDeferCases as $msLabel => $msAutoload) {
    $msVendor($msAutoload);
    $msBefore = ms_test_count($pdo, 'stored_emails');
    $msRun = $msDeliver($msEml($msAddress($msPipeLocal), 'Deferred fixture', 'Body.'));
    ms_test_same($msLabel . ': exit 75', 75, $msRun['exit']);
    ms_test_same($msLabel . ': prints nothing', '', $msRun['stdout'] . $msRun['stderr']);
    ms_test_same($msLabel . ': stores nothing', $msBefore, ms_test_count($pdo, 'stored_emails'));
    ms_test_check($msLabel . ': logs an ERROR', str_contains($msRun['logs'], '["ERROR","parse.php: MIME parser library'), $msRun['logs']);
}

// A library that works, except on messages carrying one of these markers.
$msVendor(<<<'STUB'
<?php
namespace ZBateson\MailMimeParser;

class MailMimeParser
{
    public function parse($raw, $attached): object
    {
        if (str_contains($raw, 'X-Probe-Unparsable')) {
            throw new \RuntimeException('quotes SECRETBODY from the message');
        }
        return new class($raw) {
            public function __construct(private string $raw) {}
            public function getHeaderValue(string $name): ?string
            {
                return $name === 'subject' ? 'Library subject' : null;
            }
            public function getTextContent(): ?string
            {
                if (str_contains($this->raw, 'X-Probe-BodyFails')) {
                    throw new \RuntimeException('body');
                }
                return str_contains($this->raw, 'X-Probe-Empty') ? null : 'library body';
            }
            public function getAllAttachmentParts(): array
            {
                if (!str_contains($this->raw, 'X-Probe-BadPart')) {
                    return [];
                }
                $good = new class {
                    public function getFilename(): string { return 'good.txt'; }
                    public function getContent(): string { return 'good bytes'; }
                };
                $bad = new class {
                    public function getFilename(): string { return 'bad.txt'; }
                    public function getContent(): string { throw new \RuntimeException('part'); }
                };
                return [$bad, $good];
            }
        };
    }
}
STUB);

$msLastRow = static fn(): array => $pdo->query('SELECT * FROM stored_emails ORDER BY id DESC LIMIT 1')->fetch(PDO::FETCH_ASSOC) ?: [];
$msBroken = implode("\r\n", [
    'X-Probe-Unparsable: 1',
    'From: =?UTF-8?Q?S=C3=B6ren?= <soren@example.com>',
    'Subject: =?UTF-8?Q?Recovered_=C3=A5?=',
    "\t=?UTF-8?Q?subject?=",
    'Date: Wed, 23 Sep 2026 10:00:00 +0200',
    'Message-ID:',
    ' <recovered-1@example.com>',
    '',
    "<b>SECRETBODY</b> r\xE4ka " . str_repeat("\xC3\xA5", 40000),
]);

$msBefore = ms_test_count($pdo, 'stored_emails');
$msRun = $msDeliver($msBroken);
$msRow = $msLastRow();
ms_test_same('10d. an unparsable message exits 0', 0, $msRun['exit']);
ms_test_same('10e. and prints nothing', '', $msRun['stdout'] . $msRun['stderr']);
ms_test_same('10f. it is stored once', $msBefore + 1, ms_test_count($pdo, 'stored_emails'));
ms_test_same('10g. sender recovered', 'soren@example.com', $msRow['from_address'] ?? null);
ms_test_same('10h. folded, encoded subject recovered', "Recovered \u{e5}subject", $msRow['subject'] ?? null);
ms_test_same('10i. Message-ID recovered', 'recovered-1@example.com', $msRow['message_id'] ?? null);
$msBody = (string) ($msRow['body_text'] ?? '');
ms_test_check('10j. the body is kept as text', str_contains($msBody, '<b>SECRETBODY</b>'));
ms_test_check('10k. as valid, size-limited UTF-8', mb_check_encoding($msBody, 'UTF-8') && strlen($msBody) <= 60000 && strlen($msBody) > 50000, (string) strlen($msBody));
ms_test_same('10l. never as HTML', null, $msRow['body_html'] ?? null);
ms_test_check('10m. a WARNING is logged', str_contains($msRun['logs'], '["WARNING","parse.php: message could not be fully parsed"'), $msRun['logs']);
ms_test_check('10n. without message content', !str_contains($msRun['logs'], 'SECRETBODY'));
$msRun = $msDeliver($msBroken);
ms_test_same('10o. a redelivery is not stored again', [0, $msBefore + 1], [$msRun['exit'], ms_test_count($pdo, 'stored_emails')]);

$msRun = $msDeliver("X-Probe-BodyFails: 1\r\nSubject: raw\r\n\r\nraw body");
$msRow = $msLastRow();
ms_test_same('10p. a body the library cannot read is recovered from the raw message', [0, 'raw body', 'Library subject'], [$msRun['exit'], $msRow['body_text'] ?? null, $msRow['subject'] ?? null]);

$msRun = $msDeliver("X-Probe-BadPart: 1\r\nSubject: raw\r\n\r\nraw body");
$msRow = $msLastRow();
ms_test_same('10q. one failing attachment keeps the body', [0, 'library body'], [$msRun['exit'], $msRow['body_text'] ?? null]);
ms_test_same('10r. and the other attachment', ['good.txt'], array_column(ms_test_attachment_rows($pdo, (int) ($msRow['id'] ?? 0)), 'filename'));

$msRun = $msDeliver("X-Probe-Empty: 1\r\nSubject: empty\r\n\r\n");
$msRow = $msLastRow();
ms_test_same('10s. a message with no body is stored with an empty text body', [0, '', null], [$msRun['exit'], $msRow['body_text'] ?? null, $msRow['body_html'] ?? null]);
ms_test_check('10t. and without a parser warning', !str_contains($msRun['logs'], 'could not be fully parsed'));

// ---------------------------------------------------------------------
// 11. The storage boundary, repository-wide (#199)
// ---------------------------------------------------------------------

ms_test_section('11. The storage boundary');

/**
 * Every shipped file that could carry SQL: PHP and Python, minus the service
 * that is allowed to write and the documentation that is allowed to quote it.
 * vendor/ is not shipped code; tests/ is not shipped at all.
 *
 * @return array<string, string> relative path => absolute path, sorted.
 */
$msShippedSources = static function (string $root): array {
    $files = [];
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)
    );
    foreach ($iterator as $file) {
        if (!$file->isFile()) {
            continue;
        }
        $relative = substr($file->getPathname(), strlen($root) + 1);
        if (!in_array(strtolower($file->getExtension()), ['php', 'py'], true)) {
            continue;
        }
        foreach (['vendor/', 'EmailStorage/', 'documentaion/', 'tests/'] as $allowed) {
            if (str_starts_with($relative, $allowed)) {
                continue 2;
            }
        }
        $files[$relative] = $file->getPathname();
    }
    ksort($files);
    return $files;
};

$msSources = $msShippedSources($msRepoRoot);
ms_test_check('11a. the audit found files to scan', count($msSources) > 20, 'only ' . count($msSources) . ' shipped source files');

// The two statements the boundary is about. Everything below asserts that they
// exist in the service and nowhere else: the parser's own copy had no caller
// left and was removed by #199, and nothing has reintroduced one since.
foreach (['INSERT INTO stored_emails', 'INSERT INTO email_attachments'] as $msStatement) {
    $msOffenders = [];
    foreach ($msSources as $msRelative => $msPath) {
        if (str_contains((string) file_get_contents($msPath), $msStatement)) {
            $msOffenders[] = $msRelative;
        }
    }
    ms_test_same(
        '11b. "' . $msStatement . '" is written only by the Email Storage service',
        [],
        $msOffenders
    );
}

ms_test_check(
    '11c. and the service is where it is written',
    str_contains((string) file_get_contents($msRepoRoot . '/EmailStorage/EmailStorage.php'), 'INSERT INTO stored_emails')
        && str_contains((string) file_get_contents($msRepoRoot . '/EmailStorage/AttachmentStorage.php'), 'INSERT INTO email_attachments')
);

// The pair #199 retired: the parsers write nothing, so they must not be handed
// the connection they would need to. Matched as a type declaration ("PDO $pdo")
// so a comment may still say the word.
ms_test_check(
    '11d. MailParser takes no PDO',
    !str_contains((string) file_get_contents($msRepoRoot . '/MailParser.php'), 'PDO $')
);

// ---------------------------------------------------------------------
// 12. Teardown
// ---------------------------------------------------------------------

ms_test_section('12. Teardown');

ms_test_same(
    '12a. the suite wrote nothing into the repository\'s own attachments/ directory',
    $msRepoAttachmentsBefore,
    ms_test_storage_files($msRepoRoot)
);
ms_test_check('12b. the attachment files it did create live in the docroot', count(ms_test_storage_files($msProbe)) > 0, 'the suite stored no attachment file at all');

ms_test_cleanup($msProbe);
ms_test_check('12c. the throwaway docroot and its attachment files are gone', !is_dir($msProbe));

exit(ms_test_summary());
