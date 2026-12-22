<?php
/**
 * Cron script to send digest emails to pro users.
 * Usage: php send-digests.php [--dry-run] [--limit=N]
 */
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../pii_crypto.php';

define('TEMPMAIL_APP', true);

// Allow authorized HTTP triggers using CRON_HTTP_SECRET (header X-Cron-Secret or ?key=)
$cronHttpSecret = $_ENV['CRON_HTTP_SECRET'] ?? ($config['cron']['http_secret'] ?? null);

// Simple CLI args parser
$dryRun = false;
$limit = 0;
foreach ($argv as $arg) {
    if ($arg === '--dry-run') $dryRun = true;
    if (strpos($arg, '--limit=') === 0) $limit = (int)substr($arg, 8);
}

// Only run from CLI unless authorized via HTTP secret or from localhost
if (php_sapi_name() !== 'cli') {
    $remote = $_SERVER['REMOTE_ADDR'] ?? null;
    if ($remote === '127.0.0.1') {
        // allow localhost
    } else {
        $provided = $_SERVER['HTTP_X_CRON_SECRET'] ?? ($_GET['key'] ?? null);
        if (empty($cronHttpSecret) || empty($provided) || !function_exists('hash_equals') || !hash_equals((string)$cronHttpSecret, (string)$provided)) {
            http_response_code(403);
            die('Access denied - only CLI, localhost or authorized HTTP clients allowed');
        }
        // authorized via secret key
    }
}

// One run at a time: two would both pick up the accounts that are due. The lock
// is released explicitly, because a mailer process may have inherited the file.
if (!$dryRun) {
    $lock = @fopen(sys_get_temp_dir() . '/tempmail_digests_' . md5(__DIR__) . '.lock', 'c');
    if ($lock === false) {
        logMessage('WARNING', 'Digest run without a lock: the lock file could not be opened');
    } elseif (!flock($lock, LOCK_EX | LOCK_NB)) {
        echo "already running\n";
        exit(0);
    } else {
        register_shutdown_function(static function () use ($lock): void {
            flock($lock, LOCK_UN);
        });
    }
}

// logMessage('DEBUG', 'Starting digest run', ['dry_run' => $dryRun, 'limit' => $limit]);
echo "Starting digest run (dry_run=" . ($dryRun ? '1' : '0') . ", limit={$limit})\n";

// Users are read in batches of this size, keyset paged by id, until none are left.
// --limit=N caps how many users one run considers.
$batchSize = 100;

// Shortest time between two digests to one account. Under 24 hours, so that a daily
// run that starts a little earlier than the previous send (or a 23-hour day) counts.
$minGapSeconds = 22 * 3600;

/**
 * The local date of the latest send time ($hour:00 in $tz) at or before $ts.
 */
function digestSlotDate(int $ts, int $hour, DateTimeZone $tz): DateTimeImmutable
{
    $local = (new DateTimeImmutable('@' . $ts))->setTimezone($tz);
    $slot = $local->setTime($hour, 0);
    if ($slot > $local) {
        $slot = $slot->modify('-1 day');
    }
    return new DateTimeImmutable($slot->format('Y-m-d'), new DateTimeZone('UTC'));
}

// Throttling / SMTP quota protection (can be configured via env or config)
$maxPerRun = (int)($_ENV['SMTP_MAX_PER_RUN'] ?? ($config['cron']['smtp_max_per_run'] ?? 500));
$batchSendSize = (int)($_ENV['SMTP_BATCH_SIZE'] ?? ($config['cron']['smtp_batch_size'] ?? 50));
$smtpPerMinute = (int)($_ENV['SMTP_PER_MINUTE'] ?? ($config['cron']['smtp_per_minute'] ?? 200));
if ($smtpPerMinute < 1) $smtpPerMinute = 200;
$sleepSeconds = max(1, (int)ceil(60 * $batchSendSize / $smtpPerMinute));

$sentCount = 0;
// logMessage('INFO', 'Digest sender throttle config', ['max_per_run' => $maxPerRun, 'batch_send_size' => $batchSendSize, 'per_minute' => $smtpPerMinute, 'sleep_seconds' => $sleepSeconds]);

try {
    // Digests are a Pro entitlement: once the account_type migration has run, restrict the
    // selection to Pro accounts in SQL so Regular accounts are never picked up. Without the
    // column this cron keeps working before the migration lands (deploy order doesn't matter).
    // A suspended account (abuse guard) gets none.
    $where = 'digest_enabled = 1 AND COALESCE(address_ttl_days,1) > 1 AND id > ?';
    if (tableHasColumn('pro_users', 'account_type')) {
        $where .= " AND account_type = 'pro' AND (pro_expires_at IS NULL OR pro_expires_at > NOW())";
    }
    if (tableHasColumn('pro_users', 'suspended_at')) {
        $where .= ' AND suspended_at IS NULL';
    }
    // $where is built from the literals above only; both values are bound.
    $stmt = $pdo->prepare(
        "SELECT id, email_enc, digest_frequency_days, digest_last_sent, address_ttl_days, digest_hour, digest_tz
         FROM pro_users
         WHERE {$where}
         ORDER BY id
         LIMIT ?"
    );

    $lastId = 0;
    $considered = 0;
    do {
        $stmt->bindValue(1, $lastId, PDO::PARAM_INT);
        $stmt->bindValue(2, $limit > 0 ? min($batchSize, $limit - $considered) : $batchSize, PDO::PARAM_INT);
        $stmt->execute();
        $users = $stmt->fetchAll(PDO::FETCH_ASSOC);

        foreach ($users as $user) {
            // Respect overall max-per-run
            if ($maxPerRun > 0 && $sentCount >= $maxPerRun) {
                logMessage('INFO', 'Max digests per run reached, stopping early', ['sent' => $sentCount, 'max_per_run' => $maxPerRun]);
                break 2;
            }
            $userId = (int)$user['id'];
            $lastId = $userId;
            $considered++;

            // One account's failure must not stop the others.
            try {
                $freqDays = max(1, (int)$user['digest_frequency_days']);
                $lastSent = $user['digest_last_sent'];

                // Due when enough send times (the user's hour, in the user's timezone) have
                // passed since the last digest. A send time later in the day than the run is
                // served by the next run, so no hour is ever skipped by a once-a-day cron.
                if ($lastSent) {
                    $userHour = isset($user['digest_hour']) ? (int)$user['digest_hour'] : 5;
                    try {
                        $userTz = new DateTimeZone(!empty($user['digest_tz']) ? $user['digest_tz'] : 'UTC');
                    } catch (Exception $e) {
                        $userTz = new DateTimeZone('UTC');
                    }
                    $lastTs = strtotime($lastSent);
                    $days = (int)digestSlotDate($lastTs, $userHour, $userTz)
                        ->diff(digestSlotDate(time(), $userHour, $userTz))->format('%r%a');
                    if ($days < $freqDays || time() - $lastTs < $minGapSeconds) {
                        continue; // not time yet
                    }
                }

                // Gather unread messages that have not been included in a digest
                $msgStmt = $pdo->prepare(
                    "SELECT se.id, se.from_address, se.subject, se.received_at
                     FROM stored_emails se
                     JOIN temp_emails te ON se.temp_email_id = te.id
                     WHERE te.pro_user_id = ? AND se.digest_included_at IS NULL
                     ORDER BY se.received_at DESC
                     LIMIT 50"
                );
                $msgStmt->execute([$userId]);
                $messages = $msgStmt->fetchAll(PDO::FETCH_ASSOC);

                if (empty($messages)) {
                    // Nothing to send
                    continue;
                }

                // Build plaintext message
                $count = count($messages);
                // The recipient's language (epic #437): the account's, else English. A cron has no browser to ask.
                $locale = mailLocaleFor($pdo, $userId, $config['i18n'] ?? []);
                $lines = [];
                foreach ($messages as $m) {
                    // Sender, subject and time come from outside senders: plain text values for the line,
                    // never part of a catalog string. The dates keep today's format.
                    $from = $m['from_address'] ?? t('mail.digest.unknown_sender', [], $locale);
                    $subject = $m['subject'] ?? t('mail.digest.no_subject', [], $locale);
                    $received = date('Y-m-d H:i', strtotime($m['received_at'] ?? ''));
                    $lines[] = t('mail.digest.line', ['from' => $from, 'subject' => $subject, 'received' => $received], $locale);
                }

                $loginUrl = mailUrl($config, 'pro_login.php', $locale);
                $subjectLine = mailEncodeSubject(tp('mail.digest.subject', $count, [], $locale));
                $body = tp('mail.digest.body', $count, ['link' => $loginUrl, 'lines' => implode("\n", $lines)], $locale);

                // Send email using similar logic to pro_auth::sendLoginEmail
                // Decrypted from email_enc (pii_crypto.php). Null: ERROR already
                // logged, nothing sent and nothing marked, so the next run retries.
                $to = piiEmailOpen($user['email_enc'], ['user_id' => $userId]);
                if ($to === null) {
                    continue;
                }
                $fromAddress = $_ENV['EMAIL_FROM'] ?? ('noreply@' . ($config['email']['domain'] ?? 'manjo.me'));
                $headers = [];
                $headers[] = 'From: Mail Shield <' . $fromAddress . '>';
                $headers[] = 'MIME-Version: 1.0';
                $headers[] = 'Content-Type: text/plain; charset=UTF-8';
                $headersStr = implode("\r\n", $headers);

                // A dry run sends nothing, so it records nothing either.
                if ($dryRun) {
                    echo "DRY_RUN: Would send to user {$userId} with {$count} messages\n";
                    continue;
                }
                $envelope = '-f' . $fromAddress;
                $sent = mail($to, $subjectLine, $body, $headersStr, $envelope);
                if ($sent === false) {
                    logMessage('ERROR', 'mail() returned false when sending digest', ['user_id' => $userId]);
                }
                
                // Record results
                $now = date('Y-m-d H:i:s');
                $messageIds = array_map(function($m){ return (int)$m['id']; }, $messages);
                if ($sent) {
                    // Mark messages as included
                    $inClause = implode(',', $messageIds);
                    $pdo->prepare("UPDATE stored_emails SET digest_included_at = ? WHERE id IN ({$inClause})")->execute([$now]);
                    // Update pro_users.digest_last_sent
                    $pdo->prepare("UPDATE pro_users SET digest_last_sent = ? WHERE id = ?")->execute([$now, $userId]);
                    // Insert log
                    $lstmt = $pdo->prepare("INSERT INTO digest_logs (pro_user_id, scheduled_for, sent_at, message_ids, message_count, status) VALUES (?, ?, ?, ?, ?, 'sent')");
                    $lstmt->execute([$userId, $now, $now, json_encode($messageIds), count($messageIds)]);
                    // Metrics: increment digests_sent stat
                    try { updateStat('digests_sent', 1); } catch (Exception $_) {}
                    echo "Sent digest to user {$userId} ({$count} messages)\n";
                    $sentCount++;
                    // If we've sent a batch, sleep a little to respect per-minute rate
                    if ($batchSendSize > 0 && ($sentCount % $batchSendSize) === 0) {
                        logMessage('INFO', 'Throttling pause after batch', ['sent' => $sentCount, 'sleep_seconds' => $sleepSeconds]);
                        sleep($sleepSeconds);
                    }
                } else {
                    $lstmt = $pdo->prepare("INSERT INTO digest_logs (pro_user_id, scheduled_for, sent_at, message_ids, message_count, status, error_text) VALUES (?, ?, NULL, ?, ?, 'failed', ?)");
                    $lstmt->execute([$userId, $now, json_encode($messageIds), count($messageIds), 'Send failed']);
                    echo "Failed to send digest to user {$userId}\n";
                    // Failed sends still count toward attempts but not metrics; small pause to avoid hot-looping failures
                    sleep(1);
                }
            } catch (Throwable $e) {
                // The class only: a driver or mailer message may quote an address.
                logMessage('ERROR', 'Digest failed for user', ['user_id' => $userId, 'exception' => get_class($e)]);
                echo "Failed to process digest for user {$userId}\n";
            }
        }
    } while ($users && ($limit <= 0 || $considered < $limit));

    echo "Digest run complete.\n";
} catch (Exception $e) {
    echo "Error during digest run: " . $e->getMessage() . "\n";
    logMessage('ERROR', 'Digest run failed', ['error' => $e->getMessage()]);
    exit(1);
}

exit(0);
