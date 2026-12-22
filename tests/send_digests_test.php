<?php
/**
 * CLI regression suite for cron/send-digests.php: the real script as a subprocess on SQLite,
 * with a stub config.php and a sendmail stand-in that refuses one recipient.
 *
 * Usage: php tests/send_digests_test.php
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit;
}
$repo = dirname(__DIR__);
require_once $repo . '/pii_crypto.php';

const SD_ENC = 'send-digests-test-encryption-key-000000000';
const SD_IDX = 'send-digests-test-index-key-0000000000000';

$failed = 0;
function check(string $name, bool $ok, string $detail = ''): void
{
    global $failed;
    echo ($ok ? 'ok   ' : 'FAIL ') . $name . ($ok || $detail === '' ? '' : ' -- ' . $detail) . "\n";
    $failed += $ok ? 0 : 1;
}

// --- probe docroot ---
$root = sys_get_temp_dir() . '/ms_digest_probe_' . bin2hex(random_bytes(6));
mkdir($root);
mkdir($root . '/cron');
foreach (['i18n.php', 'pii_crypto.php', 'cron/send-digests.php'] as $file) {
    copy($repo . '/' . $file, $root . '/' . $file);
}
symlink($repo . '/lang', $root . '/lang');
file_put_contents($root . '/config.php', <<<'PHP'
<?php
date_default_timezone_set('UTC');
require_once __DIR__ . '/i18n.php';
require_once __DIR__ . '/pii_crypto.php';
$config = ['email' => ['domain' => 'manjo.me', 'base_url' => 'https://example.test/'], 'i18n' => ['enabled' => ['en']],
    'cron' => ['smtp_batch_size' => 1000, 'smtp_per_minute' => 1000000]];
$pdo = new PDO('sqlite:' . getenv('PROBE_SQLITE'), null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$pdo->sqliteCreateFunction('NOW', static fn(): string => date('Y-m-d H:i:s'));
function logMessage($level, $message, $context = null) {
    file_put_contents((string) getenv('PROBE_LOG'), json_encode([$level, $message, $context]) . "\n", FILE_APPEND);
}
function tableHasColumn($table, $column) {
    global $pdo;
    $s = $pdo->prepare('SELECT COUNT(*) FROM pragma_table_info(?) WHERE name = ?');
    $s->execute([$table, $column]);
    return (int) $s->fetchColumn() > 0;
}
function updateStat($name, $by = 1) {}
PHP);
// Reads the whole message; a message to refused@ is rejected (mail() returns false).
file_put_contents($root . '/sendmail.sh', "#!/bin/sh\nm=\$(cat)\ncase \"\$m\" in *'To: refused@example.com'*) exit 1;; esac\nprintf '%s\\n<<<END>>>\\n' \"\$m\" >> \"\$PROBE_MAIL\"\n");

$dbPath = $root . '/db.sqlite';
$pdo = new PDO('sqlite:' . $dbPath, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdo->exec("CREATE TABLE pro_users (id INTEGER PRIMARY KEY, email_enc TEXT, account_type TEXT DEFAULT 'pro', pro_expires_at TEXT, address_ttl_days INTEGER DEFAULT 2,
    suspended_at TEXT, locale TEXT, digest_enabled INTEGER DEFAULT 1, digest_frequency_days INTEGER DEFAULT 1, digest_last_sent TEXT, digest_hour INTEGER, digest_tz TEXT)");
$pdo->exec('CREATE TABLE temp_emails (id INTEGER PRIMARY KEY, pro_user_id INTEGER)');
$pdo->exec('CREATE TABLE stored_emails (id INTEGER PRIMARY KEY AUTOINCREMENT, temp_email_id INTEGER, from_address TEXT, subject TEXT, received_at TEXT, digest_included_at TEXT)');
$pdo->exec('CREATE TABLE digest_logs (id INTEGER PRIMARY KEY, pro_user_id INTEGER, scheduled_for TEXT, sent_at TEXT, message_ids TEXT, message_count INTEGER, status TEXT, error_text TEXT)');

// 250 eligible accounts (more than two batches). 1: address cannot be decrypted. 2: mail() fails.
// 3: the database throws while its digest is recorded. 251-253: suspended, Regular, expired.
$addMail = $pdo->prepare("INSERT INTO stored_emails (temp_email_id, from_address, subject, received_at) VALUES (?, 'sender@example.org', ?, '2026-03-10 09:00:00')");
$pdo->beginTransaction();
for ($id = 1; $id <= 253; $id++) {
    $email = $id === 2 ? 'refused@example.com' : "user{$id}@example.com";
    $pdo->prepare('INSERT INTO pro_users (id, email_enc) VALUES (?, ?)')->execute([$id, $id === 1 ? 'v1:damaged' : piiEmailEncrypt($email, SD_ENC)]);
    $pdo->prepare('INSERT INTO temp_emails (id, pro_user_id) VALUES (?, ?)')->execute([$id, $id]);
    $addMail->execute([$id, 'first']);
}
$pdo->exec("UPDATE pro_users SET suspended_at = '2026-01-01 00:00:00' WHERE id = 251");
$pdo->exec("UPDATE pro_users SET account_type = 'regular' WHERE id = 252");
$pdo->exec("UPDATE pro_users SET pro_expires_at = '2020-01-01 00:00:00' WHERE id = 253");
// A fixed offset of minus the current minute puts local time just past a full hour. The first
// 100 accounts have that hour as their send hour, the rest one twelve hours away.
$tz = sprintf('-00:%02d', (int) gmdate('i'));
$hour = (int) (new DateTime('now', new DateTimeZone($tz)))->format('G');
$pdo->prepare('UPDATE pro_users SET digest_tz = ?, digest_hour = CASE WHEN id <= 100 THEN ? ELSE ? END')->execute([$tz, $hour, ($hour + 12) % 24]);
$pdo->exec('CREATE TRIGGER boom BEFORE UPDATE ON stored_emails WHEN OLD.temp_email_id = 3 BEGIN SELECT RAISE(ABORT, \'user3@example.com\'); END');
$pdo->commit();

function run(array $args = []): array
{
    global $root, $dbPath;
    @unlink($root . '/mail.log');
    @unlink($root . '/app.log');
    $env = ['PROBE_SQLITE' => $dbPath, 'PROBE_LOG' => $root . '/app.log', 'PROBE_MAIL' => $root . '/mail.log', 'PATH' => (string) getenv('PATH'), 'TMPDIR' => sys_get_temp_dir(),
        'PII_ENCRYPTION_KEY' => SD_ENC, 'PII_INDEX_KEY' => SD_IDX];
    $proc = proc_open([PHP_BINARY, '-d', 'variables_order=EGPCS', '-d', 'sendmail_path=/bin/sh ' . $root . '/sendmail.sh', $root . '/cron/send-digests.php', ...$args],
        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $root, $env);
    $out = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
    $code = proc_close($proc);
    preg_match_all('/^To: (\S+)/m', (string) @file_get_contents($root . '/mail.log'), $m);
    return ['to' => $m[1], 'out' => $out, 'log' => (string) @file_get_contents($root . '/app.log'), 'code' => $code];
}
$count = static fn(string $sql): int => (int) $pdo->query($sql)->fetchColumn();

$dry = run(['--dry-run']);
check('a dry run sends nothing', $dry['to'] === []);
check('a dry run records nothing', $count('SELECT COUNT(*) FROM stored_emails WHERE digest_included_at IS NOT NULL') === 0
    && $count('SELECT COUNT(*) FROM pro_users WHERE digest_last_sent IS NOT NULL') === 0 && $count('SELECT COUNT(*) FROM digest_logs') === 0);

$first = run();
$got = array_flip($first['to']);
check('every eligible account is considered, past the first batch and whatever its send hour', isset($got['user4@example.com'], $got['user101@example.com'], $got['user250@example.com']) && count($first['to']) === 248, count($first['to']) . ' mails');
check('the run finishes although three accounts fail', $first['code'] === 0 && strpos($first['out'], 'Digest run complete.') !== false, substr($first['out'], -300));
check('suspended, Regular and expired accounts get nothing', !isset($got['user251@example.com']) && !isset($got['user252@example.com']) && !isset($got['user253@example.com']));
check('no address in the output or the log', !preg_match('/(user\d+|refused)@example\.com/', $first['out'] . $first['log']));
check('a failed mail() is not marked as sent', $count('SELECT COUNT(*) FROM pro_users WHERE id IN (1, 2) AND digest_last_sent IS NOT NULL') === 0
    && $count('SELECT COUNT(*) FROM stored_emails WHERE temp_email_id IN (1, 2) AND digest_included_at IS NOT NULL') === 0
    && $count("SELECT COUNT(*) FROM digest_logs WHERE pro_user_id = 2 AND status = 'failed'") === 1);

$addMail->execute([4, 'arrived between runs']);
$again = run();
check('a second run the same day sends nothing twice', array_values(array_diff($again['to'], ['user3@example.com'])) === [], implode(',', array_slice($again['to'], 0, 5)));

// Tomorrow's run starting five minutes earlier than today's send.
$pdo->exec("UPDATE pro_users SET digest_last_sent = '" . date('Y-m-d H:i:s', time() - 86400 + 300) . "' WHERE digest_last_sent IS NOT NULL");
$next = run();
check('mail that arrived between two runs is in the next daily digest', in_array('user4@example.com', $next['to'], true), implode(',', array_slice($next['to'], 0, 5)));

$pdo->exec('UPDATE pro_users SET digest_frequency_days = 3 WHERE id = 5');
$pdo->exec("UPDATE pro_users SET digest_last_sent = '" . date('Y-m-d H:i:s', time() - 2 * 86400) . "' WHERE id IN (5, 6)");
$addMail->execute([5, 'later']);
$addMail->execute([6, 'later']);
$freq = run();
check('the chosen frequency still applies', !in_array('user5@example.com', $freq['to'], true) && in_array('user6@example.com', $freq['to'], true));

$addMail->execute([7, 'limit']);
$addMail->execute([8, 'limit']);
$pdo->exec('UPDATE pro_users SET digest_last_sent = NULL WHERE id IN (7, 8)');
$limited = run(['--limit=7']);
check('--limit caps the accounts considered', in_array('user7@example.com', $limited['to'], true) && !in_array('user8@example.com', $limited['to'], true));

// One run at a time.
$addMail->execute([9, 'lock']);
$pdo->exec('UPDATE pro_users SET digest_last_sent = NULL WHERE id = 9');
$lockFile = sys_get_temp_dir() . '/tempmail_digests_' . md5(realpath($root . '/cron')) . '.lock';
$held = fopen($lockFile, 'c');
flock($held, LOCK_EX);
$blocked = run(['--limit=9']);
check('a run while another holds the lock sends nothing', $blocked['to'] === [] && $blocked['code'] === 0 && strpos($blocked['out'], 'already running') !== false, $blocked['out']);
flock($held, LOCK_UN);
fclose($held);
$free = run(['--limit=9']);
check('... and the next run sends', in_array('user9@example.com', $free['to'], true), $free['out']);
unlink($lockFile);

$pdo = null;
unlink($root . '/lang');
array_map('unlink', array_merge(glob($root . '/cron/*'), array_filter(glob($root . '/*'), 'is_file')));
rmdir($root . '/cron');
rmdir($root);

echo $failed === 0 ? "All checks passed.\n" : "{$failed} check(s) failed.\n";
exit($failed === 0 ? 0 : 1);
