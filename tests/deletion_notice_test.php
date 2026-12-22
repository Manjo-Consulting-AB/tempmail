<?php
/**
 * The subscription notice shown when an account holder asks for the account to
 * be deleted (#483): paddleDeletionNoticeNeeded() on SQLite, then the real
 * pro_profile_page.php and pro_profile.php through the probe docroot.
 *
 *   php tests/deletion_notice_test.php
 */

define('TEMPMAIL_APP', true);

require_once __DIR__ . '/lib/profile_probe.php';
require_once dirname(__DIR__) . '/paddle_sync.php';
require_once dirname(__DIR__) . '/i18n.php';

$logs = [];
function logMessage($level, $message, $context = null): void {
    global $logs;
    $logs[] = [$level, $message, $context];
}
function tableHasColumn($table, $column): bool {
    global $pdo;
    $stmt = $pdo->prepare('SELECT COUNT(*) FROM pragma_table_info(?) WHERE name = ?');
    $stmt->execute([$table, $column]);
    return (int) $stmt->fetchColumn() > 0;
}

$failed = 0;
function check(string $label, bool $ok): void {
    global $failed;
    echo ($ok ? '[OK]  ' : '[FEL] ') . $label . "\n";
    $failed += $ok ? 0 : 1;
}

echo "== paddleDeletionNoticeNeeded() ==\n";
check('the shared check exists', function_exists('paddleDeletionNoticeNeeded'));
if (function_exists('paddleDeletionNoticeNeeded')) {
$pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdo->exec('CREATE TABLE pro_users (id INTEGER PRIMARY KEY, email_hash TEXT)');
$pdo->exec("INSERT INTO pro_users VALUES (1, 'h1'), (2, 'h2')");
check('a missing table gives no notice', paddleDeletionNoticeNeeded($pdo, 1) === false);
check('... and a WARNING with the user_id', count($logs) === 1 && $logs[0][0] === 'WARNING' && ($logs[0][2]['user_id'] ?? null) === 1);

foreach (paddleSchemaStatements('sqlite') as $sql) {
    $pdo->exec($sql);
}
$set = static function (string $status, ?int $userId, ?string $scheduled = null) use ($pdo): void {
    $pdo->exec('DELETE FROM paddle_subscriptions');
    $pdo->prepare('INSERT INTO paddle_subscriptions (subscription_id, customer_id, pro_user_id, status, scheduled_change_action, occurred_at, updated_at) VALUES (\'sub_1\', \'ctm_1\', ?, ?, ?, \'1\', \'2026-01-01 00:00:00\')')
        ->execute([$userId, $status, $scheduled]);
};
check('no subscription gives no notice', paddleDeletionNoticeNeeded($pdo, 1) === false);
foreach (['active', 'trialing', 'past_due', 'paused'] as $status) {
    $set($status, 1);
    check("a {$status} subscription gives the notice", paddleDeletionNoticeNeeded($pdo, 1) === true);
}
$set('canceled', 1);
check('a canceled subscription gives no notice', paddleDeletionNoticeNeeded($pdo, 1) === false);
$set('active', 1, 'cancel');
check('a subscription already set to be canceled gives no notice', paddleDeletionNoticeNeeded($pdo, 1) === false);
$set('active', 1, 'pause');
check('a scheduled pause still gives the notice', paddleDeletionNoticeNeeded($pdo, 1) === true);
$set('active', 2);
check("another account's subscription gives no notice", paddleDeletionNoticeNeeded($pdo, 1) === false);
$set('active', null);
$pdo->exec('ALTER TABLE paddle_customers ADD COLUMN email_hash TEXT');
$pdo->exec("INSERT INTO paddle_customers (customer_id, email_hash, occurred_at, updated_at) VALUES ('ctm_1', 'h1', '1', '2026-01-01 00:00:00')");
check('one linked only through the Paddle customer gives the notice', paddleDeletionNoticeNeeded($pdo, 1) === true);
check('... to that account only', paddleDeletionNoticeNeeded($pdo, 2) === false);

}

echo "== The profile page and the mails ==\n";
$probe = ms_pp_build(dirname(__DIR__));
$root = $probe['root'];
$userId = $probe['ids']['trial'];
$subscription = static fn(string $status): callable => static function (PDO $pdo, array $ids) use ($status): void {
    ms_pp_paddle_rows($pdo, $ids['trial']);
    $pdo->prepare('UPDATE paddle_subscriptions SET status = ?')->execute([$status]);
};

/** Runs one pro_profile.php action and returns [JSON answer, the mail it sent]. */
$send = static function (array $post) use ($root, $userId): array {
    $mailLog = $root . '/mail.log';
    @unlink($mailLog);
    $env = [
        'PROBE_PAGE' => 'pro_profile.php', 'PROBE_METHOD' => 'POST', 'PROBE_USER_ID' => (string) $userId, 'PROBE_USER_EMAIL' => 'trial@example.com',
        'PROBE_POST' => (string) json_encode($post), 'PROBE_GET' => '[]', 'PROBE_ORIGIN' => MS_TEST_ORIGIN,
        'PROBE_SQLITE' => ms_test_probe_sqlite($root), 'PROBE_SESSION_ID' => 'msprobe1', 'PATH' => (string) (getenv('PATH') ?: '/usr/bin:/bin'),
    ];
    // The trailing '#' comments out the -f envelope option mail() appends.
    $proc = proc_open([PHP_BINARY, '-d', 'display_errors=0', '-d', 'sendmail_path=cat >> ' . escapeshellarg($mailLog) . ' #', $root . '/ms_probe_runner.php'],
        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $root, $env);
    $out = (string) stream_get_contents($pipes[1]);
    stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    proc_close($proc);
    return [json_decode(trim($out), true), str_replace("\r\n", "\n", (string) @file_get_contents($mailLog))];
};

$button = t('profile.account.billing_btn', [], 'en');
$pageNotice = htmlspecialchars(t('profile.delete_subscription.notice', ['button' => $button], 'en'));
$mailNotice = t('mail.delete_subscription.notice', ['button' => $button], 'en');
foreach (['a live' => [$subscription('active'), true], 'a canceled' => [$subscription('canceled'), false], 'no' => [null, false]] as $label => [$setup, $expected]) {
    ms_pp_reset($probe, $setup);
    $page = ms_test_request($root, ['page' => 'pro_profile_page.php', 'method' => 'GET', 'user_id' => $userId, 'user_email' => 'trial@example.com'])['stdout'];
    check("{$label} subscription: the page renders", str_contains($page, 'id="deleteAccountBtn"'));
    check("{$label} subscription: notice by the delete button " . ($expected ? 'shown' : 'absent'), str_contains($page, $pageNotice) === $expected && str_contains($page, 'id="deleteSubscriptionNotice"') === $expected);
    check("{$label} subscription: the confirm dialog " . ($expected ? 'carries it' : 'is unchanged'), str_contains($page, "Continue?') + '\\n\\n' + ") === $expected);

    [$answer, $mail] = $send(['action' => 'delete_account']);
    check("{$label} subscription: the request still succeeds", ($answer['success'] ?? null) === true);
    check("{$label} subscription: deletion mail " . ($expected ? 'carries' : 'lacks') . ' the notice', str_contains($mail, 'confirm_profile_change=') && str_contains($mail, "Hello,\n\n" . $mailNotice . "\n\n") === $expected);

    $db = ms_test_db(ms_test_probe_sqlite($root));
    $pendingId = (int) $db->query('SELECT MAX(id) FROM pending_profile_changes')->fetchColumn();
    $db = null;
    [$answer, $mail] = $send(['action' => 'resend_pending_change', 'id' => (string) $pendingId]);
    check("{$label} subscription: resent mail " . ($expected ? 'carries' : 'lacks') . ' the notice', ($answer['success'] ?? null) === true && str_contains($mail, "Hello,\n\n" . $mailNotice . "\n\n") === $expected);
}
ms_test_cleanup($root);

echo $failed === 0 ? "All checks passed.\n" : "$failed check(s) failed.\n";
exit($failed === 0 ? 0 : 1);
