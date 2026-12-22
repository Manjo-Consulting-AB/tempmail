<?php

declare(strict_types=1);

/**
 * Regression coverage for the client agent (client/agent/agent.php, and the
 * same logic in client/agent/bootstrap.php) and the backend that talks to it
 * (client/backend/bootstrap.php).
 *
 * Run with:  php tests/client_agent_test.php
 *
 * Exits 0 when every check passes, 1 otherwise. Needs openssl, pdo_sqlite and a
 * free local port; no MySQL, no IMAP server, no network. The real agent files
 * are copied into a throwaway docroot, given a verification key the way the
 * download does it, and served by PHP's built-in web server; every check runs
 * once with agent.php alone and once with the external bootstrap.php. A mail
 * cycle stops at the missing IMAP config, so "a cycle started" is read from the
 * agent's log.
 */

if (php_sapi_name() !== 'cli') {
    fwrite(STDERR, "This script is intended to be run from the CLI.\n");
    exit(1);
}
if (!extension_loaded('pdo_sqlite') || !extension_loaded('openssl')) {
    fwrite(STDERR, "This suite needs the pdo_sqlite and openssl extensions.\n");
    exit(1);
}

$failures = 0;
function check(string $label, bool $ok, string $detail = ''): void
{
    global $failures;
    echo ($ok ? '  [pass] ' : '  [FAIL] ') . $label . ($ok || $detail === '' ? '' : " -- {$detail}") . "\n";
    if (!$ok) {
        $failures++;
    }
}

function rrmdir(string $dir): void
{
    if (!is_dir($dir)) {
        return;
    }
    foreach (scandir($dir) ?: [] as $entry) {
        if ($entry === '.' || $entry === '..') {
            continue;
        }
        $path = $dir . '/' . $entry;
        is_dir($path) && !is_link($path) ? rrmdir($path) : @unlink($path);
    }
    @rmdir($dir);
}

function makeKeys(): array
{
    $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
    openssl_pkey_export($key, $private);
    return ['private' => $private, 'public' => openssl_pkey_get_details($key)['key']];
}

function makeBody(string $scriptId, array $data = [], string $action = 'update_lists', int $offset = 0): string
{
    return (string) json_encode([
        'api_version' => '1.0',
        'script_id' => $scriptId,
        'timestamp' => gmdate('c', time() + $offset),
        'action' => $action,
        'data' => $data,
    ], JSON_UNESCAPED_SLASHES);
}

function sign(string $body, string $privatePem): string
{
    openssl_sign($body, $signature, $privatePem, OPENSSL_ALGO_SHA256);
    return 'rsa-sha256=' . base64_encode($signature);
}

function http(string $url, ?string $body = null, ?string $signature = null): array
{
    $headers = "Content-Type: application/json\r\n";
    if ($signature !== null) {
        $headers .= "X-Client-Webhook-Signature: {$signature}\r\n";
    }
    $context = stream_context_create(['http' => [
        'method' => $body === null ? 'GET' : 'POST',
        'header' => $headers,
        'content' => $body ?? '',
        'ignore_errors' => true,
        'timeout' => 20,
    ]]);
    $response = @file_get_contents($url, false, $context);
    return ['raw' => (string) $response, 'json' => json_decode((string) $response, true) ?: []];
}

$repo = dirname(__DIR__);
$base = rtrim(sys_get_temp_dir(), '/') . '/ms-client-agent-test-' . bin2hex(random_bytes(4));
mkdir($base, 0700, true);
$servers = [];
register_shutdown_function(static function () use ($base, &$servers): void {
    foreach ($servers as $server) {
        proc_terminate($server);
        proc_close($server);
    }
    rrmdir($base);
});

/** agent.php with the config block an installed, downloaded copy would carry. */
function writeAgent(string $repo, string $dir, string $publicKey, string $scriptId, string $privateRoot): void
{
    $block = "/* CLIENT_AGENT_INSTALL_CONFIG_START */\n\$clientAgentEmbeddedConfig = " . var_export([
        'private_root' => $privateRoot,
        'default_script_id' => $scriptId,
        'signing_public_key' => $publicKey,
    ], true) . ";\n/* CLIENT_AGENT_INSTALL_CONFIG_END */";
    $source = (string) file_get_contents($repo . '/client/agent/agent.php');
    file_put_contents($dir . '/agent.php', preg_replace_callback(
        '/\/\* CLIENT_AGENT_INSTALL_CONFIG_START \*\/.*?\/\* CLIENT_AGENT_INSTALL_CONFIG_END \*\//s',
        static function () use ($block): string {
            return $block;
        },
        $source,
        1
    ));
}

function startServer(string $docroot, array $env): string
{
    global $servers;
    $socket = stream_socket_server('tcp://127.0.0.1:0');
    $address = (string) stream_socket_get_name($socket, false);
    fclose($socket);
    $process = proc_open(
        [PHP_BINARY, '-S', $address, '-t', $docroot],
        [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
        $pipes,
        $docroot,
        $env + getenv()
    );
    $servers[] = $process;
    for ($i = 0; $i < 100; $i++) {
        $probe = @stream_socket_client('tcp://' . $address, $errno, $errstr, 0.2);
        if ($probe) {
            fclose($probe);
            break;
        }
        usleep(50000);
    }
    return 'http://' . $address . '/agent.php';
}

$id = 'abcdef012345';
$keys = makeKeys();
$other = makeKeys();
$next = makeKeys();

foreach (['agent.php alone' => '0', 'with bootstrap.php' => '1'] as $variant => $external) {
    echo "\nAgent, {$variant}\n";
    $dir = $base . '/v' . $external;
    $root = $dir . '/a/b/private';
    mkdir($dir . '/www', 0700, true);
    mkdir($root . '/storage', 0700, true);
    writeAgent($repo, $dir . '/www', $keys['public'], $id, $root);
    copy($repo . '/client/agent/bootstrap.php', $dir . '/www/bootstrap.php');
    $env = ['CLIENT_AGENT_PRIVATE_ROOT' => $root, 'CLIENT_AGENT_USE_EXTERNAL_BOOTSTRAP' => $external];
    $agent = startServer($dir . '/www', $env);
    $url = $agent . '?script_id=' . $id;
    $settingsFile = "{$root}/storage/{$id}.json";
    $logFile = "{$root}/storage/{$id}.log";
    $settings = static function () use ($settingsFile): array {
        clearstatcache();
        return is_file($settingsFile) ? (array) json_decode((string) file_get_contents($settingsFile), true) : [];
    };
    $cycles = static function () use ($logFile): int {
        clearstatcache();
        return is_file($logFile) ? substr_count((string) file_get_contents($logFile), 'Agent cycle started') : 0;
    };
    $send = static function (string $body, array $with, ?string $to = null) use ($url): array {
        return http($to ?? $url, $body, sign($body, $with['private']));
    };
    $status = static function (array $response): string {
        return (string) ($response['json']['status'] ?? '');
    };

    http($url);
    http($url . '&action=run');
    http($url . '&action=update_lists');
    check('GET starts no cycle and writes no settings', $cycles() === 0 && $settings() === []);
    http($url . '&action=update_lists', makeBody($id, ['blacklist' => ['*']]));
    check('an unsigned POST changes nothing', $cycles() === 0 && $settings() === []);

    $response = $send(makeBody($id, ['signing_public_key' => $other['public'], 'blacklist' => ['*'], 'dry_run' => false]), $other);
    check('a key supplied in the request is not trusted by itself', $status($response) === 'error' && $settings() === [], $response['raw']);

    // Command line: the cron path still runs, and defaults delete nothing.
    $process = proc_open([PHP_BINARY, $dir . '/www/agent.php'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $dir, $env + getenv());
    stream_get_contents($pipes[1]);
    stream_get_contents($pipes[2]);
    proc_close($process);
    check('the command line still runs a cycle', $cycles() === 1);
    $defaults = $settings();
    check('without a sync the agent is in dry run with no age limit',
        ($defaults['dry_run'] ?? null) === true && ($defaults['greylist_days'] ?? null) === 0, (string) json_encode($defaults));

    $body = makeBody($id, ['whitelist' => ['a@example.com'], 'blacklist' => ['b@example.com'], 'greylist_days' => 14, 'dry_run' => false, 'signing_public_key' => $keys['public']], 'update_lists', -60);
    $response = $send($body, $keys);
    $s = $settings();
    check('a request signed with the installed key is applied',
        $status($response) === 'ok' && $s['blacklist'] === ['b@example.com'] && $s['greylist_days'] === 14 && $s['dry_run'] === false, $response['raw']);
    check('an accepted sync alone starts no cycle', $cycles() === 1);

    $send(makeBody($id, [], 'update_lists', -50), $keys);
    check('an absent list is left alone', ($settings()['blacklist'] ?? null) === ['b@example.com']);
    $send(makeBody($id, ['whitelist' => [], 'blacklist' => []], 'update_lists', -40), $keys);
    check('an empty list clears the stored one', $settings()['whitelist'] === [] && $settings()['blacklist'] === []);

    $response = $send(makeBody($id, ['blacklist' => ['old@example.com']], 'update_lists', -55), $keys);
    check('a request older than the last accepted one is refused', $status($response) === 'error' && $settings()['blacklist'] === [], $response['raw']);
    $response = $send(makeBody('ffffffffffff', ['blacklist' => ['*']]), $keys);
    check('a body naming another script id is refused', $status($response) === 'error' && $settings()['blacklist'] === [], $response['raw']);

    $run = makeBody($id, [], 'run_cycle', -30);
    $send($run, $keys);
    check('a signed run_cycle runs one cycle', $cycles() === 2);
    $response = $send($run, $keys);
    check('the same request again runs nothing', $cycles() === 2, $response['raw']);

    foreach (['../../escaped', '..%2F..%2Fescaped', 'ffffffffffff', 'ABCDEF012345'] as $bad) {
        $badId = rawurldecode($bad);
        $send(makeBody($badId, ['blacklist' => ['*']]), $keys, $agent . '?script_id=' . rawurlencode($badId));
    }
    $stray = array_merge(glob($dir . '/a/escaped*') ?: [], glob($dir . '/escaped*') ?: [], glob($dir . '/a/b/escaped*') ?: [], glob($root . '/storage/ffff*') ?: [], glob($root . '/storage/ABC*') ?: []);
    check('only the installed script id is used in a path', $stray === [], implode(', ', $stray));

    $response = $send(makeBody($id, ['signing_public_key' => $next['public']], 'update_lists', -20), $keys);
    check('a new key signed by the installed key is accepted', $status($response) === 'ok', $response['raw']);
    $response = $send(makeBody($id, ['blacklist' => ['new@example.com']], 'update_lists', -10), $next);
    check('the new key is then accepted', $status($response) === 'ok' && $settings()['blacklist'] === ['new@example.com'], $response['raw']);
    $response = $send(makeBody($id, ['blacklist' => ['x@example.com']]), $keys);
    check('the replaced key no longer is', $status($response) === 'error', $response['raw']);

    // A new download carries the current key and wins over the stored successor.
    writeAgent($repo, $dir . '/www', $other['public'], $id, $root);
    $response = $send(makeBody($id, ['blacklist' => ['d@example.com']]), $other);
    check('a freshly downloaded agent uses its own embedded key', $status($response) === 'ok', $response['raw']);

    $manual = 'cccccccccccc';
    file_put_contents("{$root}/client-agent-{$manual}.local.php", "<?php return [];");
    $response = $send(makeBody($manual, ['blacklist' => ['m@example.com']]), $other, $agent . '?script_id=' . $manual);
    check('a script configured by hand is served', $status($response) === 'ok', $response['raw']);

    writeAgent($repo, $dir . '/www', '', $id, $root);
    $response = $send(makeBody($id, ['signing_public_key' => $other['public'], 'blacklist' => ['e@example.com']], 'update_lists', 5), $other);
    check('without an embedded key every request is refused', $status($response) === 'error', $response['raw']);
}

// ---------------------------------------------------------------------
// Backend
// ---------------------------------------------------------------------
echo "\nBackend\n";
$probe = $base . '/backend';
mkdir($probe . '/client/backend', 0700, true);
mkdir($probe . '/client/agent', 0700, true);
copy($repo . '/client/backend/bootstrap.php', $probe . '/client/backend/bootstrap.php');
copy($repo . '/ip_utils.php', $probe . '/ip_utils.php');
file_put_contents($probe . '/config.php', <<<'PHP'
<?php
$pdo = new PDO('sqlite::memory:');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
@$pdo->sqliteCreateFunction('NOW', static function () { return gmdate('Y-m-d H:i:s'); }, 0);
if (!function_exists('logMessage')) {
    function logMessage($level, $message, $context = []) {}
}
PHP);
require $probe . '/client/backend/bootstrap.php';

$pdo->exec('CREATE TABLE pro_users (id INTEGER PRIMARY KEY, agent_signing_public_key TEXT, agent_signing_private_key_enc TEXT, agent_signing_key_version INTEGER DEFAULT 1, agent_signing_updated_at TEXT)');
$pdo->exec('CREATE TABLE client_scripts (id INTEGER PRIMARY KEY AUTOINCREMENT, script_id TEXT UNIQUE, owner_pro_user_id INTEGER, label TEXT, target_host TEXT, target_path TEXT, greylist_days INTEGER DEFAULT 30, whitelist_json TEXT, blacklist_json TEXT, spam_filters_json TEXT, pending_sync_at TEXT, last_webhook_sent_at TEXT, sync_status TEXT, sync_message TEXT, last_webhook_result_json TEXT, dry_run INTEGER, created_at TEXT, updated_at TEXT)');
$pdo->exec('INSERT INTO pro_users (id) VALUES (1)');
file_put_contents($probe . '/kek', bin2hex(random_bytes(32)));
putenv('CLIENT_BACKEND_KEK_PATH=' . $probe . '/kek');

$first = clientBackendEnsureUserSigningKeys(1);
$script = clientBackendCreateScript(['owner_pro_user_id' => 1, 'target_host' => '93.184.216.34', 'target_path' => '/agent.php']);
$sid = $script['script_id'];
check('a new script has age-based deletion off', ($script['greylist_days'] ?? null) === 0 && (clientBackendGetScript($sid)['greylist_days'] ?? null) === 0);

$dir = $base . '/rotation';
$root = $dir . '/private';
mkdir($dir . '/www', 0700, true);
mkdir($root . '/storage', 0700, true);
if (function_exists('clientBackendRenderAgentDownload')) {
    $download = clientBackendRenderAgentDownload((string) file_get_contents($repo . '/client/agent/agent.php'), $first['public_pem']);
} else {
    $download = null;
}
check('the download embeds the user\'s public key', is_string($download) && strpos($download, trim($first['public_pem'])) !== false);
writeAgent($repo, $dir . '/www', $first['public_pem'], $sid, $root);
$agentUrl = startServer($dir . '/www', ['CLIENT_AGENT_PRIVATE_ROOT' => $root, 'CLIENT_AGENT_USE_EXTERNAL_BOOTSTRAP' => '0']);

$sentTo = [];
$online = true;
function clientBackendTestTransport(string $url, string $body, string $signature, array $target): array
{
    global $sentTo, $online, $agentUrl;
    $sentTo[] = ['url' => $url, 'body' => $body, 'signature' => $signature];
    $raw = '';
    if ($online) {
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        $raw = http($agentUrl . '?' . http_build_query($query), $body, $signature)['raw'];
    }
    $ok = strpos($raw, '"status":"ok"') !== false;
    return ['success' => $ok, 'http_code' => $ok ? 200 : 0, 'response_body' => $raw, 'error' => $ok ? null : 'unreachable'];
}

$result = clientBackendDispatchWebhookToScript($sid);
check('the backend delivers over https', strpos($sentTo[0]['url'] ?? '', 'https://93.184.216.34/agent.php?') === 0, $sentTo[0]['url'] ?? 'nothing sent');
check('the downloaded key verifies the backend\'s sync', ($result['status'] ?? '') === 'sent', (string) json_encode($result['response_body'] ?? null));

require $repo . '/client/agent/bootstrap.php';
$stored = static function () use ($root, $sid): array {
    return (array) json_decode((string) file_get_contents("{$root}/storage/{$sid}.json"), true);
};
$deletesOld = static function () use ($stored): bool {
    return clientAgentShouldDeleteMessage($stored(), 'someone@example.org', 's', 'b', strtotime('-10 years'));
};

clientBackendAddListItem($sid, 'whitelist', 'a@example.com');
check('a sync after only adding a whitelist entry deletes nothing by age',
    ($stored()['whitelist'] ?? []) === ['a@example.com'] && ($stored()['greylist_days'] ?? null) === 0 && !$deletesOld());
sleep(1);
clientBackendUpdateSettings($sid, ['greylist_days' => '14']);
check('a chosen number of days reaches the agent', ($stored()['greylist_days'] ?? null) === 14 && $deletesOld());
sleep(1);
clientBackendUpdateSettings($sid, ['greylist_days' => '0']);
check('0 survives a save and a sync', (clientBackendGetScript($sid)['greylist_days'] ?? null) === 0
    && ($stored()['greylist_days'] ?? null) === 0 && !$deletesOld());
$manage = (string) file_get_contents($repo . '/client_agent_manage.php');
check('the form shows a saved 0 as 0 and says what the number deletes',
    strpos($manage, 'script.greylist_days ?? 0') !== false && strpos($manage, 'is DELETED from your mailbox') !== false);

$sentTo = [];
sleep(1);
$rotated = clientBackendRotateUserSigningKeys(1);
$announcement = $sentTo[0] ?? ['body' => '', 'signature' => 'rsa-sha256='];
$signatureBytes = (string) base64_decode(substr($announcement['signature'], 11));
check('rotation announces the new key in a request signed with the old one',
    $announcement['body'] !== ''
    && openssl_verify($announcement['body'], $signatureBytes, $first['public_pem'], OPENSSL_ALGO_SHA256) === 1
    && trim((string) (json_decode($announcement['body'], true)['data']['signing_public_key'] ?? '')) === trim((string) ($rotated['public_pem'] ?? '-')));
sleep(1);
$result = clientBackendDispatchWebhookToScript($sid);
check('the agent follows the rotation', ($result['status'] ?? '') === 'sent', (string) json_encode($result['response_body'] ?? null));

$online = false;
$current = clientBackendEnsureUserSigningKeys(1);
$kept = clientBackendRotateUserSigningKeys(1, true);
check('the cron keeps the key when no agent accepts the new one',
    !empty($kept['kept']) && clientBackendEnsureUserSigningKeys(1)['public_pem'] === $current['public_pem']);
clientBackendUpdateScript($sid, ['target_host' => null]);
$kept = clientBackendRotateUserSigningKeys(1, true);
check('the cron keeps the key when no agent is configured', !empty($kept['kept']));
clientBackendUpdateScript($sid, ['target_host' => '93.184.216.34']);
$forced = clientBackendRotateUserSigningKeys(1);
check('a manual rotation reports agents it could not update', ($forced['agents_failed'] ?? 0) === 1);
check('the cron uses the keeping rotation',
    strpos((string) file_get_contents($repo . '/cron/rotate_signing_keys.php'), 'clientBackendRotateUserSigningKeys($userId, true)') !== false);

$online = true;
$sentTo = [];
if (function_exists('clientBackendRunCycle')) {
    clientBackendRunCycle($sid);
}
check('a run request is sent to the agent as a signed run_cycle',
    (json_decode($sentTo[0]['body'] ?? '', true)['action'] ?? '') === 'run_cycle');
$api = (string) file_get_contents($repo . '/client/backend/api.php');
check('this server never runs a mail cycle itself',
    strpos($api, 'clientAgentRunCycle') === false && strpos($api, 'agent/bootstrap.php') === false);
$backend = (string) file_get_contents($repo . '/client/backend/bootstrap.php');
check('TLS verification and address pinning are on',
    strpos($backend, 'CURLOPT_SSL_VERIFYPEER, true') !== false
    && strpos($backend, 'CURLOPT_SSL_VERIFYHOST, 2') !== false
    && strpos($backend, 'CURLOPT_RESOLVE') !== false);

echo "\nReinstall\n";
$dir = $base . '/reinstall';
$root = $dir . '/private';
mkdir($dir . '/www', 0700, true);
mkdir($root . '/storage', 0700, true);
$embedded = makeKeys();
$successor = makeKeys();
$fresh = makeKeys();
file_put_contents("{$root}/storage/{$id}.json", json_encode([
    'script_id' => $id,
    'blacklist' => ['kept@example.com'],
    'signing_public_key' => $successor['public'],
    'signing_key_anchor' => hash('sha256', trim($embedded['public'])),
]));
file_put_contents($dir . '/www/agent.php', clientBackendRenderAgentDownload((string) file_get_contents($repo . '/client/agent/agent.php'), $fresh['public']));
copy($repo . '/client/agent/install.php', $dir . '/www/install.php');
$process = proc_open([PHP_BINARY, $dir . '/www/install.php', '--install'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $dir . '/www');
fwrite($pipes[0], implode("\n", [$id, $root, 'imap.example.com', '993', 'yes', 'INBOX', 'u@example.com', 'secret']) . "\n");
fclose($pipes[0]);
$output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
check('install.php completes on a new download', proc_close($process) === 0, $output);
$url = startServer($dir . '/www', ['CLIENT_AGENT_PRIVATE_ROOT' => $root, 'CLIENT_AGENT_USE_EXTERNAL_BOOTSTRAP' => '0']) . '?script_id=' . $id;
$body = makeBody($id, ['whitelist' => ['x@example.com']]);
$response = http($url, $body, sign($body, $successor['private']));
check('the key stored before the new download is no longer used', ($response['json']['status'] ?? '') === 'error', $response['raw']);
$response = http($url, $body, sign($body, $fresh['private']));
$s = (array) json_decode((string) file_get_contents("{$root}/storage/{$id}.json"), true);
check('the new download\'s embedded key is used, other settings stay',
    ($response['json']['status'] ?? '') === 'ok' && $s['blacklist'] === ['kept@example.com'] && $s['whitelist'] === ['x@example.com'], $response['raw']);

echo "\n" . ($failures === 0 ? 'All checks passed.' : "{$failures} check(s) failed.") . "\n";
exit($failures === 0 ? 0 : 1);
