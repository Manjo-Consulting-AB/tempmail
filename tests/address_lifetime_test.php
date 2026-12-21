<?php
/**
 * CLI regression suite for the `update_ttl` action of pro_profile.php: the
 * account's lifetime is saved, and only the caller's own Timed address takes
 * the new expiry. The real page runs as a subprocess on SQLite through
 * tests/lib/profile_probe.php; no MySQL, no network.
 *
 *   php tests/address_lifetime_test.php
 */

require_once __DIR__ . '/lib/profile_probe.php';

$failures = 0;
function check(string $label, bool $ok, string $detail = ''): void
{
    global $failures;
    echo ($ok ? 'ok   ' : 'FAIL ') . $label . ($ok || $detail === '' ? '' : ' - ' . $detail) . "\n";
    $failures += $ok ? 0 : 1;
}

$probe = ms_pp_build(dirname(__DIR__));
$root = $probe['root'];
$logFile = $root . '/probe_log.jsonl';

// Probe copy only: MySQL's DATE_ADD and SHOW COLUMNS in SQLite, and the log
// lines written to a file the suite can read.
$config = (string) file_get_contents($root . '/config.php');
$patches = 0;
$config = str_replace(
    "'PROBE_MINUTES_AGO(?)'], \$query)",
    "'PROBE_MINUTES_AGO(?)'], str_replace('DATE_ADD(created_at, INTERVAL ? DAY)', \"datetime(created_at, '+' || ? || ' days')\", \$query))",
    $config,
    $n
);
$patches += $n;
$config = str_replace(
    'return $fetchMode === null ?',
    'if (stripos($query, "SHOW COLUMNS FROM temp_emails") === 0) $query = "UPDATE pro_users SET id = id WHERE id = (SELECT MIN(id) FROM pro_users)"; return $fetchMode === null ?',
    $config,
    $n
);
$patches += $n;
$config = str_replace(
    "\$GLOBALS['ms_test_logs'][] = [",
    "file_put_contents(__DIR__ . '/probe_log.jsonl', json_encode([\$level, \$message, \$context]) . \"\\n\", FILE_APPEND);\n    \$GLOBALS['ms_test_logs'][] = [",
    $config,
    $n
);
$patches += $n;
file_put_contents($root . '/config.php', $config);
check('the probe config took all three patches', $patches === 3, "patched $patches");

const CREATED = '2026-01-01 00:00:00';
const SEEDED = '2036-01-01 00:00:00';
// local part => [owner key, is_personal]
const ROWS = [
    'ttlowntimed' => ['trial', 0],
    'ttlownsticky' => ['trial', 1],
    'ttlothertimed' => ['alice', 0],
    'ttlothersticky' => ['alice', 1],
];

$setup = static function (PDO $pdo, array $ids): void {
    $pdo->exec("DELETE FROM temp_emails WHERE unique_address LIKE 'ttl%'");
    $pdo->exec('UPDATE pro_users SET address_ttl_days = 1');
    $insert = $pdo->prepare('INSERT INTO temp_emails (unique_address, created_at, expires_at, is_personal, pro_user_id) VALUES (?, ?, ?, ?, ?)');
    foreach (ROWS as $local => [$owner, $personal]) {
        $insert->execute([$local, CREATED, SEEDED, $personal, $ids[$owner]]);
    }
};

/** One update_ttl request by the `trial` account, with what it left behind. */
$run = static function (string $local) use ($probe, $setup, $logFile): array {
    @unlink($logFile);
    $res = ms_pp_run($probe, [
        'page' => 'pro_profile.php',
        'method' => 'POST',
        'user' => 'trial',
        'post' => ['action' => 'update_ttl', 'ttl' => '3', 'address' => $local . '@manjo.me'],
    ], $setup);
    $pdo = ms_test_db(ms_test_probe_sqlite($probe['root']));
    $res['expiry'] = $pdo->query("SELECT unique_address, expires_at FROM temp_emails WHERE unique_address LIKE 'ttl%'")->fetchAll(PDO::FETCH_KEY_PAIR);
    $res['ttl'] = (int) $pdo->query('SELECT address_ttl_days FROM pro_users WHERE id = ' . (int) $probe['ids']['trial'])->fetchColumn();
    $res['log'] = (string) @file_get_contents($logFile);
    return $res;
};

$unchanged = array_fill_keys(array_keys(ROWS), SEEDED);
$missing = $run('ttlmissing');

foreach (['ttlowntimed', 'ttlownsticky', 'ttlothertimed', 'ttlothersticky', 'ttlmissing'] as $local) {
    $r = $local === 'ttlmissing' ? $missing : $run($local);
    $expected = $unchanged;
    if ($local === 'ttlowntimed') {
        $expected[$local] = '2026-01-04 00:00:00';
    }
    ksort($expected);
    ksort($r['expiry']);
    check("$local: the account lifetime is saved", $r['ttl'] === 3 && ($r['json']['success'] ?? null) === true, $r['body']);
    check("$local: address expiries are as expected", $r['expiry'] === $expected, json_encode($r['expiry']));
    check("$local: no error is logged", strpos($r['log'], '"ERROR"') === false, $r['log']);
    check("$local: the address log line only follows a real change", (strpos($r['log'], 'Updated address expires_at') !== false) === ($local === 'ttlowntimed'), $r['log']);
    if ($local === 'ttlowntimed') {
        check("$local: the response carries the new expiry", ($r['json']['expires_at'] ?? null) === '2026-01-04 00:00:00', $r['body']);
    } else {
        check("$local: the response is the one for a missing address", $r['body'] === $missing['body'], $r['body'] . ' vs ' . $missing['body']);
    }
}

echo $failures === 0 ? "All checks passed\n" : "$failures check(s) failed\n";
exit($failures === 0 ? 0 : 1);
