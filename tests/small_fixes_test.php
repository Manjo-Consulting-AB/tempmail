<?php

declare(strict_types=1);

/**
 * The contact form (pro_contact.php) and the stored row of a webhook test
 * delivery (pro_profile.php, webhook_create). Both pages are the real ones,
 * run as subprocesses on SQLite; no MySQL, no outside network.
 *
 * Run with:  php tests/small_fixes_test.php
 */

if (php_sapi_name() !== 'cli') {
    exit(1);
}

require __DIR__ . '/lib/pushover_harness.php';
require __DIR__ . '/lib/auth_probe.php';

$root = dirname(__DIR__);

// ---------------------------------------------------------------------
// 1. The contact form
// ---------------------------------------------------------------------

ms_test_section('1. pro_contact.php');

$probe = ms_auth_probe_build($root);
[$db, $ids] = ms_auth_probe_db($probe, static function (PDO $pdo): void {
    // The tables of migrate_abuse_guard.php that the limit uses or checks for.
    $pdo->exec('CREATE TABLE abuse_counters (scope TEXT NOT NULL, subject TEXT NOT NULL, window_start TEXT NOT NULL, hits INTEGER NOT NULL DEFAULT 0, bytes INTEGER NOT NULL DEFAULT 0, strikes INTEGER NOT NULL DEFAULT 0, PRIMARY KEY (scope, subject, window_start))');
    $pdo->exec('CREATE TABLE address_quarantines (local_part TEXT)');
    $pdo->exec('CREATE TABLE abuse_events (subject TEXT)');
});

/** One submission as alice, whose session still carries an earlier address. */
function ms_contact_send(string $probe, string $db, int $userId, string $message): array
{
    $sid = 'contact' . bin2hex(random_bytes(4));
    ms_auth_probe_session($probe, $sid, ['pro_user_id' => $userId, 'pro_user_email' => 'earlier@example.com']);
    $run = ms_auth_probe_run($probe, 'pro_contact.php', ['method' => 'POST', 'uri' => '/pro_contact.php', 'post' => ['category' => 'Question', 'message' => $message], 'is_pro' => true, 'session_id' => $sid], $db);
    return ['json' => json_decode(trim($run['out']), true), 'log' => $run['log'], 'err' => $run['err']];
}

@unlink($probe . '/mail.log');
$secret = 'Please-keep-this-text-private';
$first = ms_contact_send($probe, $db, $ids['alice'], $secret);
ms_test_same('1a. a message is sent', true, $first['json']['success'] ?? null);
ms_test_check('1b. the log does not hold the message text', !str_contains($first['log'], $secret), $first['log']);
ms_test_check('1c. the log holds user_id and length', str_contains($first['log'], '"user_id":' . $ids['alice']) && str_contains($first['log'], '"length":' . strlen($secret)), $first['log']);
$mail = (string) @file_get_contents($probe . '/mail.log');
ms_test_check('1d. the mail uses the account\'s current address', str_contains($mail, 'Reply-To: alice@example.com') && !str_contains($mail, 'earlier@example.com'), $mail);

for ($i = 2; $i <= 5; $i++) {
    $last = ms_contact_send($probe, $db, $ids['alice'], 'message ' . $i);
}
ms_test_same('1e. the fifth message inside an hour is sent', true, $last['json']['success'] ?? null);
@unlink($probe . '/mail.log');
$sixth = ms_contact_send($probe, $db, $ids['alice'], 'message 6');
ms_test_same('1f. the sixth is refused', false, $sixth['json']['success'] ?? null);
ms_test_same('1g. with the translated message', 'You have sent too many messages. Please try again later.', $sixth['json']['error'] ?? null);
ms_test_same('1h. and no mail goes out', '', (string) @file_get_contents($probe . '/mail.log'));
$other = ms_contact_send($probe, $db, $ids['dave'], 'another account');
ms_test_same('1i. another account has its own limit', true, $other['json']['success'] ?? null);
@unlink($db);
@unlink($db . '.log');
ms_auth_probe_remove($probe);

// ---------------------------------------------------------------------
// 2. The webhook test delivery
// ---------------------------------------------------------------------

ms_test_section('2. pro_profile.php webhook_create: the test delivery is stored');

$probe = ms_test_probe_build($root);
$pdo = ms_test_db(ms_test_probe_sqlite($probe));
$userId = ms_test_seed_user($pdo, 'hooks@example.com', 'pro');
$pdo = null;

// The page only accepts HTTPS and there is no TLS server here, so the probe's
// copy of the page takes the receiver's HTTP status from a file.
$page = file_get_contents($probe . '/pro_profile.php');
$page = str_replace('curl_getinfo($ch, CURLINFO_HTTP_CODE)', "(int) file_get_contents(__DIR__ . '/probe_status')", $page, $patched);
ms_test_check('2. the probe page is patched', $patched > 0);
file_put_contents($probe . '/pro_profile.php', $page);

foreach (['succeeded' => 200, 'failed' => 404] as $status => $code) {
    file_put_contents($probe . '/probe_status', (string) $code);
    $response = ms_test_request($probe, ['page' => 'pro_profile.php', 'user_id' => $userId, 'post' => ['action' => 'webhook_create', 'name' => $status, 'url' => 'https://127.0.0.1:9/hook', 'kind' => 'generic']]);
    $hookId = (int) (ms_test_json("2. webhook_create ({$status})", $response)['id'] ?? 0);
    $pdo = ms_test_db(ms_test_probe_sqlite($probe));
    $row = $pdo->query("SELECT * FROM pro_webhook_deliveries WHERE webhook_id = {$hookId}")->fetch(PDO::FETCH_ASSOC);
    $pdo = null;
    ms_test_same("2. status is {$status}", $status, $row['status'] ?? null);
    ms_test_same("2. response_code of the {$status} test", $code, (int) ($row['response_code'] ?? 0));
    ms_test_same("2. last_error of the {$status} test", $status === 'failed' ? 'HTTP 404' : null, $row['last_error'] ?? null);
}

ms_test_cleanup($probe);
exit(ms_test_summary());
