<?php
/**
 * The counter of flagMaliciousActivity() (config.php): it starts over after a
 * quiet week, escalates as before within it, and leaves permanent rows alone.
 * The function is read out of config.php (which needs a real database to load)
 * and run on SQLite, with NOW() registered as the database's own clock.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$failures = 0;
function check(string $name, bool $ok, string $detail = ''): void
{
    global $failures;
    echo ($ok ? '[OK]   ' : '[FAIL] ') . $name . ($ok || $detail === '' ? '' : " - {$detail}") . "\n";
    $failures += $ok ? 0 : 1;
}

$source = (string) file_get_contents(dirname(__DIR__) . '/config.php');
if (!preg_match('/^function flagMaliciousActivity\(.*?^}\n/ms', $source, $m)) {
    fwrite(STDERR, "flagMaliciousActivity() not found in config.php\n");
    exit(1);
}
function isIpWhitelisted(string $ip): bool { return false; }
eval($m[0]);
ini_set('error_log', '/dev/null');

// The database clock is deliberately far from PHP's.
date_default_timezone_set('UTC');
$dbNow = time() + 11 * 3600;
$at = static fn(int $offset): string => date('Y-m-d H:i:s', $dbNow + $offset);

$pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdo->sqliteCreateFunction('NOW', static fn(): string => $at(0), 0);
$pdo->exec("CREATE TABLE ip_blacklist (id INTEGER PRIMARY KEY, ip_address TEXT UNIQUE, reason TEXT, attempts INTEGER,
    blocked_until TEXT, is_permanent INTEGER DEFAULT 0, last_activity TEXT)");

$seed = static function (string $ip, int $attempts, int $age, ?string $blockedUntil = null, int $permanent = 0, string $reason = 'old') use ($pdo, $at): void {
    $pdo->prepare('INSERT INTO ip_blacklist (ip_address, reason, attempts, blocked_until, is_permanent, last_activity) VALUES (?, ?, ?, ?, ?, ?)')
        ->execute([$ip, $reason, $attempts, $blockedUntil, $permanent, $at(-$age)]);
};
$flag = static function (string $ip, string $reason = 'new') use ($pdo): array {
    flagMaliciousActivity($ip, $reason, $pdo);
    $s = $pdo->prepare('SELECT * FROM ip_blacklist WHERE ip_address = ?');
    $s->execute([$ip]);
    return $s->fetch(PDO::FETCH_ASSOC) ?: [];
};
$day = 86400;

$seed('203.0.113.1', 9, 8 * $day, $at(-7 * $day));
$r = $flag('203.0.113.1');
check('1. a row quiet for over a week starts again at 1', (int) $r['attempts'] === 1 && (int) $r['is_permanent'] === 0, json_encode($r));
check('2. with its elapsed block cleared and only the new reason', $r['blocked_until'] === null && $r['reason'] === 'new' && $r['last_activity'] === $at(0), json_encode($r));

$seed('203.0.113.2', 2, 7 * $day - 3600);
$r = $flag('203.0.113.2');
check('3. within the week the third flag still blocks for 24 hours', (int) $r['attempts'] === 3 && $r['blocked_until'] !== null && (int) $r['is_permanent'] === 0, json_encode($r));

$seed('203.0.113.3', 9, $day);
$r = $flag('203.0.113.3');
check('4. within the week the tenth flag is still permanent', (int) $r['attempts'] === 10 && (int) $r['is_permanent'] === 1, json_encode($r));

$seed('203.0.113.4', 10, 400 * $day, null, 1);
$r = $flag('203.0.113.4');
check('5. a permanent row stays permanent however old', (int) $r['is_permanent'] === 1 && (int) $r['attempts'] === 11, json_encode($r));

$r = $flag('203.0.113.5', str_repeat('å', 400));
check('6. a new row is stored with its time and a bounded reason', (int) $r['attempts'] === 1 && $r['last_activity'] === $at(0) && mb_strlen($r['reason'], 'UTF-8') === 255, json_encode($r));
for ($i = 0; $i < 8; $i++) {
    $r = $flag('203.0.113.5', "flag {$i} " . str_repeat('x', 100));
}
check('7. the reason stays within 255 characters and keeps the newest text', mb_strlen($r['reason'], 'UTF-8') === 255 && str_ends_with($r['reason'], 'flag 7 ' . str_repeat('x', 100)));

echo $failures === 0 ? "\nAll checks passed.\n" : "\n{$failures} check(s) FAILED.\n";
exit($failures === 0 ? 0 : 1);
