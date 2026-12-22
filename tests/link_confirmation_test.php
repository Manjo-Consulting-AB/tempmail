<?php
/**
 * Links in account mail: opening one (GET) only shows a page with a button;
 * the sign-in or account change happens on that page's same-origin POST.
 *
 * Drives the real pro_auth.php, pro_login.php, pricing.php and welcome.php
 * through tests/lib/auth_probe.php on SQLite.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require __DIR__ . '/lib/auth_probe.php';
require dirname(__DIR__) . '/pii_crypto.php';
require dirname(__DIR__) . '/i18n.php';

$failures = 0;
function check(string $name, bool $ok, string $detail = ''): void
{
    global $failures;
    echo ($ok ? '[OK]   ' : '[FAIL] ') . $name . ($ok || $detail === '' ? '' : ' - ' . substr($detail, 0, 600)) . "\n";
    $failures += $ok ? 0 : 1;
}

$repo = dirname(__DIR__);
$root = ms_auth_probe_build($repo);
mkdir($root . '/client/backend', 0700, true);
$extra = ['pricing.php', 'pricing_tiers.php', 'pricing_helpers.php', 'paddle_sync.php', 'client/backend/bootstrap.php'];
foreach ($extra as $file) {
    copy($repo . '/' . $file, $root . '/' . $file);
}
register_shutdown_function(static function () use ($root): void {
    @unlink($root . '/client/backend/bootstrap.php');
    @rmdir($root . '/client/backend');
    @rmdir($root . '/client');
    ms_auth_probe_remove($root);
});
// The real session check from config.php, and Paddle settings for pricing.php.
if (!preg_match('/^function proSessionEndIfSuspended\(.*?^\}/ms', (string) file_get_contents($repo . '/config.php'), $m)) {
    throw new RuntimeException('proSessionEndIfSuspended() not found in config.php');
}
file_put_contents($root . '/config.php', "\n" . $m[0] . "\n" . <<<'PHP'
function paddleClientSettings(array $config): array { return ['environment' => 'sandbox', 'token' => 'test_probe']; }
PHP, FILE_APPEND);

/** A fresh database; returns [PDO, ids] and sets $db. */
function fresh(): array
{
    global $root, $db;
    [$db, $ids] = ms_auth_probe_db($root, static function (PDO $p): void {
        $p->exec('CREATE TABLE temp_emails (id INTEGER PRIMARY KEY AUTOINCREMENT, unique_address TEXT, expires_at TEXT, pro_user_id INTEGER, is_personal INTEGER DEFAULT 0, created_at TEXT)');
        $p->exec('CREATE TABLE stored_emails (id INTEGER PRIMARY KEY, temp_email_id INTEGER)');
        $p->exec('CREATE TABLE email_attachments (email_id INTEGER, filename TEXT, file_path TEXT)');
        $p->exec('CREATE TABLE pro_webhooks (id INTEGER PRIMARY KEY, user_id INTEGER)');
        $p->exec('CREATE TABLE pro_webhook_deliveries (id INTEGER PRIMARY KEY, webhook_id INTEGER, user_id INTEGER)');
        $p->exec('DROP TABLE pro_trial_claims');
        $p->exec('CREATE TABLE pro_trial_claims (email_hash TEXT NOT NULL PRIMARY KEY, first_seen_at TEXT NOT NULL)');
    });
    @unlink($root . '/mail.log');
    foreach (glob($root . '/sessions/*') ?: [] as $f) {
        unlink($f);
    }
    return [new PDO('sqlite:' . $db, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]), $ids];
}

function run(string $script, array $req): string
{
    global $root, $db;
    return ms_auth_probe_run($root, $script, $req + ['method' => 'GET', 'uri' => '/' . $script], $db)['out'];
}
function sid(): string
{
    return 'probe' . bin2hex(random_bytes(8));
}
/** Every session file's contents: a sign-in changes the session id. */
function sessions(): string
{
    global $root;
    return implode("\n", array_map('file_get_contents', glob($root . '/sessions/sess_*') ?: []));
}
function signedIn(): bool
{
    return strpos(sessions(), 'pro_user_id|') !== false;
}
function row(PDO $p, int $id): array
{
    return $p->query("SELECT * FROM pro_users WHERE id = {$id}")->fetch() ?: [];
}
function count_(PDO $p, string $where): int
{
    return (int) $p->query("SELECT COUNT(*) FROM {$where}")->fetchColumn();
}
function change(PDO $p, int $userId, string $action, array $data = [], string $expires = '2099-01-01 00:00:00'): string
{
    $token = bin2hex(random_bytes(24));
    $p->prepare('INSERT INTO pending_profile_changes (user_id, action, data, token, expires_at) VALUES (?, ?, ?, ?, ?)')
        ->execute([$userId, $action, json_encode($data), hash('sha256', $token), $expires]);
    return $token;
}
function loginToken(int $userId): string
{
    global $root, $db;
    return trim(ms_auth_probe_run($root, 'mk_token.php', ['method' => 'GET'], $db, true, [], [(string) $userId])['out']);
}
/** The hidden fields of the page's form, as a browser would post them. */
function formFields(string $page): array
{
    preg_match_all('/<input type="hidden" name="([^"]+)" value="([^"]*)">/', $page, $m, PREG_SET_ORDER);
    $fields = [];
    foreach ($m as $field) {
        $fields[$field[1]] = html_entity_decode($field[2], ENT_QUOTES, 'UTF-8');
    }
    return $fields;
}
/** A page a mailed link may show: a plain form, nothing from another site, no script. */
function plain(string $page): bool
{
    return stripos($page, '<script') === false && preg_match('~(src|<link[^>]*href)="(https?:)?//~i', $page) !== 1
        && strpos($page, 'name="robots" content="noindex, nofollow"') !== false;
}

/**
 * One request over PHP's built-in web server, for the response headers (the CLI
 * has none). The stub config takes the request from PROBE_REQUEST, so each call
 * starts its own server. Returns [status line and headers, body].
 */
function served(string $script, array $req): array
{
    global $root, $db;
    $env = ['PROBE_SQLITE' => $db, 'PROBE_LOG' => $db . '.log', 'PROBE_REQUEST' => json_encode($req + ['method' => 'GET', 'uri' => '/' . $script]),
        'PII_ENCRYPTION_KEY' => MS_AUTH_ENC_KEY, 'PII_INDEX_KEY' => MS_AUTH_IDX_KEY, 'PATH' => (string) getenv('PATH')];
    for ($attempt = 0; $attempt < 5; $attempt++) {
        $port = random_int(20000, 60000);
        $proc = proc_open([PHP_BINARY, '-d', 'session.save_path=' . $root . '/sessions', '-d', 'display_errors=0', '-S', "127.0.0.1:{$port}", '-t', $root],
            [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, $root, $env);
        for ($wait = 0; $wait < 50 && proc_get_status($proc)['running']; $wait++) {
            usleep(100000);
            $body = @file_get_contents("http://127.0.0.1:{$port}/{$script}", false, stream_context_create(['http' => ['follow_location' => 0, 'ignore_errors' => true]]));
            if ($body !== false) {
                $headers = implode("\n", function_exists('http_get_last_response_headers') ? (http_get_last_response_headers() ?? []) : ($http_response_header ?? []));
                proc_terminate($proc);
                proc_close($proc);
                return [$headers, $body];
            }
        }
        proc_terminate($proc);
        proc_close($proc);
    }
    return ['', ''];
}

// --- A. confirm and undo links ----------------------------------------------
$actions = [
    'email' => ['confirm_profile_change', 'update_email', ['new_email' => 'alice.new@example.com'], 'Confirm email change', 'Email change confirmed'],
    'password' => ['confirm_profile_change', 'set_password', ['password_hash' => password_hash('brand-new-horse', PASSWORD_DEFAULT)], 'Change password', 'Password change confirmed'],
    'delete' => ['confirm_profile_change', 'delete_account', [], 'Delete my account', 'account has been deleted'],
    'undo' => ['undo_profile_change', 'undo_update_email', ['old_email_enc' => null], 'Undo email change', 'Email change reverted'],
];
foreach ($actions as $name => [$param, $action, $data, $button, $done]) {
    [$p, $ids] = fresh();
    if ($name === 'undo') {
        $data = ['old_email_enc' => piiEmailEncrypt('alice.old@example.com', MS_AUTH_ENC_KEY)];
    }
    $token = change($p, $ids['alice'], $action, $data);
    $before = row($p, $ids['alice']);
    for ($i = 0; $i < 3; $i++) {
        $page = run('pro_auth.php', ['get' => [$param => $token]]);
    }
    check("A-{$name}1. opening the link three times changes nothing and signs nobody in", row($p, $ids['alice']) === $before && count_($p, 'pending_profile_changes WHERE used = 0') === 1 && !signedIn(), $page);
    check("A-{$name}2. ... and shows a button that posts the token in the body", formFields($page) === [$param => $token] && strpos($page, $button . '</button>') !== false && strpos($page, 'method="post" action="pro_auth.php"') !== false && plain($page), $page);
    check("A-{$name}3. ... without the new or the old address", strpos($page, 'alice.new@') === false && strpos($page, 'alice.old@') === false, $page);
    $out = run('pro_auth.php', ['method' => 'POST', 'post' => formFields($page), 'origin' => 'bad']);
    check("A-{$name}4. a cross-origin post is refused", row($p, $ids['alice']) === $before && count_($p, 'pending_profile_changes WHERE used = 0') === 1 && strpos($out, 'role="alert"') !== false, $out);
    $out = run('pro_auth.php', ['method' => 'POST', 'post' => formFields($page), 'session_id' => sid()]);
    check("A-{$name}5. the button does it", strpos($out, $done) !== false && plain($out), $out);
    $after = row($p, $ids['alice']);
    $expected = ['email' => fn() => $after['email'] === 'alice.new@example.com', 'password' => fn() => password_verify('brand-new-horse', (string) $after['password_hash']),
        'delete' => fn() => $after === [], 'undo' => fn() => $after['email'] === 'alice.old@example.com'];
    check("A-{$name}6. ... on the account", $expected[$name](), json_encode($after));
    $out = run('pro_auth.php', ['method' => 'POST', 'post' => formFields($page)]);
    // Deleting an account removes its pending rows too.
    check("A-{$name}7. a second post does nothing", row($p, $ids['alice']) === $after && strpos($out, $name === 'delete' ? 'Invalid or expired link.' : 'already been used') !== false, $out);
}

[$p, $ids] = fresh();
$out = run('pro_auth.php', ['get' => ['confirm_profile_change' => str_repeat('a', 48)]]);
check('A8. an unknown link says so, with no button', strpos($out, 'Invalid or expired link.') !== false && strpos($out, '<form') === false, $out);
$out = run('pro_auth.php', ['get' => ['confirm_profile_change' => change($p, $ids['alice'], 'delete_account', [], '2000-01-01 00:00:00')]]);
check('A9. ... an expired one too', strpos($out, 'This link has expired.') !== false && strpos($out, '<form') === false, $out);
$token = change($p, $ids['alice'], 'undo_update_email');
$out = run('pro_auth.php', ['method' => 'POST', 'post' => ['confirm_profile_change' => $token]]);
check('A10. the confirm post does not take an undo token', count_($p, 'pending_profile_changes WHERE used = 0') === 2 && strpos($out, 'Invalid or expired link.') !== false, $out);
$p->prepare('UPDATE pro_users SET locale = ? WHERE id = ?')->execute(['sv', $ids['alice']]);
$out = run('pro_auth.php', ['get' => ['confirm_profile_change' => change($p, $ids['alice'], 'delete_account')], 'locales' => 'en,sv']);
check('A11. the page is in the account\'s language', strpos($out, '<html lang="sv">') !== false && strpos($out, 'Radera mitt konto') !== false && strpos($out, 'href="/assets/css/mailshield.css') !== false, $out);

// A confirmed password change cancels the other open requests, not undo links.
[$p, $ids] = fresh();
$email = change($p, $ids['alice'], 'update_email', ['new_email' => 'alice.new@example.com']);
$delete = change($p, $ids['alice'], 'delete_account');
$undo = change($p, $ids['alice'], 'undo_update_email', ['old_email_enc' => piiEmailEncrypt('alice.old@example.com', MS_AUTH_ENC_KEY)]);
$other = change($p, $ids['dave'], 'delete_account');
$pw = change($p, $ids['alice'], 'set_password', ['password_hash' => password_hash('brand-new-horse', PASSWORD_DEFAULT)]);
run('pro_auth.php', ['method' => 'POST', 'post' => ['confirm_profile_change' => $pw]]);
$out = run('pro_auth.php', ['method' => 'POST', 'post' => ['confirm_profile_change' => $email]]);
check('A12. an email change asked for before a password change cannot be confirmed after it', row($p, $ids['alice'])['email'] === 'alice@example.com' && strpos($out, 'already been used') !== false, $out);
$open = $p->query('SELECT token FROM pending_profile_changes WHERE used = 0 ORDER BY id')->fetchAll(PDO::FETCH_COLUMN);
check('A13. ... the undo link and other accounts\' requests stay open', $open === [hash('sha256', $undo), hash('sha256', $other)], json_encode($open));

// --- B. sign-in and verification links --------------------------------------
foreach (['pro_login.php' => ['/pro_login.php', '0'], 'sv' => ['/sv/pro_login.php', '7']] as $case => [$uri, $stay]) {
    [$p, $ids] = fresh();
    $token = loginToken($ids['alice']);
    $get = ['token' => $token] + ($stay !== '0' ? ['stay' => $stay] : []);
    $req = ['uri' => $uri, 'locales' => 'en,sv', 'get' => $get];
    for ($i = 0; $i < 3; $i++) {
        $page = run('pro_login.php', $req + ['session_id' => sid()]);
    }
    check("B-{$case}1. opening the link changes nothing and signs nobody in", !signedIn() && count_($p, 'login_tokens WHERE used = 0') === 1 && row($p, $ids['alice'])['last_login_at'] === null, $page);
    check("B-{$case}2. ... and shows a sign-in button keeping the token and period", formFields($page) === $get && strpos($page, 'method="post" action="pro_login.php"') !== false && plain($page), $page);
    check("B-{$case}3. ... in the URL's language", strpos($page, $case === 'sv' ? '<html lang="sv">' : '<html lang="en">') !== false);
    $post = ['method' => 'POST', 'uri' => $uri, 'locales' => 'en,sv', 'post' => formFields($page)];
    run('pro_login.php', $post + ['origin' => 'bad']);
    check("B-{$case}4. a cross-origin post is refused", !signedIn() && count_($p, 'login_tokens WHERE used = 0') === 1);
    // A browser with no session and no cookie, as when another app opens the mail.
    run('pro_login.php', $post);
    check("B-{$case}5. the button signs in", signedIn() && row($p, $ids['alice'])['last_login_at'] !== null, sessions());
    foreach (glob($root . '/sessions/*') ?: [] as $f) {
        unlink($f);
    }
    $out = run('pro_login.php', $post);
    check("B-{$case}6. a second post signs nobody in", !signedIn() && strpos($out, t('auth.login.error.invalid_link', [], $case === 'sv' ? 'sv' : 'en')) !== false, $out);
}

// An already signed-in browser goes on without using the link up.
[$p, $ids] = fresh();
$token = loginToken($ids['alice']);
$sid = sid();
ms_auth_probe_session($root, $sid, ['pro_user_id' => $ids['dave'], 'pro_user_email' => 'dave@example.com']);
$out = run('pro_login.php', ['get' => ['token' => $token], 'session_id' => $sid]);
check('B7. a signed-in browser opening a link is left as it is', $out === '' && count_($p, 'login_tokens WHERE used = 0') === 1, $out);

// Older links to pro_auth.php are sent on to pro_login.php.
[$headers] = served('pro_auth.php', ['get' => ['token' => $token, 'stay' => '7']]);
check('B8. an old pro_auth.php link redirects to pro_login.php with its period', strpos($headers, ' 302 ') !== false
    && preg_match('/^Location: pro_login\.php\?token=' . $token . '&stay=7$/mi', $headers) === 1, $headers);
check('B9. ... without signing in or using the token up', count_($p, 'login_tokens WHERE used = 0') === 1);

// The headers of the pages a link opens. Not no-referrer: the button's POST
// would then carry "Origin: null".
$pages = [
    'sign-in' => ['pro_login.php', ['get' => ['token' => $token]]],
    'confirm' => ['pro_auth.php', ['get' => ['confirm_profile_change' => change($p, $ids['alice'], 'delete_account')]]],
    'undo' => ['pro_auth.php', ['get' => ['undo_profile_change' => change($p, $ids['alice'], 'undo_update_email')]]],
    'password' => ['pro_login.php', ['get' => ['token' => loginToken($ids['carol'])]]],
];
foreach ($pages as $name => [$script, $req]) {
    [$headers, $body] = served($script, $req);
    check("H. {$name} page: not stored, not framed, referrer kept to this site", preg_match('/^Referrer-Policy: same-origin$/mi', $headers) === 1
        && preg_match('/^Cache-Control: no-store$/mi', $headers) === 1 && preg_match('/^X-Frame-Options: DENY$/mi', $headers) === 1
        && strpos($body, 'method="post"') !== false, $headers);
}
// First verification: trial, language and after_login resume happen on the POST.
[$p, $ids] = fresh();
$p->exec("UPDATE pro_users SET password_hash = NULL WHERE id = {$ids['carol']}");
$token = loginToken($ids['carol']);
$sid = sid();
ms_auth_probe_session($root, $sid, ['after_login' => ['route' => 'oauth_authorize', 'query' => ['client_id' => 'abc'], 'at' => time()]]);
$req = ['uri' => '/sv/pro_login.php', 'locales' => 'en,sv', 'session_id' => $sid];
$page = run('pro_login.php', $req + ['get' => ['token' => $token]]);
check('B10. opening a verification link verifies nothing', row($p, $ids['carol'])['email_verified_at'] === null && count_($p, 'pro_trial_claims') === 0 && strpos(sessions(), 'after_login|') !== false, $page);
run('pro_login.php', $req + ['method' => 'POST', 'post' => formFields($page)]);
$carol = row($p, $ids['carol']);
check('B11. the button verifies, grants the trial and records the language', $carol['email_verified_at'] !== null && $carol['account_type'] === 'pro' && $carol['locale'] === 'sv', json_encode($carol));
check('B12. ... and takes the place to resume', signedIn() && strpos(sessions(), 'after_login|') === false, sessions());

// --- C. pricing.php and welcome.php honour the session check -----------------
foreach (['pricing.php', 'welcome.php'] as $script) {
    [$p, $ids] = fresh();
    $sid = sid();
    ms_auth_probe_session($root, $sid, ['pro_user_id' => $ids['erin'], 'pro_user_email' => 'erin@example.com']);
    $out = run($script, ['session_id' => $sid]);
    check("C. {$script}: a suspended account's session is signed out", $out !== '' && !signedIn(), sessions());
    array_map('unlink', glob($root . '/sessions/*') ?: []);
    $out = run($script, ['session_id' => sid()]);
    check("C. {$script}: a visitor without a session still gets the page", strpos($out, '</html>') !== false && !signedIn(), $out);
}

echo $failures === 0 ? "\nAll checks passed.\n" : "\n{$failures} check(s) failed.\n";
exit($failures === 0 ? 0 : 1);
