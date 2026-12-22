<?php

declare(strict_types=1);

// Internal component, not a page: a direct HTTP request must produce nothing.
if (!defined('TEMPMAIL_APP')) {
    http_response_code(403);
    exit;
}

@require_once __DIR__ . '/IncomingEmail.php';
@require_once __DIR__ . '/StorageResult.php';
@require_once __DIR__ . '/AttachmentStorage.php';

// The retention-hold library (epic #369, step 3/5) lives at the repository root.
// Loaded when it is there and skipped when it is not, so the service — and a
// deploy where the file has not shipped — keeps storing mail exactly as before.
// The hold lookup itself is fail-open too; see activeRetentionHoldDays().
if (is_file(dirname(__DIR__) . '/retention_hold.php')) {
    require_once dirname(__DIR__) . '/retention_hold.php';
}

/**
 * The single internal Email Storage service (epic #169, step 3/10, #191).
 *
 * One entrypoint — `store(IncomingEmail $email, array $options = [])` — owns
 * everything that turns a normalized incoming email into `stored_emails` and
 * `email_attachments` rows. It replaces, for the callers migrated in
 * #192–#195, the inline inserts inventoried in
 * documentaion/EMAIL_STORAGE_ARCHITECTURE.md §3.
 *
 * What it owns: recipient validation, the `temp_emails` / `pro_users.address_ttl_days`
 * ownership and retention lookup, the opt-in duplicate rule, the transactional
 * `stored_emails` insert, attachment persistence, the `emails_processed` /
 * `attachments_processed` statistics that belong to persistence, and a
 * normalized StorageResult.
 *
 * What it deliberately does not do: no webhook or network call of any kind —
 * downstream work is registered as a plain callable through `onStored()` and
 * runs after the commit, which keeps it out of the storage transaction and keeps
 * this class free of any knowledge of a specific consumer (#196). No mailbox
 * housekeeping, no MIME parsing and no user-facing output either. It is not an
 * HTTP endpoint and is guarded against being requested as one.
 *
 * See documentaion/EMAIL_STORAGE_API.md §7 for the option list, the duplicate
 * rule and the failure state machine.
 */
final class EmailStorage
{
    /**
     * Duplicate detection, off unless the caller asks for it. When on, the rule
     * is exactly the one the Python fallback used: same
     * `from_address`, `to_address` and `subject` with `received_at` within ±5
     * minutes. Off by default because `parse.php` does no
     * duplicate check and must keep behaving that way (epic #169,
     * backwards compatibility); no application caller passes it today.
     *
     * Message-ID based detection is a separate option (step 18 of #212).
     */
    public const OPTION_DETECT_DUPLICATES = 'detect_duplicates';

    /**
     * Refuse the message (`rejected`) unless the recipient resolves to a live,
     * unexpired `temp_emails` row — the DirectAdmin pipe's permanent-bounce
     * behaviour. Off by default: the intake stores the email anyway when the
     * address lookup comes up empty, leaving
     * `temp_email_id` NULL, and that has to keep working.
     */
    public const OPTION_REJECT_UNKNOWN_RECIPIENT = 'reject_unknown_recipient';

    /**
     * The exact duplicate rule (#212, step 18): a message is a **duplicate** when
     * a `stored_emails` row already exists with the same `to_address` and the
     * same normalized `message_id` — the rule that stops a message Exim
     * redelivers (because a run of `parse.php` exited 75, #215) from being stored
     * a second time.
     *
     * Scoped per recipient on purpose: one message sent to two of our addresses
     * is stored for both. There is no time window: rows disappear with their
     * retention, and that bounds the rule. A message whose Message-ID normalized
     * to NULL is never a duplicate.
     *
     * Separate from OPTION_DETECT_DUPLICATES, which is left exactly as it is, and
     * inactive until `migrate_message_id.php` has added the column (#228): with
     * no column to look in there is nothing to compare, so the email is stored.
     */
    public const OPTION_DEDUPLICATE_MESSAGE_ID = 'deduplicate_message_id';

    /**
     * The eight columns the intake writes, in the order the pipe uses them.
     * `lastInsertId()` is read straight after this statement, before any
     * attachment insert can move it.
     */
    private const INSERT_SQL = 'INSERT INTO stored_emails (to_address, from_address, subject, body_text, body_html, received_at, expires_at, temp_email_id) VALUES (?, ?, ?, ?, ?, ?, ?, ?)';

    /**
     * The same statement with `message_id` appended, used only when the column
     * exists (`migrate_message_id.php`, #228). The eight-column statement above
     * stays exactly as it was for a database where the migration has not run.
     */
    private const INSERT_SQL_WITH_MESSAGE_ID = 'INSERT INTO stored_emails (to_address, from_address, subject, body_text, body_html, received_at, expires_at, temp_email_id, message_id) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)';

    /** Upper clamp on `pro_users.address_ttl_days`, applied to the retention calculation. */
    private const MAX_RETENTION_DAYS = 18250; // 365 * 50

    /** Local part of a recipient address: the charset `sanitizeLocalPart()` allows. */
    private const LOCAL_PART_PATTERN = '/^[a-z0-9._-]+$/';

    /**
     * Post-storage listeners, registered by callers through onStored() and run
     * once per `stored` result. Plain callables: the service knows nothing
     * about webhooks, statistics or anything else a listener does (#196).
     *
     * @var list<callable(array<string, mixed>): void>
     */
    private array $storedListeners = [];

    private PDO $pdo;
    private bool $debug;
    private AttachmentStorage $attachmentStorage;

    /**
     * Whether `stored_emails.message_id` exists, probed once per instance (see
     * hasMessageIdColumn()). `null` means "not asked yet".
     */
    private ?bool $hasMessageIdColumn = null;

    /**
     * Whether `pro_users.account_type` exists, probed once per instance (see
     * hasAccountTypeColumn()). `null` means "not asked yet".
     */
    private ?bool $hasAccountTypeColumn = null;

    public function __construct(PDO $pdo, bool $debug = false)
    {
        $this->pdo = $pdo;
        $this->debug = $debug;
        $this->attachmentStorage = new AttachmentStorage($pdo, dirname(__DIR__) . '/attachments', 'attachments', $debug);
    }

    /**
     * Register a post-storage listener: a plain callable invoked once for every
     * `stored` result, after the email and its attachments are committed and
     * outside every transaction the service opened (#196).
     *
     * The service deliberately knows nothing about what a listener does — the
     * Pro webhook consumer is one such listener
     * (EmailStorage/PostStorageWebhooks.php) and the service never names it.
     * Each listener runs inside its own try/catch: one that throws is logged and
     * cannot affect the stored email, the result or the listeners after it.
     *
     * @param callable(array<string, mixed>): void $listener Receives the
     *        normalized values written to `stored_emails` — `stored_email_id`,
     *        `to_address`, `from_address`, `subject`, `message_id`, `body_text`,
     *        `body_html`, `received_at`, `expires_at`, `temp_email_id`,
     *        `pro_user_id` — so a listener never needs the row or the schema to
     *        do its work.
     */
    public function onStored(callable $listener): void
    {
        $this->storedListeners[] = $listener;
    }

    /**
     * Store one normalized incoming email.
     *
     * @param array{detect_duplicates?: bool, reject_unknown_recipient?: bool, deduplicate_message_id?: bool} $options
     *        All default to off; see OPTION_DETECT_DUPLICATES,
     *        OPTION_REJECT_UNKNOWN_RECIPIENT and OPTION_DEDUPLICATE_MESSAGE_ID.
     */
    public function store(IncomingEmail $email, array $options = []): StorageResult
    {
        $detectDuplicates = !empty($options[self::OPTION_DETECT_DUPLICATES]);
        $rejectUnknownRecipient = !empty($options[self::OPTION_REJECT_UNKNOWN_RECIPIENT]);

        $toAddress = trim($email->toAddress);
        $localPart = $this->localPartOf($toAddress);
        if ($localPart === null) {
            $this->log('WARNING', 'EmailStorage rejected an email: unusable recipient address', ['to_address' => $toAddress]);
            return StorageResult::rejected('Recipient is not a usable address');
        }

        try {
            $ownership = $this->resolveOwnership($localPart);
        } catch (\Throwable $e) {
            // Not `rejected`: rejected is a permanent verdict the DirectAdmin
            // pipe turns into a bounce. An unusable database is not a verdict
            // about the message, and the insert that follows would fail anyway.
            $this->log('ERROR', 'EmailStorage could not resolve the recipient address', ['to_address' => $toAddress, 'error' => $e->getMessage()]);
            return StorageResult::failed('Could not resolve the recipient address');
        }

        // The freshly resolved row is authoritative. The DTO's ownership fields
        // are the fallback for an adapter that already looked the address up and
        // whose row has since been deleted, so no context is lost either way.
        if ($ownership !== null) {
            $tempEmailId = $ownership['id'] !== null ? (int)$ownership['id'] : null;
            $proUserId = $ownership['pro_user_id'] !== null ? (int)$ownership['pro_user_id'] : null;
        } else {
            $tempEmailId = $email->tempEmailId;
            $proUserId = $email->proUserId;
        }

        if ($rejectUnknownRecipient) {
            if ($ownership === null) {
                $this->log('WARNING', 'EmailStorage rejected an email: no address row for the recipient', ['to_address' => $toAddress]);
                return StorageResult::rejected('No address row for the recipient');
            }
            if ($this->hasExpired($ownership['expires_at'] ?? null)) {
                $this->log('WARNING', 'EmailStorage rejected an email: the recipient address has expired', ['to_address' => $toAddress, 'expires_at' => $ownership['expires_at']]);
                return StorageResult::rejected('Recipient address has expired');
            }
        }

        // Persistence-time normalization, so the value checked for duplicates is
        // the value the row receives. The `(no subject)` fallback is the pipe's
        // (a null *or* empty subject); an absent sender becomes '' as on both
        // PHP paths. Bodies are stored exactly as the adapter sanitized them.
        $fromAddress = $email->fromAddress ?? '';
        $subject = ($email->subject !== null && $email->subject !== '') ? $email->subject : '(no subject)';
        $messageId = $this->normalizeMessageId($email->messageId);
        $receivedAt = $email->receivedAt->format('Y-m-d H:i:s');
        $expiresAt = $this->resolveExpiresAt($email, $ownership, $proUserId);

        if ($detectDuplicates) {
            try {
                $alreadyStored = $this->isDuplicate($fromAddress, $toAddress, $subject, $receivedAt);
            } catch (\Throwable $e) {
                // Asked to check and unable to answer: fail closed. Writing here
                // would silently defeat the opt-in, and a caller that asks for
                // it can retry the message.
                $this->log('ERROR', 'EmailStorage could not complete the duplicate check', ['to_address' => $toAddress, 'error' => $e->getMessage()]);
                return StorageResult::failed('Could not complete the duplicate check');
            }

            if ($alreadyStored) {
                $this->log('INFO', 'EmailStorage skipped an already stored email', ['to_address' => $toAddress, 'subject' => $subject]);
                return StorageResult::duplicate('An identical message was stored within the last 5 minutes');
            }
        }

        // The exact rule (#212, step 18): same recipient, same normalized
        // Message-ID. The check is skipped when the Message-ID normalized to
        // NULL — a message that carries no usable id is never a duplicate — and
        // when the column does not exist yet (migrate_message_id.php, #228),
        // which is a database where every email is stored exactly as before.
        if (!empty($options[self::OPTION_DEDUPLICATE_MESSAGE_ID]) && $messageId !== null && $this->hasMessageIdColumn()) {
            try {
                $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM stored_emails WHERE to_address = ? AND message_id = ?');
                $stmt->execute([$toAddress, $messageId]);
                $redelivered = (int)$stmt->fetchColumn() > 0;
            } catch (\Throwable $e) {
                // Asked to check and unable to answer: fail closed, exactly as
                // the check above does. Writing here would silently defeat the
                // opt-in, and the pipe defers (exit 75) so Exim retries.
                $this->log('ERROR', 'EmailStorage could not complete the Message-ID duplicate check', [
                    'to_address' => $toAddress,
                    'message_id' => $messageId,
                    'error' => $e->getMessage(),
                ]);
                return StorageResult::failed('Could not complete the Message-ID duplicate check');
            }

            if ($redelivered) {
                $this->log('INFO', 'EmailStorage skipped a redelivered message', [
                    'to_address' => $toAddress,
                    'message_id' => $messageId,
                ]);
                return StorageResult::duplicate('A message with this Message-ID is already stored for this recipient');
            }
        }

        $emailId = $this->insertEmail($email, $toAddress, $fromAddress, $subject, $receivedAt, $expiresAt, $tempEmailId, $messageId);
        if ($emailId === null) {
            return StorageResult::failed('Could not write the stored_emails row');
        }

        $this->bumpStat('emails_processed', 1);

        // Outside the email's transaction, and after it: an attachment is
        // allowed to fail without undoing the email, which is what both intake
        // paths do today (architecture doc §5).
        [$warnings, $saved] = $this->persistAttachments($emailId, $email->attachments);

        $result = StorageResult::stored($emailId, $warnings, $saved > 0 ? 'Stored with ' . $saved . ' attachment(s)' : '');

        // The single post-success integration point (#196): everything that
        // follows from a stored email starts here, after the commits above and
        // outside them, so no listener can hold the persistence transaction open
        // — or be rolled back with it.
        $this->notifyStored([
            'stored_email_id' => $emailId,
            'to_address' => $toAddress,
            'from_address' => $fromAddress,
            'subject' => $subject,
            'message_id' => $messageId,
            'body_text' => $email->bodyText,
            'body_html' => $email->bodyHtml,
            'received_at' => $receivedAt,
            'expires_at' => $expiresAt !== null ? $expiresAt->format('Y-m-d H:i:s') : null,
            'temp_email_id' => $tempEmailId,
            'pro_user_id' => $proUserId,
        ]);

        return $result;
    }

    /**
     * Run the registered post-storage listeners for an email that is stored.
     *
     * Only ever reached for a `stored` result, once the email row (and each
     * attachment) is committed. A caller that holds a transaction open around
     * store() has committed nothing yet, so the listeners are skipped there and
     * the skip is logged rather than run against an uncommitted row.
     *
     * @param array<string, mixed> $context The values written to `stored_emails`.
     */
    private function notifyStored(array $context): void
    {
        if ($this->storedListeners === []) {
            return;
        }

        if ($this->pdo->inTransaction()) {
            $this->log('WARNING', 'EmailStorage skipped post-storage listeners: the caller has not committed yet', ['stored_email_id' => $context['stored_email_id'] ?? null]);
            return;
        }

        foreach ($this->storedListeners as $listener) {
            try {
                $listener($context);
            } catch (\Throwable $e) {
                // Downstream work is allowed to fail without undoing the email,
                // exactly as a webhook enqueue failure always has been.
                $this->log('WARNING', 'EmailStorage post-storage listener failed', [
                    'stored_email_id' => $context['stored_email_id'] ?? null,
                    'to_address' => $context['to_address'] ?? null,
                    'error' => $e->getMessage(),
                ]);
            }
        }
    }

    /**
     * Insert the `stored_emails` row inside a transaction: either it is written
     * completely or nothing is written at all.
     *
     * @return ?int the new row id, or null when the insert failed.
     */
    private function insertEmail(
        IncomingEmail $email,
        string $toAddress,
        string $fromAddress,
        string $subject,
        string $receivedAt,
        ?DateTimeImmutable $expiresAt,
        ?int $tempEmailId,
        ?string $messageId
    ): ?int {
        // A caller already holding a transaction open owns the commit; opening a
        // second one would throw, and rolling back the outer one from here would
        // discard the caller's own work.
        $ownsTransaction = !$this->pdo->inTransaction();

        // Probed before the transaction is opened: the answer is a property of
        // the schema, not of this insert, and a probe that failed inside the
        // transaction would be indistinguishable from the insert failing.
        $withMessageId = $this->hasMessageIdColumn();

        try {
            if ($ownsTransaction) {
                $this->pdo->beginTransaction();
            }

            $values = [
                $toAddress,
                $fromAddress,
                $subject,
                $email->bodyText,
                $email->bodyHtml,
                $receivedAt,
                $expiresAt !== null ? $expiresAt->format('Y-m-d H:i:s') : null,
                $tempEmailId,
            ];
            if ($withMessageId) {
                $values[] = $messageId;
            }

            $stmt = $this->pdo->prepare($withMessageId ? self::INSERT_SQL_WITH_MESSAGE_ID : self::INSERT_SQL);
            $inserted = $stmt->execute($values);

            if ($inserted === false) {
                $info = $stmt->errorInfo();
                throw new RuntimeException('stored_emails INSERT returned false: ' . implode(', ', is_array($info) ? $info : []));
            }

            // Read immediately: an attachment insert would move it.
            $emailId = (int)$this->pdo->lastInsertId();

            if ($ownsTransaction) {
                $this->pdo->commit();
            }
        } catch (\Throwable $e) {
            if ($ownsTransaction && $this->pdo->inTransaction()) {
                try {
                    $this->pdo->rollBack();
                } catch (\Throwable $rollbackError) {
                    $this->log('ERROR', 'EmailStorage could not roll back a failed stored_emails insert', ['to_address' => $toAddress, 'error' => $rollbackError->getMessage()]);
                }
            }
            $this->log('ERROR', 'EmailStorage could not write stored_emails', ['to_address' => $toAddress, 'subject' => $subject, 'error' => $e->getMessage()]);
            return null;
        }

        return $emailId;
    }

    /**
     * Whether `stored_emails.message_id` exists yet — the column arrives with
     * `migrate_message_id.php` (#228) and a deploy where it has not run has to
     * keep storing mail exactly as before.
     *
     * The probe is a zero-row SELECT rather than an `information_schema` lookup
     * on purpose: the same statement answers on MySQL and on the SQLite
     * database the test harness brings, so the column decision is taken by the
     * same code in both. Asked once per instance; the schema does not change
     * under a running process.
     */
    private function hasMessageIdColumn(): bool
    {
        if ($this->hasMessageIdColumn !== null) {
            return $this->hasMessageIdColumn;
        }

        try {
            $this->pdo->query('SELECT message_id FROM stored_emails LIMIT 0');
            $this->hasMessageIdColumn = true;
        } catch (\Throwable $e) {
            $this->hasMessageIdColumn = false;
        }

        return $this->hasMessageIdColumn;
    }

    /**
     * The `Message-ID` as it is worth storing: one pair of surrounding angle
     * brackets and the surrounding whitespace are stripped, and anything that
     * is empty, longer than the column's 255 bytes, or carries whitespace or
     * control characters is not an id at all and is stored as NULL rather than
     * as junk. The case is left alone — a Message-ID is case-sensitive by
     * RFC 5322, and a later duplicate rule compares it as received (#229).
     */
    private function normalizeMessageId(?string $raw): ?string
    {
        if ($raw === null) {
            return null;
        }

        $messageId = trim($raw);
        if (str_starts_with($messageId, '<') && str_ends_with($messageId, '>')) {
            $messageId = trim(substr($messageId, 1, -1));
        }

        if ($messageId === '' || strlen($messageId) > 255) {
            return null;
        }
        if (preg_match('/[\x00-\x20\x7F]/', $messageId) === 1) {
            return null;
        }

        return $messageId;
    }

    /**
     * Persist attachments for an email that is already stored, keeping whatever
     * succeeds. This is the one attachment-persistence path: store() uses it for
     * an email's own (MailParser) attachments. It is public because #195 added
     * it for an adapter whose attachments could not travel in the DTO, since the
     * email row had to exist first; that adapter was removed in #212, so nothing
     * outside the service calls it today.
     *
     * @param list<EmailAttachment> $attachments
     * @return array{0: list<string>, 1: int} warnings and the number stored.
     */
    public function persistAttachments(int $emailId, array $attachments): array
    {
        $warnings = [];
        $saved = 0;

        foreach ($attachments as $attachment) {
            if (!$attachment instanceof EmailAttachment) {
                $warnings[] = 'An attachment was skipped: not an EmailAttachment';
                $this->log('WARNING', 'EmailStorage skipped an attachment that is not an EmailAttachment', ['email_id' => $emailId]);
                continue;
            }

            try {
                $this->attachmentStorage->save($attachment, $emailId);
                $saved++;
            } catch (\Throwable $e) {
                // The attachment left no row and no file behind; the email stays.
                $warnings[] = 'Attachment "' . $attachment->filename . '" was not stored';
                $this->log('WARNING', 'EmailStorage kept an email whose attachment failed', ['email_id' => $emailId, 'filename' => $attachment->filename, 'error' => $e->getMessage()]);
            }
        }

        // The counter belongs to persistence (§7.6), so it follows the
        // attachments regardless of which entrypoint handed them over.
        if ($saved > 0) {
            $this->bumpStat('attachments_processed', $saved);
        }

        return [$warnings, $saved];
    }

    /**
     * The `temp_emails` row for a recipient, or null when there is none.
     *
     * `is_personal` rides along for the retention-hold extension (#369): only a
     * Sticky address' mail is extended while its owner holds.
     *
     * @return ?array{id: mixed, expires_at: mixed, pro_user_id: mixed, is_personal: mixed}
     * @throws \Throwable when the lookup itself fails, so the caller can tell
     *         "no such address" (a verdict) from "the database is unusable".
     */
    private function resolveOwnership(string $localPart): ?array
    {
        $stmt = $this->pdo->prepare('SELECT id, expires_at, pro_user_id, is_personal FROM temp_emails WHERE unique_address = ? LIMIT 1');
        $stmt->execute([$localPart]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    /**
     * The retention the row is written with, computed exactly as the intake
     * computed it: a Pro-owned address gets `pro_users.address_ttl_days` counted
     * from the message's own `received_at`; otherwise the address' own expiry.
     * A failed TTL lookup falls back rather than failing the store, as before.
     *
     * Since epic #369 step 3/5 a **Sticky** address whose owner is still Pro and
     * has an active retention hold is instead retained for
     * `received_at + max(address_ttl_days, hold days)`. The hold can only
     * lengthen the window, never shorten it, and every other case — a Timed
     * address, an anonymous address, a lapsed owner, no hold, no table — keeps
     * the behaviour above byte for byte.
     */
    private function resolveExpiresAt(IncomingEmail $email, ?array $ownership, ?int $proUserId): ?DateTimeImmutable
    {
        if ($proUserId !== null) {
            $ttlDays = $this->proAddressTtlDays($proUserId);
            if ($ttlDays !== null) {
                $retentionDays = max(1, min(self::MAX_RETENTION_DAYS, $ttlDays));

                // A longer window is a Pro setting, and it stays stored for a
                // while after Pro has ended (cron/cleanup.php).
                if ($retentionDays > 1 && $this->ownerIsPro($proUserId) === false) {
                    $retentionDays = 1;
                }

                // Checked in this order so no query is spent when it cannot
                // matter: the Sticky test is free, the entitlement and the hold
                // are one lookup each and only for a Sticky address of an owner
                // who is still Pro.
                if ($this->isStickyAddress($ownership) && $this->ownerIsPro($proUserId) === true) {
                    $holdDays = $this->activeRetentionHoldDays($proUserId);
                    if ($holdDays !== null) {
                        $retentionDays = max($retentionDays, min(self::MAX_RETENTION_DAYS, $holdDays));
                    }
                }

                return $email->receivedAt->modify('+' . $retentionDays . ' days');
            }
        }

        if ($ownership !== null && !empty($ownership['expires_at'])) {
            try {
                return new DateTimeImmutable((string)$ownership['expires_at']);
            } catch (\Throwable $e) {
                $this->log('WARNING', 'EmailStorage could not read the address expiry', ['expires_at' => $ownership['expires_at'], 'error' => $e->getMessage()]);
            }
        }

        return $email->expiresAt;
    }

    /** Whether the resolved address row is a Sticky (personal) address. */
    private function isStickyAddress(?array $ownership): bool
    {
        return $ownership !== null && (int)($ownership['is_personal'] ?? 0) === 1;
    }

    /**
     * Whether the address' owner is entitled to Pro, by the same rule as
     * `proUserIsPro()` in config.php: `account_type = 'pro'` **and**
     * `pro_expires_at` NULL or in the future, falling back to the expiry alone
     * while `migrate_account_types.php` has not added the column. Decided on
     * this service's own connection rather than that helper's global, and
     * fail-closed the same way: a missing row means "not Pro". An error answers
     * null, so it neither adds a hold nor shortens a stored retention window.
     */
    private function ownerIsPro(int $proUserId): ?bool
    {
        try {
            if ($this->hasAccountTypeColumn()) {
                $stmt = $this->pdo->prepare('SELECT account_type, pro_expires_at FROM pro_users WHERE id = ? LIMIT 1');
                $stmt->execute([$proUserId]);
                $row = $stmt->fetch(PDO::FETCH_ASSOC);
                if (!is_array($row)) {
                    return false;
                }

                return $row['account_type'] === 'pro'
                    && ($row['pro_expires_at'] === null || strtotime((string)$row['pro_expires_at']) >= time());
            }

            $stmt = $this->pdo->prepare('SELECT pro_expires_at FROM pro_users WHERE id = ? LIMIT 1');
            $stmt->execute([$proUserId]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!is_array($row)) {
                return false;
            }

            return $row['pro_expires_at'] === null || strtotime((string)$row['pro_expires_at']) >= time();
        } catch (\Throwable $e) {
            $this->log('WARNING', 'EmailStorage could not read the Pro entitlement', ['pro_user_id' => $proUserId, 'error' => $e->getMessage()]);
            return null;
        }
    }

    /**
     * Whether `pro_users.account_type` exists yet, probed once per instance the
     * same way hasMessageIdColumn() probes its own column: a zero-row SELECT
     * that answers on MySQL and SQLite alike. Only decides which branch of
     * ownerIsPro() runs.
     */
    private function hasAccountTypeColumn(): bool
    {
        if ($this->hasAccountTypeColumn !== null) {
            return $this->hasAccountTypeColumn;
        }

        try {
            $this->pdo->query('SELECT account_type FROM pro_users LIMIT 0');
            $this->hasAccountTypeColumn = true;
        } catch (\Throwable $e) {
            $this->hasAccountTypeColumn = false;
        }

        return $this->hasAccountTypeColumn;
    }

    /**
     * The length of the owner's active retention hold, or null when there is
     * none — and for every reason there might not be one: no hold, the table
     * missing (`migrate_retention_holds.php` has not run), the library not
     * loaded, or the lookup itself failing. Fail-open, because this runs on the
     * mail path: a hold lookup may never fail, delay or reject a store, and at
     * worst logs a WARNING naming the account.
     */
    private function activeRetentionHoldDays(int $proUserId): ?int
    {
        if (!function_exists('retentionHoldDaysFor')) {
            return null;
        }

        try {
            $days = retentionHoldDaysFor($this->pdo, $proUserId);
        } catch (\Throwable $e) {
            $this->log('WARNING', 'EmailStorage could not read the retention hold', ['pro_user_id' => $proUserId, 'error' => $e->getMessage()]);
            return null;
        }

        return is_int($days) && $days > 0 ? $days : null;
    }

    /**
     * @return ?int `pro_users.address_ttl_days`, or null when there is no row or
     *         the lookup failed — both fall back to the address' own expiry.
     */
    private function proAddressTtlDays(int $proUserId): ?int
    {
        try {
            $stmt = $this->pdo->prepare('SELECT COALESCE(address_ttl_days, 1) AS ttl_days FROM pro_users WHERE id = ? LIMIT 1');
            $stmt->execute([$proUserId]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
        } catch (\Throwable $e) {
            $this->log('WARNING', 'EmailStorage could not read the Pro retention window', ['pro_user_id' => $proUserId, 'error' => $e->getMessage()]);
            return null;
        }

        return is_array($row) && $row['ttl_days'] !== null ? (int)$row['ttl_days'] : null;
    }

    /**
     * The Python fallback's duplicate rule, unchanged: same sender, same
     * recipient, same subject, and a `received_at` within ±5 minutes. It runs
     * against the values this call would write.
     */
    private function isDuplicate(string $fromAddress, string $toAddress, string $subject, string $receivedAt): bool
    {
        $stmt = $this->pdo->prepare(
            'SELECT COUNT(*) FROM stored_emails WHERE from_address = ? AND to_address = ? AND subject = ? AND ABS(TIMESTAMPDIFF(MINUTE, received_at, ?)) < 5'
        );
        $stmt->execute([$fromAddress, $toAddress, $subject, $receivedAt]);

        return (int)$stmt->fetchColumn() > 0;
    }

    /**
     * Whether an address row's expiry has passed. An unreadable or missing
     * `expires_at` counts as expired, matching the pipe's
     * `strtotime($row['expires_at']) < time()`.
     *
     * @param mixed $expiresAt The raw `temp_emails.expires_at` value.
     */
    private function hasExpired($expiresAt): bool
    {
        $timestamp = strtotime((string)$expiresAt);

        return $timestamp === false || $timestamp < time();
    }

    /**
     * The address' local part, lowercased, or null when the recipient is not a
     * full `local@domain` address with a local part the rest of the codebase
     * would accept (`sanitizeLocalPart()`'s charset and 64-character ceiling).
     */
    private function localPartOf(string $toAddress): ?string
    {
        $parts = explode('@', $toAddress);
        if (count($parts) !== 2) {
            return null;
        }

        $localPart = strtolower($parts[0]);
        if ($localPart === '' || strlen($localPart) > 64 || $parts[1] === '') {
            return null;
        }

        return preg_match(self::LOCAL_PART_PATTERN, $localPart) === 1 ? $localPart : null;
    }

    /**
     * The `email_stats` counters that belong to persistence. Non-blocking: a
     * failure is logged and never changes the result, as before.
     * `emails_total` is not written here — it counts messages *examined*, which
     * was intake; the path that wrote it was removed in #212.
     */
    private function bumpStat(string $statName, int $increment): void
    {
        if (!function_exists('updateStat')) {
            return;
        }

        try {
            updateStat($statName, $increment);
        } catch (\Throwable $e) {
            $this->log('WARNING', 'EmailStorage could not update ' . $statName, ['increment' => $increment, 'error' => $e->getMessage()]);
        }
    }

    private function log(string $level, string $message, array $context = []): void
    {
        if (function_exists('logMessage')) {
            logMessage($level, $message, $context);
            return;
        }
        error_log('[EmailStorage][' . $level . '] ' . $message . ' ' . json_encode($context, JSON_UNESCAPED_SLASHES));
    }
}
