<?php

declare(strict_types=1);

/**
 * Outbound requests to user-given hosts: only globally reachable unicast
 * addresses are accepted, by both resolvers, and a response body is read up to
 * OUTBOUND_RESPONSE_MAX_BYTES without that changing the delivery's outcome.
 *
 * Run with:  php tests/outbound_http_test.php
 *
 * SQLite and a local PHP built-in server; no MySQL, no outside network. The
 * resolver functions are read out of config.php, which needs a database.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$repo = dirname(__DIR__);
$passed = 0;
$failed = 0;

function check(string $label, bool $ok, string $detail = ''): void
{
    global $passed, $failed;
    $ok ? $passed++ : $failed++;
    echo ($ok ? '[OK]  ' : '[FAIL] ') . $label . (!$ok && $detail !== '' ? " - {$detail}" : '') . "\n";
}

$probe = sys_get_temp_dir() . '/ms_outbound_' . bin2hex(random_bytes(6));
mkdir($probe . '/client/backend', 0700, true);
$server = null;
register_shutdown_function(static function () use ($probe, &$server): void {
    if (is_resource($server)) {
        proc_terminate($server);
        proc_close($server);
    }
    foreach (['client/backend/bootstrap.php', 'ip_utils.php', 'config.php', 'resolver.php', 'server.php'] as $file) {
        @unlink($probe . '/' . $file);
    }
    @rmdir($probe . '/client/backend');
    @rmdir($probe . '/client');
    @rmdir($probe);
});

// The real isPublicIpAddress() and resolveUrlToPublicTarget(), under other names
// so that a stand-in resolver can point a delivery at the local server.
$config = (string) file_get_contents($repo . '/config.php');
$source = "<?php\n";
foreach (['isPublicIpAddress', 'resolveUrlToPublicTarget'] as $name) {
    preg_match('/^function ' . $name . '\(.*?^}/ms', $config, $m);
    $source .= $m[0] . "\n";
}
file_put_contents($probe . '/resolver.php', str_replace(
    ['isPublicIpAddress', 'resolveUrlToPublicTarget'],
    ['realIsPublicIp', 'realResolveTarget'],
    $source
));
copy($repo . '/client/backend/bootstrap.php', $probe . '/client/backend/bootstrap.php');
copy($repo . '/ip_utils.php', $probe . '/ip_utils.php');
file_put_contents($probe . '/config.php', "<?php\nfunction logMessage(\$level, \$message, \$context = []) {}\n");

require $probe . '/ip_utils.php';
require $probe . '/resolver.php';
require $probe . '/client/backend/bootstrap.php';
define('TEMPMAIL_APP', true);
require $repo . '/php_imap_processor.php';

echo "Addresses\n";
$refused = [
    '0.0.0.0', '10.1.2.3', '100.64.0.1', '100.127.255.254', '127.0.0.1', '169.254.1.1', '172.16.0.1',
    '192.0.0.1', '192.0.2.1', '192.31.196.1', '192.52.193.1', '192.88.99.1', '192.168.1.1', '192.175.48.1',
    '198.18.0.1', '198.19.255.255', '198.51.100.1', '203.0.113.1', '224.0.0.1', '239.255.255.255', '240.0.0.1',
    '255.255.255.255',
    '::', '::1', '::ffff:8.8.8.8', '::ffff:127.0.0.1', '::8.8.8.8', '64:ff9b::808:808', '64:ff9b:1::1', '100::1',
    '2001::1', '2001:2::1', '2001:db8::1', '2002:808:808::1', '2620:4f:8000::1', '3fff::1', '5f00::1',
    'fc00::1', 'fd12::1', 'fe80::1', 'fec0::1', 'ff02::1', 'ff0e::1', 'not-an-ip',
];
$allowed = [
    '1.1.1.1', '8.8.8.8', '93.184.216.34', '100.63.255.255', '100.128.0.1', '192.0.1.1', '198.17.255.255',
    '198.20.0.1', '223.255.255.254', '2001:4860:4860::8888', '2001:200::1', '2606:4700:4700::1111',
    '2a00:1450:4001::200e', '2003::1',
];
foreach (['realIsPublicIp' => 'webhooks', 'clientBackendIsPublicIp' => 'client agent'] as $function => $who) {
    $wrong = array_filter($refused, $function);
    check("{$who}: special-purpose and multicast addresses are refused", !$wrong, implode(', ', $wrong));
    $wrong = array_filter($allowed, static fn(string $ip): bool => !$function($ip));
    check("{$who}: ordinary public addresses are accepted", !$wrong, implode(', ', $wrong));
}

echo "\nURLs\n";
foreach (['realResolveTarget' => 'webhooks', 'clientBackendResolveDispatchTarget' => 'client agent'] as $function => $who) {
    $target = $function('https://[2606:4700:4700::1111]/hook');
    check("{$who}: a public IPv6 literal is accepted", ($target['ip'] ?? '') === '2606:4700:4700::1111');
    check("{$who}: a literal needs no resolve entry", $target !== null && outboundResolveList($target) === []);
    check("{$who}: a refused IPv6 literal stays refused", $function('https://[64:ff9b::7f00:1]/') === null);
    check("{$who}: a host cURL would decode is refused", $function('https://%38.8.8.8/') === null);
    check("{$who}: only the dotted form of a numeric host is accepted",
        !array_filter(['2130706433', '0x8.8.8.8', '8.8.8', '8.8.8.8.'], static fn(string $h): bool => $function("https://{$h}/") !== null));
    check("{$who}: other schemes are refused", $function('ftp://8.8.8.8/') === null);
}
check('a host name is pinned to the checked address',
    outboundResolveList(['host' => 'example.test', 'port' => 443, 'ip' => '8.8.8.8']) === ['example.test:443:8.8.8.8']);

echo "\nResponse size\n";
file_put_contents($probe . '/server.php', <<<'PHP'
<?php
http_response_code((int) ($_GET['code'] ?? 200));
if (isset($_GET['small'])) {
    echo '{"status":"ok"}';
    return;
}
// A two-byte character straddles the limit.
echo '{"status":"ok"}', str_repeat('a', 65534 - 15), str_repeat("\u{e5}", 500000);
PHP);
$socket = stream_socket_server('tcp://127.0.0.1:0');
$port = (int) substr((string) strrchr((string) stream_socket_get_name($socket, false), ':'), 1);
fclose($socket);
$server = proc_open([PHP_BINARY, '-S', "127.0.0.1:{$port}", $probe . '/server.php'], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
for ($i = 0; $i < 100 && !@fsockopen('127.0.0.1', $port); $i++) {
    usleep(50000);
}

// Stands in for the resolver so the delivery reaches the local server.
function resolveUrlToPublicTarget(string $url): ?array
{
    return ['host' => '127.0.0.1', 'port' => (int) parse_url($url, PHP_URL_PORT), 'ip' => '127.0.0.1'];
}

$pdo = new PDO('sqlite::memory:');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
@$pdo->sqliteCreateFunction('NOW', static fn() => date('Y-m-d H:i:s'), 0);
$pdo->exec('CREATE TABLE pro_webhooks (id INTEGER PRIMARY KEY, name TEXT, url TEXT, kind TEXT, config TEXT, secret TEXT)');
$pdo->exec('CREATE TABLE pro_webhook_deliveries (id INTEGER PRIMARY KEY, webhook_id INTEGER, payload TEXT, attempts INTEGER, status TEXT, next_attempt_at TEXT, last_error TEXT, response_code INTEGER, response_body TEXT, updated_at TEXT)');
$processor = new ImapProcessor(['email' => ['domain' => 'example.test']], $pdo);
$deliver = static function (int $id, string $query) use ($pdo, $processor, $port): array {
    $pdo->prepare('INSERT INTO pro_webhooks VALUES (?, ?, ?, ?, NULL, NULL)')
        ->execute([$id, 'probe', "http://127.0.0.1:{$port}/?{$query}", 'generic']);
    $pdo->prepare("INSERT INTO pro_webhook_deliveries (id, webhook_id, payload, attempts, status) VALUES (?, ?, '{}', 0, 'pending')")
        ->execute([$id, $id]);
    $processor->dispatchDelivery($id);
    return $pdo->query("SELECT * FROM pro_webhook_deliveries WHERE id = {$id}")->fetch(PDO::FETCH_ASSOC);
};

$row = $deliver(1, 'code=200');
check('a long answer still counts as delivered', $row['status'] === 'succeeded' && (int) $row['response_code'] === 200, $row['status']);
check('a delivered row keeps no response body', $row['response_body'] === null);
$row = $deliver(2, 'code=500');
check('the stored body stops at the limit', strlen((string) $row['response_body']) <= 65535 && strlen((string) $row['response_body']) >= 65000, (string) strlen((string) $row['response_body']));
check('the stored body is valid UTF-8', preg_match('//u', (string) $row['response_body']) === 1);
check('a long error answer is retried with its own status', $row['status'] === 'pending' && (int) $row['response_code'] === 500);
check('the stored error excerpt is short and valid UTF-8', strlen((string) $row['last_error']) <= 2010 && preg_match('//u', (string) $row['last_error']) === 1);
$row = $deliver(3, 'small=1&code=500');
check('a short answer is stored whole', $row['response_body'] === '{"status":"ok"}');

$key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
openssl_pkey_export($key, $pem);
putenv('CLIENT_BACKEND_ALLOW_PRIVATE_TARGETS=1');
$sent = clientBackendSendJsonRequest("http://127.0.0.1:{$port}/?code=200", ['action' => 'update_lists'], [], $pem);
check('client agent: a long answer is a success without an error', $sent['success'] === true && $sent['error'] === null, (string) $sent['error']);
check('client agent: the body stops at the limit', strlen($sent['response_body']) <= 65535 && strlen($sent['response_body']) >= 65000, (string) strlen($sent['response_body']));

check('the test delivery on the profile page reads the same way',
    strpos((string) file_get_contents($repo . '/pro_profile.php'), '$respBody = outboundCurlExec($ch);') !== false);

echo "\n{$passed} passed, {$failed} failed\n";
exit($failed === 0 ? 0 : 1);
