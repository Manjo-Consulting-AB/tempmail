<?php
/**
 * config.php with an unreachable database: web requests answer 503 with
 * Retry-After, the parse.php pipe stays silent and exits 75.
 *
 *     php tests/db_outage_test.php
 *
 * Runs a throwaway copy of the app (so no .env file is found) on PHP's
 * built-in web server, against a database port nothing listens on.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit;
}

$failed = 0;
function check(string $label, bool $ok): void
{
    global $failed;
    echo ($ok ? '[ok]   ' : '[FAIL] ') . $label . "\n";
    $failed += $ok ? 0 : 1;
}

$root = dirname(__DIR__);
$tmp = sys_get_temp_dir() . '/db_outage_' . bin2hex(random_bytes(6));
$app = $tmp . '/a/b/app';
mkdir($app . '/debug_logs', 0700, true);
mkdir($app . '/lang', 0700);
foreach (array_merge(glob($root . '/*.php'), glob($root . '/lang/*.php')) as $file) {
    copy($file, $app . substr($file, strlen($root)));
}

register_shutdown_function(static function () use ($tmp): void {
    $items = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($tmp, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($items as $item) {
        $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
    }
    rmdir($tmp);
});

// The whole environment of the subprocesses: nothing is inherited.
function outageEnv(string $appEnv, string $home): array
{
    return [
        'PATH' => (string) getenv('PATH'),
        'HOME' => $home,
        'APP_ENV' => $appEnv,
        'DB_HOST' => '127.0.0.1',
        'DB_PORT' => '1',
        'PADDLE_ENVIRONMENT' => 'production',
        'PADDLE_WEBHOOK_SECRET' => 'x',
    ];
}

// display_errors off: a notice printed before the failure would send the headers.
$php = [PHP_BINARY, '-d', 'variables_order=EGPCS', '-d', 'display_errors=0'];

/** @return array{0:int,1:string,2:string} status, headers, body */
function postToWebhook(array $php, string $app, array $env): array
{
    $probe = stream_socket_server('tcp://127.0.0.1:0');
    $address = stream_socket_get_name($probe, false);
    fclose($probe);

    $log = [1 => ['file', $app . '/debug_logs/server.log', 'a'], 2 => ['file', $app . '/debug_logs/server.log', 'a']];
    $server = proc_open(array_merge($php, ['-S', $address, '-t', $app]), $log, $pipes, $app, $env);
    for ($i = 0; $i < 100 && !($up = @stream_socket_client('tcp://' . $address)); $i++) {
        usleep(50000);
    }
    if (!empty($up)) {
        fclose($up);
    }

    $context = stream_context_create(['http' => [
        'method' => 'POST',
        'header' => 'Content-Type: application/json',
        'content' => '{}',
        'ignore_errors' => true,
        'timeout' => 30,
    ]]);
    $body = (string) @file_get_contents('http://' . $address . '/paddle_webhook.php', false, $context);
    $headers = $http_response_header ?? [];
    proc_terminate($server);
    proc_close($server);

    preg_match('~^HTTP/\S+ (\d{3})~', $headers[0] ?? '', $m);
    return [(int) ($m[1] ?? 0), implode("\n", $headers), $body];
}

foreach (['production', 'development'] as $appEnv) {
    [$status, $headers, $body] = postToWebhook($php, $app, outageEnv($appEnv, $tmp));
    check("$appEnv: web request answers 503 (got $status)", $status === 503);
    check("$appEnv: Retry-After is sent", (bool) preg_match('~^Retry-After: \d+~mi', $headers));
    if ($appEnv === 'production') {
        check('production: body carries no connection details', $body !== '' && !preg_match('~SQLSTATE|127\.0\.0\.1|Host:|User:~', $body));
    }
}

$pipe = proc_open(
    array_merge($php, [$app . '/parse.php', 'abcdef12']),
    [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
    $pipes,
    $app,
    outageEnv('production', $tmp)
);
fwrite($pipes[0], "Subject: x\r\n\r\nx\r\n");
fclose($pipes[0]);
$out = stream_get_contents($pipes[1]);
$err = stream_get_contents($pipes[2]);
$code = proc_close($pipe);
check("pipe intake: exits 75 (got $code)", $code === 75);
check('pipe intake: prints nothing', $out === '' && $err === '');

echo $failed === 0 ? "All checks passed\n" : "$failed check(s) failed\n";
exit($failed === 0 ? 0 : 1);
