<?php

declare(strict_types=1);

/**
 * Retention of webhook delivery records and sign-in records (retention_sweeps.php),
 * emptying on success (ImapProcessor::dispatchDelivery()) and requeueing.
 *
 * Run with:  php tests/retention_sweeps_test.php
 *
 * SQLite and a local PHP built-in server; no MySQL, no outside network.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
error_reporting(E_ALL & ~E_DEPRECATED);

$repo = dirname(__DIR__);
$failed = 0;
function check(string $label, bool $ok): void
{
    global $failed;
    echo ($ok ? '[OK]  ' : '[FAIL] ') . $label . "\n";
    $failed += $ok ? 0 : 1;
}

$tmp = sys_get_temp_dir() . '/ms_retention_' . bin2hex(random_bytes(6));
mkdir($tmp . '/cron', 0700, true);
$server = null;
register_shutdown_function(static function () use ($tmp, &$server): void {
    if (is_resource($server)) {
        proc_terminate($server);
        proc_close($server);
    }
    foreach (['cron/_guard.php', 'cron/requeue-webhook-delivery.php', 'retention_sweeps.php', 'config.php', 'server.php', 'db.sqlite'] as $file) {
        @unlink($tmp . '/' . $file);
    }
    @rmdir($tmp . '/cron');
    @rmdir($tmp);
});

if (is_file($repo . '/retention_sweeps.php')) {
    require $repo . '/retention_sweeps.php';
}
define('TEMPMAIL_APP', true);
require $repo . '/php_imap_processor.php';

$now = time();
function ago(float $days): string
{
    global $now;
    return date('Y-m-d H:i:s', (int)($now - $days * 86400));
}
function db(string $dsn = 'sqlite::memory:'): PDO
{
    $pdo = new PDO($dsn);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    @$pdo->sqliteCreateFunction('NOW', static fn() => date('Y-m-d H:i:s'), 0);
    $pdo->exec('CREATE TABLE pro_webhooks (id INTEGER PRIMARY KEY, user_id INTEGER, name TEXT, url TEXT, kind TEXT, config TEXT, secret TEXT)');
    $pdo->exec('CREATE TABLE pro_webhook_deliveries (id INTEGER PRIMARY KEY, webhook_id INTEGER, user_id INTEGER, payload TEXT NOT NULL, attempts INTEGER DEFAULT 0, last_error TEXT, status TEXT, next_attempt_at TEXT, response_code INTEGER, response_body TEXT, created_at TEXT, updated_at TEXT)');
    return $pdo;
}
function row(PDO $pdo, int $id): ?array
{
    return $pdo->query("SELECT * FROM pro_webhook_deliveries WHERE id = $id")->fetch(PDO::FETCH_ASSOC) ?: null;
}

echo "== Emptied as soon as delivered ==\n";
file_put_contents($tmp . '/server.php', '<?php http_response_code((int)($_GET["code"] ?? 200)); echo "answer body";');
$socket = stream_socket_server('tcp://127.0.0.1:0');
$port = (int) substr((string) strrchr((string) stream_socket_get_name($socket, false), ':'), 1);
fclose($socket);
$server = proc_open([PHP_BINARY, '-S', "127.0.0.1:{$port}", $tmp . '/server.php'], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
for ($i = 0; $i < 100 && !@fsockopen('127.0.0.1', $port); $i++) {
    usleep(50000);
}
function resolveUrlToPublicTarget(string $url): ?array
{
    return ['host' => '127.0.0.1', 'port' => (int) parse_url($url, PHP_URL_PORT), 'ip' => '127.0.0.1'];
}
$pdo = db();
$processor = new ImapProcessor(['email' => ['domain' => 'example.test']], $pdo);
foreach ([1 => 200, 2 => 500] as $id => $code) {
    $pdo->exec("INSERT INTO pro_webhooks (id, user_id, name, url, kind) VALUES ($id, 1, 'probe', 'http://127.0.0.1:$port/?code=$code', 'generic')");
    $pdo->exec("INSERT INTO pro_webhook_deliveries (id, webhook_id, user_id, payload, status) VALUES ($id, $id, 1, '{\"subject\":\"s\"}', 'pending')");
    $processor->dispatchDelivery($id);
}
$r = row($pdo, 1);
check('a delivered row keeps its status and code and no content', $r['status'] === 'succeeded' && (int)$r['response_code'] === 200 && $r['payload'] === '{}' && $r['response_body'] === null);
$r = row($pdo, 2);
check('a row waiting for a retry keeps its content', $r['status'] === 'pending' && $r['payload'] === '{"subject":"s"}' && $r['response_body'] === 'answer body');

if (!function_exists('retentionSweepWebhookDeliveries')) {
    check('retention_sweeps.php exists', false);
    exit(1);
}

echo "== Delivery sweep ==\n";
$pdo = db();
$pdo->exec('CREATE TABLE stored_emails (id INTEGER PRIMARY KEY, temp_email_id INTEGER, received_at TEXT, expires_at TEXT)');
$pdo->exec('INSERT INTO pro_webhooks (id, user_id) VALUES (1, 1)');
$pdo->prepare('INSERT INTO stored_emails (temp_email_id, received_at, expires_at) VALUES (7, ?, ?)')->execute([ago(3), ago(-3)]);
$live = json_encode(['temp_email_id' => 7, 'received_at' => ago(3)]);
$gone = json_encode(['temp_email_id' => 8, 'received_at' => ago(3)]);
$add = static function (int $id, string $status, float $created, ?float $updated, array $more = []) use ($pdo): void {
    $row = $more + ['id' => $id, 'webhook_id' => 1, 'user_id' => 1, 'payload' => '{"body":"text"}', 'status' => $status,
        'created_at' => ago($created), 'updated_at' => $updated === null ? null : ago($updated), 'response_body' => 'answer', 'last_error' => 'HTTP 500 answer'];
    $pdo->prepare('INSERT INTO pro_webhook_deliveries (' . implode(',', array_keys($row)) . ') VALUES (' . implode(',', array_fill(0, count($row), '?')) . ')')
        ->execute(array_values($row));
};
$add(1, 'succeeded', 0.5, 0.5);
$add(2, 'succeeded', 2, 2);
$add(3, 'failed', 2, 2, ['response_code' => 500]);
$add(4, 'succeeded', 31, 31);
$add(5, 'failed', 31, 31);
$add(6, 'pending', 0.1, 0.1, ['next_attempt_at' => ago(-0.01)]);
$add(7, 'pending', 8, 8, ['next_attempt_at' => ago(8)]);
$add(8, 'pending', 3, null, ['payload' => $live]);
$add(9, 'pending', 3, null, ['payload' => $gone]);
$add(10, 'pending', 8, 8, ['next_attempt_at' => ago(-0.01)]);
$add(11, 'pending', 1, null, ['webhook_id' => 99]);
$add(12, 'succeeded', 0.1, 0.1, ['webhook_id' => 99]);
$counts = retentionSweepWebhookDeliveries($pdo, $now);
$full = static fn(int $id): bool => row($pdo, $id)['payload'] !== '{}' && row($pdo, $id)['response_body'] === 'answer';
check('finished less than 24 hours ago: untouched', $full(1));
check('finished more than 24 hours ago: content emptied, record kept', row($pdo, 2)['payload'] === '{}' && row($pdo, 2)['response_body'] === null && row($pdo, 2)['updated_at'] === ago(2));
check('the error keeps the status code only', row($pdo, 3)['last_error'] === 'HTTP 500' && row($pdo, 3)['payload'] === '{}');
check('finished records older than 30 days are deleted', row($pdo, 4) === null && row($pdo, 5) === null);
check('a delivery still being retried is untouched', $full(6) && row($pdo, 6)['status'] === 'pending' && $full(10));
check('pending for more than 7 days: finished and emptied', row($pdo, 7)['status'] === 'failed' && row($pdo, 7)['payload'] === '{}' && row($pdo, 7)['response_body'] === null);
check('pending, mail still stored: kept', row($pdo, 8)['status'] === 'pending' && row($pdo, 8)['payload'] === $live);
check('pending, mail no longer stored: finished and emptied', row($pdo, 9)['status'] === 'failed' && row($pdo, 9)['payload'] === '{}');
check('rows of a webhook that no longer exists are deleted', row($pdo, 11) === null && row($pdo, 12) === null);
check('counts are reported', $counts === ['orphaned' => 2, 'expired' => 2, 'deleted' => 2, 'emptied' => 2]);
check('a second run does nothing', array_sum(retentionSweepWebhookDeliveries($pdo, $now)) === 0);
$pdo->exec('DELETE FROM pro_webhook_deliveries');
for ($i = 1; $i <= RETENTION_BATCH * 2 + 3; $i++) {
    $add($i, 'succeeded', 40, 40);
}
check('more rows than one batch are all deleted', retentionSweepWebhookDeliveries($pdo, $now)['deleted'] === RETENTION_BATCH * 2 + 3);

echo "== Sign-in records ==\n";
$pdo = db();
$columns = ['login_attempts' => 'attempt_at', 'magic_link_requests' => 'requested_at', 'registration_requests' => 'requested_at',
    'two_factor_attempts' => 'attempt_at', 'login_tokens' => 'expires_at'];
foreach ($columns as $table => $column) {
    $pdo->exec("CREATE TABLE $table (id INTEGER PRIMARY KEY, $column TEXT)");
    $pdo->prepare("INSERT INTO $table (id, $column) VALUES (1, ?), (2, ?)")->execute([ago(8), ago(6)]);
}
$pdo->exec('CREATE TABLE pending_profile_changes (id INTEGER PRIMARY KEY, action TEXT, data TEXT, used INTEGER, expires_at TEXT)');
$ins = $pdo->prepare('INSERT INTO pending_profile_changes VALUES (?, ?, ?, ?, ?)');
$registration = json_encode(['registration_password_hash' => 'x']);
$ins->execute([1, 'update_email', '{}', 0, ago(8)]);
$ins->execute([2, 'update_email', '{}', 0, ago(6)]);
$ins->execute([3, 'set_password', $registration, 1, ago(2)]);
$ins->execute([4, 'set_password', $registration, 1, ago(0.5)]);
$ins->execute([5, 'set_password', '{"new_hash":"x"}', 1, ago(2)]);
$skipped = [];
$counts = retentionSweepSigninRecords($pdo, $now, static function (string $name) use (&$skipped): void {
    $skipped[] = $name;
});
$ids = static fn(string $table): array => array_map('intval', $pdo->query("SELECT id FROM $table ORDER BY id")->fetchAll(PDO::FETCH_COLUMN));
foreach (array_keys($columns) as $table) {
    check("$table: older than 7 days deleted, newer kept", $ids($table) === [2]);
}
check('pending changes: 7 days after expiry, registration passwords after 24 hours', $ids('pending_profile_changes') === [2, 4, 5]);
check('a missing table skips its own sweep only', $skipped === ['two_factor_enroll_requests'] && ($counts['login_tokens'] ?? 0) === 1);

echo "== Requeue ==\n";
copy($repo . '/cron/_guard.php', $tmp . '/cron/_guard.php');
copy($repo . '/cron/requeue-webhook-delivery.php', $tmp . '/cron/requeue-webhook-delivery.php');
copy($repo . '/retention_sweeps.php', $tmp . '/retention_sweeps.php');
file_put_contents($tmp . '/config.php', "<?php\n\$pdo = new PDO('sqlite:' . __DIR__ . '/db.sqlite');\n\$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);\n\$pdo->sqliteCreateFunction('NOW', static fn() => date('Y-m-d H:i:s'), 0);\n");
$pdo = db('sqlite:' . $tmp . '/db.sqlite');
$pdo->exec("INSERT INTO pro_webhook_deliveries (id, webhook_id, payload, status) VALUES (1, 1, '{}', 'failed'), (2, 1, '{\"a\":1}', 'failed')");
$requeue = static function (int $id) use ($tmp): array {
    $proc = proc_open([PHP_BINARY, $tmp . '/cron/requeue-webhook-delivery.php', (string)$id], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    $out = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
    return [proc_close($proc), $out];
};
[$code, $out] = $requeue(1);
check('an emptied delivery is refused with a message', $code === 4 && strpos($out, 'content has been removed') !== false && row($pdo, 1)['status'] === 'failed');
[$code] = $requeue(2);
check('a delivery that still has its content is requeued', $code === 0 && row($pdo, 2)['status'] === 'pending');

echo "== Wiring ==\n";
check('the cleanup run calls the sweeps', preg_match('/\$results\[\'retention\'\] = cleanupRetention\(\);/', (string)file_get_contents($repo . '/cron/cleanup.php')) === 1);
foreach (['pro_auth.php', 'cron/cleanup.php'] as $file) {
    check("$file: account removal also removes deliveries by user_id", strpos((string)file_get_contents($repo . '/' . $file), 'DELETE FROM pro_webhook_deliveries WHERE user_id = ?') !== false);
}

echo $failed === 0 ? "All checks passed.\n" : "$failed check(s) failed.\n";
exit($failed === 0 ? 0 : 1);
