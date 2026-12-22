<?php
/**
 * Retention sweeps run by cron/cleanup.php: webhook delivery records and the
 * short-lived sign-in records. Every function takes the PDO explicitly, works
 * on MySQL and SQLite, deletes in batches and returns counts only. Times are
 * computed in PHP.
 */

const RETENTION_BATCH = 500;
const DELIVERY_CONTENT_HOURS = 24;   // content of a finished delivery
const DELIVERY_PENDING_DAYS = 7;     // a pending delivery older than this is finished
const DELIVERY_RECORD_DAYS = 30;     // a finished delivery record, from creation
const SIGNIN_RECORD_DAYS = 7;        // rate-limit rows (longest window: 1 h) and expired tokens
const REGISTRATION_PASSWORD_HOURS = 24;

/** A delivery whose payload has been emptied cannot be sent again. */
function webhookDeliveryHasPayload($payload): bool
{
    return !in_array((string)$payload, ['', '{}'], true);
}

/** Delete every row the query selects the id of, RETENTION_BATCH at a time. */
function retentionDeleteByIds(PDO $pdo, string $table, string $selectSql, array $params): int
{
    $total = 0;
    do {
        $stmt = $pdo->prepare($selectSql . ' LIMIT ' . RETENTION_BATCH);
        $stmt->execute($params);
        $ids = $stmt->fetchAll(PDO::FETCH_COLUMN);
        if ($ids === []) break;
        $del = $pdo->prepare('DELETE FROM ' . $table . ' WHERE id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')');
        $del->execute($ids);
        $total += $del->rowCount();
    } while (count($ids) === RETENTION_BATCH && $del->rowCount() > 0);
    return $total;
}

/**
 * Pending deliveries the worker is no longer going to get through: older than
 * DELIVERY_PENDING_DAYS, or older than DELIVERY_CONTENT_HOURS (retries are over
 * within minutes) when the mail they carry is no longer stored. A row claimed
 * by a sender, or waiting for a later attempt, is left alone.
 */
function retentionFinishStaleDeliveries(PDO $pdo, int $now): int
{
    $at = static fn(int $t): string => date('Y-m-d H:i:s', $t);
    $weekAgo = $at($now - DELIVERY_PENDING_DAYS * 86400);
    $due = "status = 'pending' AND (next_attempt_at IS NULL OR next_attempt_at <= ?)";
    $select = $pdo->prepare("SELECT id, payload, created_at FROM pro_webhook_deliveries WHERE $due AND created_at < ? AND id > ? ORDER BY id LIMIT " . RETENTION_BATCH);
    $mail = $pdo->prepare('SELECT 1 FROM stored_emails WHERE temp_email_id = ? AND received_at = ? AND (expires_at IS NULL OR expires_at > ?) LIMIT 1');
    $finish = $pdo->prepare("UPDATE pro_webhook_deliveries SET status = 'failed', last_error = 'Expired before delivery', payload = '{}', response_body = NULL, updated_at = ? WHERE id = ? AND $due");

    $count = 0;
    $lastId = 0;
    do {
        $select->execute([$at($now), $at($now - DELIVERY_CONTENT_HOURS * 3600), $lastId]);
        $rows = $select->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $row) {
            $lastId = (int)$row['id'];
            if ((string)$row['created_at'] >= $weekAgo) {
                $payload = json_decode((string)$row['payload'], true);
                if (!isset($payload['temp_email_id'], $payload['received_at'])) continue;
                $mail->execute([$payload['temp_email_id'], $payload['received_at'], $at($now)]);
                $stored = $mail->fetchColumn();
                $mail->closeCursor();
                if ($stored !== false) continue;
            }
            $finish->execute([$at($now), $lastId, $at($now)]);
            $count += $finish->rowCount();
        }
    } while (count($rows) === RETENTION_BATCH);
    return $count;
}

/** Empty what finished deliveries carried, once DELIVERY_CONTENT_HOURS have passed. */
function retentionEmptyFinishedDeliveries(PDO $pdo, int $now): int
{
    $select = $pdo->prepare(
        "SELECT id, last_error FROM pro_webhook_deliveries
          WHERE status IN ('succeeded', 'failed') AND COALESCE(updated_at, created_at) < ?
            AND (payload <> '{}' OR response_body IS NOT NULL OR last_error LIKE 'HTTP % %')
            AND id > ? ORDER BY id LIMIT " . RETENTION_BATCH
    );
    // updated_at = updated_at: the time the delivery finished stays as it was.
    $empty = $pdo->prepare("UPDATE pro_webhook_deliveries SET payload = '{}', response_body = NULL, last_error = ?, updated_at = updated_at WHERE id = ?");

    $cutoff = date('Y-m-d H:i:s', $now - DELIVERY_CONTENT_HOURS * 3600);
    $count = 0;
    $lastId = 0;
    do {
        $select->execute([$cutoff, $lastId]);
        $rows = $select->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $row) {
            $lastId = (int)$row['id'];
            // last_error carries the status code followed by the response body.
            $error = $row['last_error'] === null ? null : preg_replace('/^(HTTP \d+) .*/s', '$1', (string)$row['last_error']);
            $empty->execute([$error, $lastId]);
            $count += $empty->rowCount();
        }
    } while (count($rows) === RETENTION_BATCH);
    return $count;
}

/** @return array{orphaned:int, expired:int, deleted:int, emptied:int} */
function retentionSweepWebhookDeliveries(PDO $pdo, ?int $now = null): array
{
    $now = $now ?? time();
    return [
        'orphaned' => retentionDeleteByIds($pdo, 'pro_webhook_deliveries',
            'SELECT d.id FROM pro_webhook_deliveries d LEFT JOIN pro_webhooks w ON w.id = d.webhook_id WHERE w.id IS NULL', []),
        'expired' => retentionFinishStaleDeliveries($pdo, $now),
        'deleted' => retentionDeleteByIds($pdo, 'pro_webhook_deliveries',
            "SELECT id FROM pro_webhook_deliveries WHERE status IN ('succeeded', 'failed') AND created_at < ?",
            [date('Y-m-d H:i:s', $now - DELIVERY_RECORD_DAYS * 86400)]),
        'emptied' => retentionEmptyFinishedDeliveries($pdo, $now),
    ];
}

/**
 * Sweep the sign-in records. Each table on its own: a missing table or column
 * skips that one (reported through $onError) and the rest still run.
 *
 * @return array<string,int> rows deleted per sweep that ran
 */
function retentionSweepSigninRecords(PDO $pdo, ?int $now = null, ?callable $onError = null): array
{
    $now = $now ?? time();
    $old = date('Y-m-d H:i:s', $now - SIGNIN_RECORD_DAYS * 86400);
    $sweeps = [
        // Registration passwords (login_tokens.php) go sooner than other pending changes.
        'registration_passwords' => ['pending_profile_changes',
            "SELECT id FROM pending_profile_changes WHERE action = 'set_password' AND used = 1 AND data LIKE '%\"registration_password_hash\"%' AND expires_at < ?",
            date('Y-m-d H:i:s', $now - REGISTRATION_PASSWORD_HOURS * 3600)],
    ];
    foreach ([
        'login_attempts' => 'attempt_at',
        'magic_link_requests' => 'requested_at',
        'registration_requests' => 'requested_at',
        'two_factor_attempts' => 'attempt_at',
        'two_factor_enroll_requests' => 'requested_at',
        'login_tokens' => 'expires_at',
        'pending_profile_changes' => 'expires_at',
    ] as $table => $column) {
        $sweeps[$table] = [$table, "SELECT id FROM $table WHERE $column < ?", $old];
    }

    $counts = [];
    foreach ($sweeps as $name => [$table, $sql, $cutoff]) {
        try {
            $counts[$name] = retentionDeleteByIds($pdo, $table, $sql, [$cutoff]);
        } catch (Throwable $e) {
            if ($onError !== null) $onError($name, $e);
        }
    }
    return $counts;
}
