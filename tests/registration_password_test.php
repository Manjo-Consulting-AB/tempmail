<?php
/**
 * Registration and password activation (ACCOUNT_TIERS.md §4.1): a password
 * works for sign-in only once whoever opened the link sent to the address has
 * typed it again, and an account stays unverified until that link is opened -
 * voucher registrations included. Drives the real pro_auth.php and
 * pro_login.php through tests/lib/auth_probe.php on SQLite.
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

/** A fresh database with a voucher and the trial table as the migration makes it. */
function freshDb(string $root): PDO
{
    global $db;
    [$db] = ms_auth_probe_db($root, static function (PDO $p): void {
        $p->exec("INSERT INTO vouchers (code, duration_days, max_uses) VALUES ('GOODCODE', 30, 1)");
        $p->exec('DROP TABLE pro_trial_claims');
        $p->exec('CREATE TABLE pro_trial_claims (email_hash TEXT NOT NULL PRIMARY KEY, first_seen_at TEXT NOT NULL)');
    });
    @unlink($root . '/mail.log');
    return new PDO('sqlite:' . $db, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
}

function request(string $script, array $req): string
{
    global $root, $db;
    return ms_auth_probe_run($root, $script, $req, $db)['out'];
}

function lastToken(): string
{
    global $root;
    preg_match_all('/token=([a-f0-9]{48})/', (string) @file_get_contents($root . '/mail.log'), $m);
    return $m[1] === [] ? '' : $m[1][count($m[1]) - 1];
}

/** Registers and returns [response body, token mailed by this request]. */
function register(string $email, string $password, array $extra = []): array
{
    $out = request('pro_auth.php', ['method' => 'POST', 'post' => $extra + ['action' => 'register_account', 'plan' => 'regular', 'email' => $email, 'password' => $password, 'password_confirm' => $password]]);
    return [trim($out), lastToken()];
}

function openLink(string $token): string
{
    return request('pro_login.php', ['method' => 'GET', 'uri' => '/pro_login.php', 'get' => ['token' => $token]]);
}

function answer(string $token, array $post, string $origin = 'ok'): string
{
    return request('pro_login.php', ['method' => 'POST', 'uri' => '/pro_login.php', 'get' => ['token' => $token], 'post' => $post, 'origin' => $origin]);
}

function confirmWith(string $token, string $password): string
{
    return answer($token, ['choice' => 'confirm', 'password' => $password]);
}

function signsIn(string $email, string $password): bool
{
    $out = request('pro_auth.php', ['method' => 'POST', 'post' => ['action' => 'password_login', 'email' => $email, 'password' => $password]]);
    return strpos($out, '"success":true') !== false;
}

function row(PDO $pdo, string $email): array
{
    $s = $pdo->prepare('SELECT * FROM pro_users WHERE email = ?');
    $s->execute([$email]);
    return $s->fetch() ?: [];
}

$email = 'new@example.com';

// A. Two registrations for one address; the second one's link is opened.
$pdo = freshDb($root);
[$out1, $t1] = register($email, 'first-password');
[$out2, $t2] = register($email, 'second-password');
check('A1. both registrations get the same answer and their own link', $out1 === $out2 && $t1 !== '' && $t2 !== '' && $t1 !== $t2, "$out1 | $out2");
check('A2. no password is stored on the account yet', row($pdo, $email) !== [] && row($pdo, $email)['password_hash'] === null);
$page = openLink($t2);
check('A3. opening the link asks for the password and changes nothing', strpos($page, 'id="confirmPassword"') !== false && row($pdo, $email)['email_verified_at'] === null);
$page = confirmWith($t2, 'first-password');
check('A4. the other registration\'s password is not accepted on this link', strpos($page, 'id="confirmPassword"') !== false && row($pdo, $email)['email_verified_at'] === null);
answer($t2, ['choice' => 'skip'], 'bad');
check('A5. a cross-origin post changes nothing', row($pdo, $email)['email_verified_at'] === null);
confirmWith($t2, 'second-password');
check('A6. typing this link\'s password verifies the account', row($pdo, $email)['email_verified_at'] !== null);
check('A7. that password signs in, the other does not', signsIn($email, 'second-password') && !signsIn($email, 'first-password'));
check('A8. nothing of the registrations is left behind', (int) $pdo->query("SELECT COUNT(*) FROM pending_profile_changes")->fetchColumn() === 0);
$page = openLink($t1);
check('A9. the other link then asks for nothing', strpos($page, 'id="confirmPassword"') === false);
confirmWith($t1, 'first-password');
check('A10. and cannot change the verified account\'s password', signsIn($email, 'second-password') && !signsIn($email, 'first-password'));

// B. Continuing without a password.
$pdo = freshDb($root);
[, $t] = register($email, 'some-password');
answer($t, ['choice' => 'skip']);
$r = row($pdo, $email);
check('B1. continuing without a password verifies and stores none', $r['email_verified_at'] !== null && $r['password_hash'] === null);
check('B2. the registration password does not sign in', !signsIn($email, 'some-password'));
check('B3. the trial is granted on that verification', $r['account_type'] === 'pro' && $r['pro_expires_at'] !== null);

// C. An unverified row from earlier, with the password on the account.
$pdo = freshDb($root);
$carolToken = trim(ms_auth_probe_run($root, 'mk_token.php', ['method' => 'GET'], $db, true, [], [(string) row($pdo, 'carol@example.com')['id']])['out']);
check('C1. its link asks for the password', strpos(openLink($carolToken), 'id="confirmPassword"') !== false);
answer($carolToken, ['choice' => 'skip']);
check('C2. continuing without it clears the stored password', row($pdo, 'carol@example.com')['password_hash'] === null && !signsIn('carol@example.com', 'correct-horse'));
$pdo = freshDb($root);
$carolToken = trim(ms_auth_probe_run($root, 'mk_token.php', ['method' => 'GET'], $db, true, [], [(string) row($pdo, 'carol@example.com')['id']])['out']);
confirmWith($carolToken, 'correct-horse');
check('C3. typing it keeps it', signsIn('carol@example.com', 'correct-horse'));

// D. Expired link.
$pdo = freshDb($root);
[, $t] = register($email, 'some-password');
$pdo->exec("UPDATE login_tokens SET expires_at = '2000-01-01 00:00:00'");
confirmWith($t, 'some-password');
check('D1. an expired link verifies nothing', row($pdo, $email)['email_verified_at'] === null && row($pdo, $email)['password_hash'] === null);

// E. Voucher registration.
$pdo = freshDb($root);
[, $t] = register($email, 'some-password', ['plan' => 'pro', 'code' => 'GOODCODE']);
$r = row($pdo, $email);
check('E1. the voucher\'s Pro time is granted', ($r['account_type'] ?? '') === 'pro' && strtotime((string) $r['pro_expires_at']) > time() + 29 * 86400);
check('E2. the account is unverified and has no password', $r['email_verified_at'] === null && $r['password_hash'] === null);
check('E3. the password does not sign in before the link', !signsIn($email, 'some-password'));
check('E4. no trial claim is recorded yet', (int) $pdo->query('SELECT COUNT(*) FROM pro_trial_claims')->fetchColumn() === 0);
$expires = $r['pro_expires_at'];
$pdo->exec("UPDATE pro_users SET created_at = '2000-01-01 00:00:00' WHERE email = '{$email}'");
[$out, $t] = register($email, 'later-password', ['plan' => 'pro', 'code' => 'GOODCODE']);
check('E5. registering again a day later with the used-up code sends a new link', strpos($out, '"success":true') !== false, $out);
$pdo->exec("UPDATE pro_users SET created_at = '2000-01-01 00:00:00' WHERE email = '{$email}'");
[, $t] = register($email, 'last-password');
$r = row($pdo, $email);
check('E6. and a free registration keeps the voucher\'s Pro time', $r['account_type'] === 'pro' && $r['pro_expires_at'] === $expires);
confirmWith($t, 'last-password');
$r = row($pdo, $email);
check('E7. the link verifies it and the password signs in', $r['email_verified_at'] !== null && signsIn($email, 'last-password'));
check('E8. the claim is recorded then, and the voucher time is untouched', (int) $pdo->query('SELECT COUNT(*) FROM pro_trial_claims')->fetchColumn() === 1 && $r['pro_expires_at'] === $expires);

// F. The redeem_voucher endpoint creating an account.
$pdo = freshDb($root);
request('pro_auth.php', ['method' => 'POST', 'post' => ['action' => 'redeem_voucher', 'email' => $email, 'code' => 'GOODCODE']]);
$t = lastToken();
check('F1. it creates an unverified account and mails a link', row($pdo, $email)['email_verified_at'] === null && $t !== '');
openLink($t);
check('F2. which verifies on opening, with nothing to type', row($pdo, $email)['email_verified_at'] !== null);

echo $failures === 0 ? "\nAll checks passed.\n" : "\n{$failures} check(s) FAILED.\n";
exit($failures === 0 ? 0 : 1);
