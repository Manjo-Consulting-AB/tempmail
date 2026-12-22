<?php
/**
 * Account changes and the sessions around them:
 *  A. an email change asks for the current password, within a per-account limit;
 *  B. a signed-in session is tied to the password and address it was opened
 *     with: every sign-in path gives one that lasts, a change ends the others;
 *  C. a confirmed email change mails an undo link to the old address.
 *
 * Drives the real pro_auth.php, pro_login.php, pro.php, pro_profile.php and
 * config.php's proSessionEndIfSuspended() through tests/lib/auth_probe.php on
 * SQLite.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require __DIR__ . '/lib/auth_probe.php';
require dirname(__DIR__) . '/pii_crypto.php';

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
$extra = ['pro_profile.php', 'client/backend/bootstrap.php', 'php_imap_processor.php', 'ip_utils.php', 'webhook_secret.php', 'paddle_sync.php', 'reserved_local_parts.php', 'address_cooldown.php', 'retention_hold.php', 'feed_token.php', 'mailbox_service.php', 'oauth_server.php'];
foreach ($extra as $file) {
    copy($repo . '/' . $file, $root . '/' . $file);
}
register_shutdown_function(static function () use ($root): void {
    @unlink($root . '/client/backend/bootstrap.php');
    @rmdir($root . '/client/backend');
    @rmdir($root . '/client');
    ms_auth_probe_remove($root);
});

// The real session check (and the address sanitiser) from config.php, on top of the stub.
$functions = '';
foreach (['proSessionEndIfSuspended', 'sanitizeEmail', 'sanitizeString'] as $name) {
    if (!preg_match('/^function ' . $name . '\(.*?^\}/ms', (string) file_get_contents($repo . '/config.php'), $m)) {
        throw new RuntimeException("{$name}() not found in config.php");
    }
    $functions .= "\n" . $m[0] . "\n";
}
$stub = str_replace(
    '$query = str_replace([',
    "if (!empty(\$GLOBALS['probeRequest']['break_session_lookup']) && preg_match('/^SELECT \\\\* FROM pro_users WHERE id/', \$query)) { throw new PDOException('probe: database error'); }\n        \$query = str_replace([",
    (string) file_get_contents($root . '/config.php')
);
// pro_profile.php asks MySQL's SHOW COLUMNS and reads rowCount(); SQLite has no such statement.
$stub = str_replace(
    'public function exec(string $statement)',
    "public function query(string \$query, ?int \$fetchMode = null, mixed ...\$args): PDOStatement|false\n    {\n        if (str_starts_with(\$query, 'SHOW COLUMNS FROM pro_users')) { \$query = 'UPDATE pro_users SET id = id WHERE id = (SELECT MIN(id) FROM pro_users)'; }\n        return \$fetchMode === null ? parent::query(\$query) : parent::query(\$query, \$fetchMode, ...\$args);\n    }\n    public function exec(string \$statement)",
    $stub
);
file_put_contents($root . '/config.php', $stub . $functions);
// Helpers the test runs inside the probe docroot.
file_put_contents($root . '/mk_2fa.php', <<<'PHP'
<?php
require __DIR__ . '/config.php';
require __DIR__ . '/TwoFactorAuth.php';
if ($argv[1] === 'device') {
    echo TwoFactorAuth::createTrustedDevice((int) $argv[2], 'probe')['cookie_value'];
} else {
    $secret = TwoFactorAuth::generateSecret();
    $pdo->prepare("INSERT INTO pro_user_totp (user_id, secret_enc, status) VALUES (?, ?, 'active')")->execute([(int) $argv[2], TwoFactorAuth::encryptSecret($secret)]);
    echo $secret;
}
PHP);

function totpCode(string $base32): string
{
    $bits = '';
    foreach (str_split(rtrim($base32, '=')) as $c) {
        $bits .= str_pad(decbin(strpos('ABCDEFGHIJKLMNOPQRSTUVWXYZ234567', $c)), 5, '0', STR_PAD_LEFT);
    }
    $key = '';
    foreach (str_split($bits, 8) as $byte) {
        if (strlen($byte) === 8) {
            $key .= chr(bindec($byte));
        }
    }
    $h = hash_hmac('sha1', pack('J', intdiv(time(), 30)), $key, true);
    $o = ord($h[19]) & 0x0f;
    return str_pad((string) ((unpack('N', substr($h, $o, 4))[1] & 0x7fffffff) % 1000000), 6, '0', STR_PAD_LEFT);
}

/** A fresh database; returns [PDO, ids] and sets $db. */
function fresh(): array
{
    global $root, $db;
    [$db, $ids] = ms_auth_probe_db($root, static function (PDO $p): void {
        $p->exec('CREATE TABLE temp_emails (id INTEGER PRIMARY KEY AUTOINCREMENT, unique_address TEXT, expires_at TEXT, pro_user_id INTEGER, is_personal INTEGER DEFAULT 0, created_at TEXT)');
        $p->exec('ALTER TABLE pending_profile_changes ADD COLUMN created_at TEXT');
        $p->exec('CREATE TABLE pro_remember_tokens (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER NOT NULL, selector TEXT NOT NULL, validator_hash TEXT NOT NULL, prev_validator_hash TEXT NULL, rotated_at TEXT NULL, days INTEGER NOT NULL, label TEXT NOT NULL DEFAULT \'\', created_at TEXT NOT NULL, last_used_at TEXT NOT NULL, expires_at TEXT NOT NULL)');
        $p->exec('CREATE TABLE address_quarantines (local_part TEXT PRIMARY KEY)');
        $p->exec('CREATE TABLE abuse_events (subject TEXT)');
        $p->exec('CREATE TABLE abuse_counters (scope TEXT NOT NULL, subject TEXT NOT NULL, window_start TEXT NOT NULL, hits INTEGER NOT NULL DEFAULT 0, bytes INTEGER NOT NULL DEFAULT 0, strikes INTEGER NOT NULL DEFAULT 0, PRIMARY KEY (scope, subject, window_start))');
    });
    @unlink($root . '/mail.log');
    foreach (glob($root . '/sessions/*') ?: [] as $f) {
        unlink($f);
    }
    return [new PDO('sqlite:' . $db, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]), $ids];
}

function run(string $script, array $req, array $args = []): string
{
    global $root, $db;
    $r = ms_auth_probe_run($root, $script, $req + ['method' => 'GET', 'uri' => '/' . $script, 'is_pro' => true], $db, true, [], $args);
    return $r['out'];
}
function post(string $script, string $sid, array $post, array $more = []): array
{
    return json_decode(run($script, $more + ['method' => 'POST', 'post' => $post, 'session_id' => $sid]), true) ?: [];
}
function session(string $sid): string
{
    global $root;
    return (string) @file_get_contents($root . '/sessions/sess_' . $sid);
}
/** Loads a session page and says whether the browser is still signed in. */
function alive(string $sid, array $more = []): bool
{
    run('pro.php', $more + ['session_id' => $sid]);
    return strpos(session($sid), 'pro_user_id|') !== false;
}
function mails(): string
{
    global $root;
    return (string) @file_get_contents($root . '/mail.log');
}
function linkToken(string $param): string
{
    preg_match_all('/' . $param . '=([a-f0-9]+)/', mails(), $m);
    return $m[1] ? end($m[1]) : '';
}
function sid(): string
{
    return 'probe' . bin2hex(random_bytes(8));
}
/** Runs a sign-in request; returns the id of the session it signed in (sign-in changes the id). */
function signingIn(callable $request, ?string $sid = null): string
{
    global $root;
    $before = glob($root . '/sessions/sess_*') ?: [];
    $sid = $sid ?? sid();
    $request($sid);
    foreach (glob($root . '/sessions/sess_*') ?: [] as $file) {
        if (!in_array($file, $before, true) && strpos((string) file_get_contents($file), 'pro_user_id|') !== false) {
            return substr(basename($file), 5);
        }
    }
    return $sid;
}
function signIn(string $email = 'alice@example.com', string $password = 'correct-horse'): string
{
    return signingIn(static fn(string $sid) => post('pro_auth.php', $sid, ['action' => 'password_login', 'email' => $email, 'password' => $password]));
}
function count_(PDO $p, string $where): int
{
    return (int) $p->query("SELECT COUNT(*) FROM {$where}")->fetchColumn();
}
function emailOf(PDO $p, int $id): string
{
    return (string) $p->query("SELECT email FROM pro_users WHERE id = {$id}")->fetchColumn();
}
function changeEmail(string $sid, string $to, ?string $password = 'correct-horse'): array
{
    return post('pro_profile.php', $sid, ['action' => 'update_email', 'email' => $to] + ($password === null ? [] : ['current_password' => $password]));
}
function confirm(string $token, string $sid): string
{
    return run('pro_auth.php', ['method' => 'POST', 'post' => ['confirm_profile_change' => $token], 'session_id' => $sid]);
}
function undo(string $token): string
{
    return run('pro_auth.php', ['method' => 'POST', 'post' => ['undo_profile_change' => $token], 'session_id' => sid()]);
}

// --- A. current password -----------------------------------------------------
[$p, $ids] = fresh();
$browser = signIn();
$r = changeEmail($browser, 'new@example.com', null);
check('A1. an email change without the current password is refused', ($r['success'] ?? null) === false, json_encode($r));
$r = changeEmail($browser, 'new@example.com', 'wrong-horse');
check('A2. ... and with a wrong one', ($r['success'] ?? null) === false, json_encode($r));
check('A3. ... leaving no pending change and sending no mail', count_($p, 'pending_profile_changes') === 0 && mails() === '');
$r = changeEmail($browser, 'new@example.com');
check('A4. with the right one the confirmation is mailed to the new address', ($r['success'] ?? null) === true && strpos(mails(), 'new@example.com') !== false, json_encode($r));

[$p, $ids] = fresh();
$sid = sid();
ms_auth_probe_session($root, $sid, ['pro_user_id' => $ids['dave'], 'pro_user_email' => 'dave@example.com']);
$r = changeEmail($sid, 'new@example.com', 'anything');
check('A5. an account without a password is told to set one first', ($r['success'] ?? null) === false && stripos((string) ($r['error'] ?? ''), 'set a password') !== false && count_($p, 'pending_profile_changes') === 0, json_encode($r));

[$p, $ids] = fresh();
$browser = signIn();
for ($i = 0; $i < 5; $i++) {
    changeEmail($browser, 'new@example.com', 'wrong-horse');
}
$r = changeEmail($browser, 'new@example.com');
check('A6. five attempts in an hour, then the account is limited', ($r['rate_limited'] ?? null) === true && count_($p, 'pending_profile_changes') === 0, json_encode($r));

[$p, $ids] = fresh();
$browser = signIn();
changeEmail($browser, 'new@example.com');
$pid = (int) $p->query('SELECT id FROM pending_profile_changes')->fetchColumn();
for ($i = 0; $i < 5; $i++) {
    $last = post('pro_profile.php', $browser, ['action' => 'resend_pending_change', 'id' => $pid]);
}
$r = post('pro_profile.php', $browser, ['action' => 'resend_pending_change', 'id' => $pid]);
check('A7. resending is limited to five an hour', ($last['success'] ?? null) === true && ($r['rate_limited'] ?? null) === true, json_encode($r));

// --- B. every sign-in path gives a session that lasts ------------------------
function lasts(string $name, string $sid): void
{
    check($name, alive($sid) && alive($sid) && strpos(session($sid), 'pro_session_fp|') !== false, session($sid));
}
[$p, $ids] = fresh();
$sid = sid();
ms_auth_probe_session($root, $sid, ['pro_user_id' => $ids['alice'], 'pro_user_email' => 'alice@example.com']);
check('B1. a session from before the fingerprint takes it and is not ended', alive($sid) && strpos(session($sid), 'pro_session_fp|') !== false);
$ok = true;
for ($i = 0; $i < 4; $i++) {
    $ok = $ok && alive($sid);
}
check('B2. ... and survives further requests', $ok);
lasts('B3. password sign-in', signIn());
$token = trim(run('mk_token.php', [], [(string) $ids['alice']]));
lasts('B4. magic link (pro_login.php)', signingIn(static fn($s) => run('pro_login.php', ['method' => 'POST', 'post' => ['token' => $token], 'session_id' => $s])));
$token = trim(run('mk_token.php', [], [(string) $ids['alice']]));
lasts('B5. magic link with a stay period', signingIn(static fn($s) => run('pro_login.php', ['method' => 'POST', 'post' => ['token' => $token, 'stay' => '7'], 'session_id' => $s])));
$token = trim(run('mk_token.php', [], [(string) $ids['carol']]));
$p->prepare('INSERT INTO pending_profile_changes (user_id, action, data, token, expires_at, used) VALUES (?, \'set_password\', ?, ?, \'2099-01-01 00:00:00\', 1)')
    ->execute([$ids['carol'], json_encode(['registration_password_hash' => password_hash('chosen-horse', PASSWORD_DEFAULT)]), hash('sha256', $token)]);
$sid = signingIn(static fn($s) => run('pro_login.php', ['method' => 'POST', 'get' => ['token' => $token], 'post' => ['password' => 'chosen-horse'], 'session_id' => $s]));
check('B6a. the password typed at verification is stored', password_verify('chosen-horse', (string) $p->query("SELECT password_hash FROM pro_users WHERE id = {$ids['carol']}")->fetchColumn()));
lasts('B6. password typed at verification', $sid);
$secret = trim(run('mk_2fa.php', [], ['secret', (string) $ids['alice']]));
$half = sid();
post('pro_auth.php', $half, ['action' => 'password_login', 'email' => 'alice@example.com', 'password' => 'correct-horse']);
lasts('B7. password + 2FA', signingIn(static fn($s) => post('pro_auth.php', $s, ['action' => 'verify_2fa', 'code' => totpCode($secret)]), $half));
$device = trim(run('mk_2fa.php', [], ['device', (string) $ids['alice']]));
lasts('B8. password + trusted device', signingIn(static fn($s) => post('pro_auth.php', $s, ['action' => 'password_login', 'email' => 'alice@example.com', 'password' => 'correct-horse'], ['cookie' => ['tm_td' => $device]])));
$selector = str_repeat('a', 32);
$validator = str_repeat('b', 64);
$p->prepare('INSERT INTO pro_remember_tokens (user_id, selector, validator_hash, days, created_at, last_used_at, expires_at) VALUES (?, ?, ?, 7, ?, ?, ?)')
    ->execute([$ids['alice'], $selector, hash('sha256', $validator), date('Y-m-d H:i:s'), date('Y-m-d H:i:s'), '2099-01-01 00:00:00']);
$sid = signingIn(static fn($s) => alive($s, ['cookie' => ['ms_stay' => "{$selector}.{$validator}"]]));
lasts('B9. stay-signed-in restore', $sid);

// --- C. a change ends the other sessions, undo reverts it --------------------
[$p, $ids] = fresh();
$mine = signIn();
$other = signIn();
alive($other);
changeEmail($mine, 'new@example.com');
$token = linkToken('confirm_profile_change');
@unlink($root . '/mail.log');
$p->prepare('INSERT INTO pro_trusted_devices (user_id) VALUES (?)')->execute([$ids['alice']]);
$out = confirm($token, $mine);
check('C1. the change is confirmed', emailOf($p, $ids['alice']) === 'new@example.com', $out);
check('C2. the browser that confirmed it stays signed in, with the new address', alive($mine) && strpos(session($mine), 'new@example.com') !== false, session($mine));
check('C3. ... a database error keeps a session', alive($other, ['break_session_lookup' => true]));
check('C4. ... another session ends on its next request', !alive($other));
check('C5. trusted 2FA devices are forgotten', count_($p, 'pro_trusted_devices') === 0);
$undo = linkToken('undo_profile_change');
check('C6. the old address gets an undo link', $undo !== '' && strpos(mails(), 'alice@example.com') !== false, mails());
$row = $p->query("SELECT * FROM pending_profile_changes WHERE action = 'undo_update_email'")->fetch() ?: [];
check('C7. stored hashed and without a plaintext address, valid seven days', $row && $row['token'] === hash('sha256', $undo)
    && strpos((string) $row['data'], 'example.com') === false && abs(strtotime($row['expires_at']) - time() - 7 * 86400) < 120, json_encode($row));
$undoId = (int) ($row['id'] ?? 0);
$r = post('pro_profile.php', $mine, ['action' => 'resend_pending_change', 'id' => $undoId]);
$c = post('pro_profile.php', $mine, ['action' => 'cancel_pending_change', 'id' => $undoId]);
check('C8. it can neither be resent nor cancelled', ($r['success'] ?? null) === false && ($c['success'] ?? null) === false
    && count_($p, "pending_profile_changes WHERE action = 'undo_update_email' AND used = 0 AND token = '" . hash('sha256', $undo) . "'") === 1);
$page = run('pro.php', ['session_id' => $mine]);
check('C9. and is not listed as a pending change', strpos($page, 'undo_update_email') === false && strpos($page, 'data-id="' . $undoId . '"') === false);
$out = confirm($undo, sid());
check('C10. the confirm endpoint does not take it, nor use it up', count_($p, "pending_profile_changes WHERE id = {$undoId} AND used = 0") === 1, $out);

// A second change, then the first undo link: it cancels what came later.
changeEmail($mine, 'third@example.com');
confirm(linkToken('confirm_profile_change'), $mine);
$undoSecond = linkToken('undo_profile_change');
changeEmail($mine, 'fourth@example.com');
$p->prepare("INSERT INTO login_tokens (user_id, token, expires_at) VALUES (?, 'x', '2099-01-01 00:00:00')")->execute([$ids['alice']]);
$out = undo($undo);
check('C11. the undo link restores the address', emailOf($p, $ids['alice']) === 'alice@example.com', $out);
check('C12. ... ends the session', !alive($mine));
check('C13. ... cancels open changes, later undo links and unused sign-in links', count_($p, 'pending_profile_changes WHERE used = 0') === 0 && count_($p, 'login_tokens WHERE used = 0') === 0);
$out = undo($undoSecond);
check('C14. ... so a later link does nothing', emailOf($p, $ids['alice']) === 'alice@example.com', $out);

[$p, $ids] = fresh();
$mine = signIn();
$early = signIn();
alive($early);
changeEmail($mine, 'new@example.com');
confirm(linkToken('confirm_profile_change'), $mine);
undo(linkToken('undo_profile_change'));
check('C15. a session from before a change stays ended after the undo', !alive($early));

[$p, $ids] = fresh();
$mine = signIn();
changeEmail($mine, 'new@example.com');
confirm(linkToken('confirm_profile_change'), $mine);
$p->prepare('UPDATE pro_users SET email = ?, email_hash = ? WHERE id = ?')->execute(['alice@example.com', piiEmailHash('alice@example.com', MS_AUTH_IDX_KEY), $ids['dave']]);
$out = undo(linkToken('undo_profile_change'));
check('C16. no undo onto an address another account has taken', emailOf($p, $ids['alice']) === 'new@example.com' && strpos($out, 'already taken') !== false, $out);

[$p, $ids] = fresh();
$mine = signIn();
$other = signIn();
alive($other);
post('pro_profile.php', $mine, ['action' => 'set_password', 'password' => 'brand-new-horse', 'confirm' => 'brand-new-horse']);
$p->sqliteCreateFunction('NOW', static fn(): string => date('Y-m-d H:i:s'));
$token = bin2hex(random_bytes(24));
$p->prepare("INSERT INTO pending_profile_changes (user_id, action, data, token, expires_at) VALUES (?, 'set_password', ?, ?, '2099-01-01 00:00:00')")
    ->execute([$ids['alice'], json_encode(['password_hash' => password_hash('brand-new-horse', PASSWORD_DEFAULT)]), hash('sha256', $token)]);
$out = confirm($token, $mine);
check('C17. after a password change the confirming browser stays signed in', alive($mine), $out);
check('C18. ... and the other session ends', !alive($other));

echo $failures === 0 ? "\nAll checks passed.\n" : "\n{$failures} check(s) failed.\n";
exit($failures === 0 ? 0 : 1);
