<?php
/**
 * Form actions of pro_auth.php: request_login_link and register_account take
 * same-origin posts only, and voucher redemption happens through registration
 * (or the signed-in profile), not through an action of its own. Drives the real
 * pro_auth.php through tests/lib/auth_probe.php on SQLite.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require __DIR__ . '/lib/auth_probe.php';

$failures = 0;
function check(string $name, bool $ok, string $detail = ''): void
{
    global $failures;
    echo ($ok ? '[OK]   ' : '[FAIL] ') . $name . ($ok || $detail === '' ? '' : " - {$detail}") . "\n";
    $failures += $ok ? 0 : 1;
}

$root = ms_auth_probe_build(dirname(__DIR__));
register_shutdown_function(static fn() => ms_auth_probe_remove($root));

/** One POST against a fresh database with a voucher: [decoded answer, PDO, mail sent]. */
function post(string $root, array $post, string $origin): array
{
    [$db] = ms_auth_probe_db($root, static function (PDO $p): void {
        $p->exec("INSERT INTO vouchers (code, duration_days, max_uses) VALUES ('GOODCODE', 30, 1)");
    });
    @unlink($root . '/mail.log');
    $out = ms_auth_probe_run($root, 'pro_auth.php', ['method' => 'POST', 'post' => $post, 'origin' => $origin], $db)['out'];
    return [json_decode(trim($out), true), new PDO('sqlite:' . $db), (string) @file_get_contents($root . '/mail.log')];
}

function accounts(PDO $pdo): int
{
    return (int) $pdo->query('SELECT COUNT(*) FROM pro_users')->fetchColumn();
}

[$db] = ms_auth_probe_db($root);
$seeded = accounts(new PDO('sqlite:' . $db));
$refused = static fn($a): bool => ($a['success'] ?? null) === false && ($a['error'] ?? '') !== '';

[$a, $pdo, $mail] = post($root, ['action' => 'redeem_voucher', 'email' => 'fresh@example.com', 'code' => 'GOODCODE'], 'ok');
check('A1. redeem_voucher is not an action', $refused($a) && $a['error'] !== 'Invalid request origin', json_encode($a));
check('A2. it creates no account, sends no mail and leaves the code unused',
    accounts($pdo) === $seeded && $mail === '' && (int) $pdo->query('SELECT current_uses FROM vouchers')->fetchColumn() === 0);

$register = ['action' => 'register_account', 'plan' => 'pro', 'code' => 'GOODCODE', 'email' => 'fresh@example.com', 'password' => 'long-enough-1', 'password_confirm' => 'long-enough-1'];
[$a, $pdo, $mail] = post($root, $register, 'bad');
check('B1. register_account from another origin is refused', $refused($a), json_encode($a));
check('B2. and changes and sends nothing', accounts($pdo) === $seeded && $mail === '');
[$a, $pdo, $mail] = post($root, $register, 'ok');
check('B3. same-origin registration works', ($a['success'] ?? null) === true && accounts($pdo) === $seeded + 1 && $mail !== '', json_encode($a));

$link = ['action' => 'request_login_link', 'email' => 'alice@example.com'];
[$a, $pdo, $mail] = post($root, $link, 'bad');
check('B4. request_login_link from another origin is refused', $refused($a), json_encode($a));
check('B5. and sends nothing', $mail === '' && (int) $pdo->query('SELECT COUNT(*) FROM login_tokens')->fetchColumn() === 0);
[$a, , $mail] = post($root, $link, 'ok');
check('B6. a same-origin request sends the link', ($a['success'] ?? null) === true && $mail !== '', json_encode($a));

echo $failures === 0 ? "\nAll checks passed.\n" : "\n{$failures} check(s) FAILED.\n";
exit($failures === 0 ? 0 : 1);
