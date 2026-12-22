<?php
/**
 * Account lifecycle in cron/cleanup.php: the margin before an ended Pro
 * account's settings are cleared, and the warning an inactive account must
 * have had before it is deleted. cron/cleanup.php runs a whole cleanup when
 * included, so the two functions are cut out of it and run on SQLite.
 *
 * Usage: php tests/cleanup_lifecycle_test.php
 */
if (php_sapi_name() !== 'cli') {
    exit(1);
}
error_reporting(E_ALL & ~E_DEPRECATED);

$failed = 0;
function check(string $label, bool $ok): void {
    global $failed;
    echo ($ok ? '[OK]  ' : '[FAIL] ') . $label . "\n";
    $failed += $ok ? 0 : 1;
}

/** Lets MySQL's date and multi-table delete syntax run on SQLite. */
class LifecyclePdo extends PDO {
    public function prepare(string $query, array $options = []): PDOStatement|false {
        $query = preg_replace('/DATE_SUB\(NOW\(\), INTERVAL (\?|\d+) DAY\)/', 'DAYS_AGO($1)', $query);
        $query = str_replace(
            'DELETE d FROM pro_webhook_deliveries d JOIN pro_webhooks w ON w.id = d.webhook_id WHERE w.user_id = ?',
            'DELETE FROM pro_webhook_deliveries WHERE webhook_id IN (SELECT id FROM pro_webhooks WHERE pro_webhooks.user_id = ?)',
            $query
        );
        return parent::prepare($query, $options);
    }
}

function ago(float $days): string {
    return date('Y-m-d H:i:s', (int)(time() - $days * 86400));
}

$pdo = new LifecyclePdo('sqlite::memory:');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->sqliteCreateFunction('NOW', static fn() => ago(0), 0);
$pdo->sqliteCreateFunction('DAYS_AGO', static fn($d) => ago((float)$d), 1);
foreach ([
    'CREATE TABLE pro_users (id INTEGER PRIMARY KEY, email_enc TEXT, email_hash TEXT, account_type TEXT, pro_expires_at TEXT, created_at TEXT, last_login_at TEXT, inactivity_warned_at TEXT, digest_enabled INTEGER DEFAULT 1, address_ttl_days INTEGER DEFAULT 7, feed_token TEXT)',
    'CREATE TABLE temp_emails (id INTEGER PRIMARY KEY, pro_user_id INTEGER, unique_address TEXT, is_personal INTEGER, feed_token TEXT)',
    'CREATE TABLE stored_emails (id INTEGER PRIMARY KEY, temp_email_id INTEGER)',
    'CREATE TABLE pro_webhooks (id INTEGER PRIMARY KEY, user_id INTEGER, filter_mode TEXT)',
    'CREATE TABLE pro_webhook_deliveries (id INTEGER PRIMARY KEY, webhook_id INTEGER, user_id INTEGER)',
    'CREATE TABLE login_tokens (user_id INTEGER)',
    'CREATE TABLE pending_profile_changes (user_id INTEGER)',
    'CREATE TABLE pro_user_totp (user_id INTEGER)',
    'CREATE TABLE pro_user_recovery_codes (user_id INTEGER)',
    'CREATE TABLE pro_trusted_devices (user_id INTEGER)',
    'CREATE TABLE paddle_subscriptions (subscription_id TEXT, customer_id TEXT, pro_user_id INTEGER, status TEXT)',
    'CREATE TABLE paddle_customers (customer_id TEXT, email_hash TEXT)',
] as $sql) {
    $pdo->exec($sql);
}

$missing = [];
$mailAccepted = true;
$mailed = [];
function logMessage(...$a): void {}
function tableHasColumn(string $table, string $column): bool {
    global $pdo, $missing;
    if (in_array("$table.$column", $missing, true)) {
        return false;
    }
    return in_array($column, $pdo->query("PRAGMA table_info($table)")->fetchAll(PDO::FETCH_COLUMN, 1), true);
}
function feedTokenColumnsExist(string $table): bool { return false; }
function piiEmailOpen($enc, array $context = []): ?string { return $enc; }
function sendInactivityWarningEmail($email, $userId = null): bool {
    global $mailAccepted, $mailed;
    $mailed[] = (int)$userId;
    return $mailAccepted;
}
function cleanupEmailAttachments($emailId): array { return ['attachments' => 0, 'files' => 0]; }
function addressCooldownSettings(): array { return [6, 30]; }
function addressCooldownAdd(...$a): void {}
function deleteDirectAdminForwarder($alias): void {}
function proRememberRevokeAllFor($userId): void {}
function mcpTokensRevokeAllFor($userId): void {}
class TwoFactorAuth { public static function ensureSchema($pdo): void {} }

$config = ['cleanup' => ['regular_inactivity_warn_days' => 335, 'regular_inactivity_days' => 365]];
$source = (string)file_get_contents(__DIR__ . '/../cron/cleanup.php');
if (preg_match('/^const PRO_DOWNGRADE_MARGIN_DAYS = .*?;$/m', $source, $m)) {
    eval($m[0]);
}
$source .= "\n" . (string)file_get_contents(__DIR__ . '/../paddle_sync.php');
foreach (['paddleLiveSubscriptionSql', 'cleanupExpiredProUsers', 'cleanupInactiveRegularAccounts'] as $name) {
    if (!preg_match('/^function ' . $name . '\(.*?^\}$/ms', $source, $m)) {
        fwrite(STDERR, "$name() not found\n");
        exit(1);
    }
    eval($m[0]);
}

function user(int $id, array $row): void {
    global $pdo;
    $row += ['id' => $id, 'email_enc' => "u$id@example.com", 'email_hash' => "h$id", 'account_type' => 'regular', 'created_at' => ago(800)];
    $pdo->prepare('INSERT INTO pro_users (' . implode(',', array_keys($row)) . ') VALUES (' . implode(',', array_fill(0, count($row), '?')) . ')')
        ->execute(array_values($row));
}
function row(int $id): ?array {
    global $pdo;
    return $pdo->query("SELECT * FROM pro_users WHERE id = $id")->fetch(PDO::FETCH_ASSOC) ?: null;
}
function reset_db(): void {
    global $pdo, $mailed, $mailAccepted, $missing;
    foreach (['pro_users', 'temp_emails', 'pro_webhooks', 'paddle_subscriptions', 'paddle_customers'] as $t) {
        $pdo->exec("DELETE FROM $t");
    }
    $mailed = [];
    $mailAccepted = true;
    $missing = [];
}

echo "== Ended Pro accounts ==\n";
user(1, ['account_type' => 'pro', 'pro_expires_at' => ago(2), 'feed_token' => 'tok']);
user(2, ['account_type' => 'pro', 'pro_expires_at' => ago(4), 'feed_token' => 'tok']);
$pdo->exec("INSERT INTO pro_webhooks (id, user_id, filter_mode) VALUES (1, 1, 'all'), (2, 2, 'all')");
cleanupExpiredProUsers();
$u = row(1);
check('2 days after the end: account type, feed token, digest and lifetime are untouched',
    $u['account_type'] === 'pro' && $u['feed_token'] === 'tok' && (int)$u['digest_enabled'] === 1 && (int)$u['address_ttl_days'] === 7);
check('2 days after the end: webhooks are not paused', $pdo->query('SELECT filter_mode FROM pro_webhooks WHERE id = 1')->fetchColumn() === 'all');
$u = row(2);
check('4 days after the end: the account is downgraded and its settings cleared',
    $u['account_type'] === 'regular' && $u['feed_token'] === null && (int)$u['digest_enabled'] === 0 && (int)$u['address_ttl_days'] === 1);
check('4 days after the end: webhooks are paused', $pdo->query('SELECT filter_mode FROM pro_webhooks WHERE id = 2')->fetchColumn() === 'paused');

echo "== Inactive accounts ==\n";
reset_db();
user(10, ['last_login_at' => ago(400)]);
cleanupInactiveRegularAccounts();
check('an overdue account without a warning is warned, not deleted', row(10) !== null && $mailed === [10] && row(10)['inactivity_warned_at'] !== null);
cleanupInactiveRegularAccounts();
check('the next run neither warns again nor deletes', row(10) !== null && $mailed === [10]);
$pdo->prepare('UPDATE pro_users SET inactivity_warned_at = ? WHERE id = 10')->execute([ago(29)]);
cleanupInactiveRegularAccounts();
check('29 days after the warning the account is still there', row(10) !== null);
$pdo->prepare('UPDATE pro_users SET inactivity_warned_at = ? WHERE id = 10')->execute([ago(31)]);
cleanupInactiveRegularAccounts();
check('31 days after the warning the account is deleted', row(10) === null);

reset_db();
$mailAccepted = false;
user(11, ['last_login_at' => ago(400)]);
cleanupInactiveRegularAccounts();
cleanupInactiveRegularAccounts();
check('a warning mail() did not accept leaves no mark and no deletion', row(11) !== null && row(11)['inactivity_warned_at'] === null);

reset_db();
user(12, ['last_login_at' => ago(400), 'pro_expires_at' => ago(10)]);
cleanupInactiveRegularAccounts();
check('time with Pro does not count as inactivity', row(12) !== null && $mailed === []);

reset_db();
user(13, ['last_login_at' => ago(900), 'pro_expires_at' => ago(400), 'inactivity_warned_at' => ago(500)]);
cleanupInactiveRegularAccounts();
check('a warning older than the end of Pro does not count: warned again, not deleted', row(13) !== null && $mailed === [13]);

reset_db();
$pdo->exec('INSERT INTO pro_webhook_deliveries (webhook_id, user_id) VALUES (999, 16), (999, 14)');
user(14, ['last_login_at' => ago(400), 'inactivity_warned_at' => ago(40)]);
user(15, ['last_login_at' => ago(400), 'inactivity_warned_at' => ago(40)]);
user(16, ['last_login_at' => ago(400), 'inactivity_warned_at' => ago(40)]);
user(17, ['last_login_at' => ago(400), 'inactivity_warned_at' => ago(40)]);
$pdo->exec("INSERT INTO paddle_subscriptions VALUES ('s14', 'c14', 14, 'active'), ('s15', 'c15', NULL, 'past_due'), ('s16', 'c16', 16, 'canceled')");
$pdo->exec("INSERT INTO paddle_customers VALUES ('c15', 'h15')");
cleanupInactiveRegularAccounts();
check('an account with a live subscription is kept', row(14) !== null);
check('... also one linked only through the Paddle customer', row(15) !== null);
check('a canceled subscription and no subscription do not keep an account', row(16) === null && row(17) === null);
check('a removed account\'s delivery records go by user id too',
    $pdo->query('SELECT user_id FROM pro_webhook_deliveries')->fetchAll(PDO::FETCH_COLUMN) == [14]);

foreach (['pro_users.pro_expires_at', 'pro_users.inactivity_warned_at', 'paddle_subscriptions.pro_user_id'] as $column) {
    reset_db();
    user(18, ['last_login_at' => ago(400), 'inactivity_warned_at' => ago(40)]);
    $missing = [$column];
    cleanupInactiveRegularAccounts();
    check("without $column nothing is deleted", row(18) !== null);
}

echo $failed === 0 ? "All checks passed.\n" : "$failed check(s) failed.\n";
exit($failed === 0 ? 0 : 1);
