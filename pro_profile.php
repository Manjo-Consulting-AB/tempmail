<?php
/**
 * Simple endpoint to get/update pro user profile/settings (JSON)
 */
require_once 'config.php';
require_once __DIR__ . '/client/backend/bootstrap.php';
require_once __DIR__ . '/TwoFactorAuth.php';
require_once __DIR__ . '/php_imap_processor.php';
require_once __DIR__ . '/feed_token.php';
// Retention holds (#369 step 4/5): the "30 days (n/4)" option in the Default
// lifetime card. The library reads no session and echoes nothing, so loading
// it here is safe.
require_once __DIR__ . '/retention_hold.php';
// Pulls in redeemVoucherForEmail() for the upgrade_with_voucher action below.
// pro_auth.php guards its actual HTTP endpoints behind
// `if (realpath($_SERVER['SCRIPT_FILENAME']) === realpath(__FILE__)):` — since
// the entry script for this request is pro_profile.php, not pro_auth.php,
// that condition is false here and none of pro_auth.php's endpoint code
// (including its session_start()/header() calls) runs. Only its top-level
// function definitions are loaded, which is exactly what we need.
require_once __DIR__ . '/pro_auth.php';
require_once __DIR__ . '/email_log_ref.php';
require_once __DIR__ . '/pro_remember.php';
session_start();
// A suspended account is signed out before anything trusts the session.
if (function_exists('proSessionEndIfSuspended')) {
    proSessionEndIfSuspended();
}
if (function_exists('i18nUseAppLocale')) {
    i18nUseAppLocale($pdo, isset($_SESSION['pro_user_id']) ? (int) $_SESSION['pro_user_id'] : null, $_SERVER, $config['i18n'] ?? [], true);
}

header('Content-Type: application/json');

// Start output buffering so accidental warnings/echoes don't break JSON responses
ob_start();

function send_json($data) {
    // Clear any buffered output to avoid invalid JSON
    $buf = @ob_get_clean();
    if (!empty($buf)) {
        // Log the unexpected output for debugging
        logMessage('WARNING', 'Unexpected output while generating JSON response', ['output' => substr($buf,0,2000)]);
    }
    header('Content-Type: application/json');
    echo json_encode($data);
    // Ensure script ends after sending JSON
    exit;
}

if (!isset($_SESSION['pro_user_id']) || !$_SESSION['pro_user_id']) {
    echo json_encode(['success' => false, 'error' => t('profile.error.not_authenticated')]);
    exit;
}

$userId = (int)$_SESSION['pro_user_id'];
$action = $_POST['action'] ?? $_GET['action'] ?? '';

// CSRF: only the pure reads below may be reached by GET or without a
// same-origin Origin/Referer. Every other action — including any action
// added later and the *_get_token actions, which mint a token on first use —
// must be a POST from this site's own pages. The per-case checks further down
// predate this gate and are kept; they are now redundant but harmless.
$proProfileReadOnlyActions = [
    'get_ttl',
    'retention_hold_status',
    'get_profile',
    'get_digest_settings',
    'totp_status',
    'webhooks_list',
    'webhook_deliveries',
];
if (!in_array($action, $proProfileReadOnlyActions, true)) {
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        http_response_code(405);
        header('Allow: POST');
        send_json(['success' => false, 'error' => t('profile.error.method_not_allowed')]);
    }
    if (!requireSameOriginRequest()) {
        logMessage('WARNING', 'Cross-origin pro_profile request rejected', [
            'user_id' => $userId,
            'action' => is_string($action) ? mb_substr($action, 0, 50) : '',
        ]);
        http_response_code(403);
        send_json(['success' => false, 'error' => t('profile.error.forbidden')]);
    }
}

// Webhook signing secrets: AES-256-GCM under WEBHOOKS_KEY, fail closed - see
// webhook_secret.php.
require_once __DIR__ . '/webhook_secret.php';

// MCP personal access tokens (epic #318, mcp_tokens.php). Loaded here rather
// than at the top so it does not sit between session_start() and
// proSessionEndIfSuspended() above — abuse_guard_test.php scans that window.
require_once __DIR__ . '/mcp_tokens.php';

// Helper: current password_hash for a pro user, or null if unset/column missing.
// Several profile-security actions (password change, 2FA enroll/disable) need
// this same "does a password exist" check.
function pro_user_password_hash(int $userId): ?string {
    global $pdo;
    try {
        $colStmt = $pdo->query("SHOW COLUMNS FROM pro_users LIKE 'password_hash'");
        if ($colStmt->rowCount() === 0) {
            return null;
        }
        $stmt = $pdo->prepare("SELECT password_hash FROM pro_users WHERE id = ? LIMIT 1");
        $stmt->execute([$userId]);
        $hash = $stmt->fetchColumn();
        return !empty($hash) ? $hash : null;
    } catch (Exception $e) {
        return null;
    }
}

function pro_user_has_password(int $userId): bool {
    return pro_user_password_hash($userId) !== null;
}

/**
 * Per-account limit for account changes (abuse_guard.php), per clock hour and
 * optionally per day. Fail-open: without the guard nothing is limited.
 */
function profileRateLimited(string $scope, int $userId, int $perHour, int $perDay = 0): bool {
    global $pdo;
    try {
        require_once __DIR__ . '/abuse_guard.php';
        if (!abuseGuardAvailable()) {
            return false;
        }
        $rules = [[$scope, (string) $userId, $perHour, 3600]];
        if ($perDay > 0) {
            $rules[] = [$scope, (string) $userId, $perDay, 86400];
        }
        $limit = abuseRateLimit($pdo, $rules, time());
        if ($limit['limited'] && $limit['first']) {
            logMessage('WARNING', 'Account change rate limit reached', ['user_id' => $userId, 'scope' => $scope]);
        }
        return $limit['limited'];
    } catch (Throwable $e) {
        logMessage('WARNING', 'Account change rate limit failed', ['user_id' => $userId, 'error' => $e->getMessage()]);
        return false;
    }
}

// Pro-gating: används av de actions som kräver aktivt Pro-konto.
// Se documentaion/ACCOUNT_TIERS.md §3.
/**
 * The account-deletion mail, with a paragraph after the greeting when the
 * account has a live subscription: deleting the account does not cancel it.
 */
function withSubscriptionNotice(PDO $pdo, int $userId, string $message, ?string $locale): string {
    require_once __DIR__ . '/paddle_sync.php';
    if (!paddleDeletionNoticeNeeded($pdo, $userId)) {
        return $message;
    }
    $notice = t('mail.delete_subscription.notice', ['button' => t('profile.account.billing_btn', [], $locale)], $locale);
    [$greeting, $rest] = explode("\n\n", $message, 2) + [1 => ''];
    return $greeting . "\n\n" . $notice . "\n\n" . $rest;
}

function require_pro(int $userId): void {
    if (!proUserIsPro($userId)) {
        logMessage('INFO', 'Pro-only action refused for non-pro account', ['user_id' => $userId]);
        send_json(['success' => false, 'error' => t('profile.error.pro_required'), 'pro_required' => true]);
    }
}

/**
 * The retention-hold status (#369 step 4/5) as the Default lifetime card's
 * script consumes it: retentionHoldStatus() itself — one source of truth —
 * with the two server-local timestamps converted to ISO 8601 so the browser
 * can format them, plus is_pro, which decides whether the "30 days" option may
 * be offered at all. Fail-soft: a database error reads as the feature being
 * unavailable rather than breaking the whole get_ttl answer.
 */
function proProfileRetentionStatus(int $userId): array {
    global $pdo;
    try {
        $status = retentionHoldStatus($pdo, $userId);
    } catch (Throwable $e) {
        logMessage('WARNING', 'Failed reading retention-hold status', ['user_id' => $userId, 'error' => $e->getMessage()]);
        [$days, $max] = retentionHoldSettings();
        $status = ['available' => false, 'active' => null, 'used' => 0, 'max' => $max, 'days' => $days, 'next_available_at' => null];
    }

    $toIso = static function ($value) {
        if (!is_string($value) || $value === '') {
            return null;
        }
        $ts = strtotime($value);
        return $ts === false ? null : date('c', $ts);
    };
    if (is_array($status['active'])) {
        $status['active']['started_at'] = $toIso($status['active']['started_at'] ?? null);
        $status['active']['ends_at'] = $toIso($status['active']['ends_at'] ?? null);
    }
    $status['next_available_at'] = $toIso($status['next_available_at']);
    $status['is_pro'] = proUserIsPro($userId);
    return $status;
}

// Is the per-hook address routing schema in place? (epic #251)
//
// True only when all three objects migrate_webhook_addresses.php adds exist, so
// a half-migrated database reads as "not routed" and the actions below keep
// their pre-routing shape — the same rule ImapProcessor::hookRoutingAvailable()
// applies on the dispatch side. Cached: the answer cannot change while one
// process is running. function_exists-guarded so a repeated require cannot
// redeclare it.
if (!function_exists('proWebhookRoutingAvailable')) {
    function proWebhookRoutingAvailable(): bool {
        static $available = null;
        if ($available === null) {
            $available = tableHasColumn('pro_webhook_addresses', 'webhook_id')
                && tableHasColumn('pro_webhooks', 'include_temporary')
                && tableHasColumn('temp_emails', 'hooks_paused');
        }
        return $available;
    }
}

// Helper: notification email for 2FA activation/deactivation. Never includes
// the secret or any code — see documentaion/2FA_DESIGN.md §3 and §5.5.
function send_2fa_notification_email(int $userId, string $event): void {
    global $pdo, $config;
    try {
        $email = proUserEmail($pdo, $userId);
        if (!$email) {
            return;
        }

        // The account holder's own request (epic #437): their saved language, then the page's.
        $locale = mailLocaleFor($pdo, $userId, $config['i18n'] ?? [], i18nLocale());
        if ($event === 'enabled') {
            $subject = mailEncodeSubject(t('mail.twofa_enabled.subject', [], $locale));
            $message = t('mail.twofa_enabled.body', [], $locale);
        } else {
            $subject = mailEncodeSubject(t('mail.twofa_disabled.subject', [], $locale));
            $message = t('mail.twofa_disabled.body', [], $locale);
        }

        $from = $_ENV['EMAIL_FROM'] ?? ('noreply@' . ($config['email']['domain'] ?? 'manjo.me'));
        $headers = [];
        $headers[] = 'From: Mail Shield <' . $from . '>';
        $headers[] = 'MIME-Version: 1.0';
        $headers[] = 'Content-Type: text/plain; charset=UTF-8';
        $headersStr = implode("\r\n", $headers);
        @mail($email, $subject, $message, $headersStr);
    } catch (Exception $e) {
        logMessage('WARNING', 'Failed sending 2FA notification email', ['error' => $e->getMessage(), 'user_id' => $userId, 'event' => $event]);
    }
}

try {
    switch ($action) {
        case 'get_ttl':
            $stmt = $pdo->prepare("SELECT COALESCE(address_ttl_days, 1) AS ttl_days FROM pro_users WHERE id = ? LIMIT 1");
            $stmt->execute([$userId]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            $ttl = $row['ttl_days'] ?? 1;
            // The retention-hold state rides along here rather than costing the
            // page a second request on load.
            send_json(['success' => true, 'ttl_days' => (int)$ttl, 'retention' => proProfileRetentionStatus($userId)]);
            break;

        case 'get_profile':
            // Return basic pro user profile (email and whether password is set)
            $stmt = $pdo->prepare("SELECT email_enc, pro_expires_at FROM pro_users WHERE id = ? LIMIT 1");
            $stmt->execute([$userId]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$row) {
                    send_json(['success' => false, 'error' => t('profile.error.user_not_found')]);
            }
            $profile = [
                // The owner's own address, decrypted for display ('' + ERROR if it cannot be).
                'email' => piiEmailOpen($row['email_enc'], ['user_id' => $userId]) ?? '',
                'pro_expires_at' => $row['pro_expires_at'] ?? null,
                'account_type' => proUserAccountType($userId),
                'is_pro' => proUserIsPro($userId)
            ];
            // Check if password_hash column exists and is set
            try {
                $colStmt = $pdo->query("SHOW COLUMNS FROM pro_users LIKE 'password_hash'");
                if ($colStmt->rowCount() > 0) {
                    $pstmt = $pdo->prepare("SELECT password_hash IS NOT NULL AND password_hash != '' AS has_password FROM pro_users WHERE id = ? LIMIT 1");
                    $pstmt->execute([$userId]);
                    $pr = $pstmt->fetch(PDO::FETCH_ASSOC);
                    $profile['has_password'] = !empty($pr['has_password']);
                } else {
                    $profile['has_password'] = false;
                }
            } catch (Exception $e) {
                $profile['has_password'] = false;
            }
            send_json(['success' => true, 'profile' => $profile]);
            break;

        case 'get_digest_settings':
            $stmt = $pdo->prepare("SELECT digest_enabled, COALESCE(digest_frequency_days,1) AS digest_frequency_days, COALESCE(address_ttl_days,1) AS address_ttl_days, digest_last_sent, digest_hour, digest_tz FROM pro_users WHERE id = ? LIMIT 1");
            $stmt->execute([$userId]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$row) {
                send_json(['success' => false, 'error' => t('profile.error.user_not_found')]);
            }
            // Determine max allowed frequency (address_ttl_days - 1), ensure at least 1
            $addressTtl = (int)($row['address_ttl_days'] ?? 1);
            $maxFreq = max(1, max(1, $addressTtl - 1));
            $res = [
                'success' => true,
                'digest_enabled' => (int)$row['digest_enabled'],
                'digest_frequency_days' => (int)$row['digest_frequency_days'],
                'address_ttl_days' => $addressTtl,
                'max_allowed_frequency_days' => $maxFreq,
                'digest_last_sent' => $row['digest_last_sent'] ?? null,
                'digest_hour' => isset($row['digest_hour']) ? (is_null($row['digest_hour']) ? null : (int)$row['digest_hour']) : null,
                'digest_tz' => $row['digest_tz'] ?? null,
                'pro_required' => !proUserIsPro($userId)
            ];
            send_json($res);
            break;

        case 'update_digest_settings':
            require_pro($userId);
            // Expects: digest_enabled (0/1), digest_frequency_days (int), optional digest_hour (0-23), digest_tz (IANA)
            $enabled = isset($_POST['digest_enabled']) ? (int)$_POST['digest_enabled'] : 0;
            $freq = isset($_POST['digest_frequency_days']) ? (int)$_POST['digest_frequency_days'] : 1;
            $hour = array_key_exists('digest_hour', $_POST) ? ($_POST['digest_hour'] === '' ? null : (int)$_POST['digest_hour']) : null;
            $tz = isset($_POST['digest_tz']) ? trim($_POST['digest_tz']) : null;

            // Fetch address_ttl_days to validate
            $s = $pdo->prepare("SELECT COALESCE(address_ttl_days,1) AS address_ttl_days FROM pro_users WHERE id = ? LIMIT 1");
            $s->execute([$userId]);
            $r = $s->fetch(PDO::FETCH_ASSOC);
            $addressTtl = (int)($r['address_ttl_days'] ?? 1);
            $maxFreq = max(1, $addressTtl - 1);

            if ($enabled && $addressTtl <= 1) {
                send_json(['success' => false, 'error' => t('profile.digest.error_ttl_one', ['days' => 1])]);
            }

            if ($freq < 1 || $freq > $maxFreq) {
                send_json(['success' => false, 'error' => t('profile.digest.error_frequency'), 'max_allowed' => $maxFreq]);
            }

            // Validate hour if provided
            if (!is_null($hour)) {
                if ($hour < 0 || $hour > 23) {
                    send_json(['success' => false, 'error' => t('profile.digest.error_hour')]);
                }
            }

            // Validate timezone if provided (must be a valid identifier)
            if ($tz !== null && $tz !== '') {
                $validTz = in_array($tz, timezone_identifiers_list(), true);
                if (!$validTz) {
                    send_json(['success' => false, 'error' => t('profile.digest.error_timezone')]);
                }
            } else {
                $tz = null; // normalize empty to null
            }

            // Build update statement dynamically to avoid overwriting fields unintentionally
            $updates = ['digest_enabled = ?', 'digest_frequency_days = ?'];
            $params = [$enabled, $freq];
            if (!is_null($hour)) {
                $updates[] = 'digest_hour = ?';
                $params[] = $hour;
            }
            if ($tz !== null) {
                $updates[] = 'digest_tz = ?';
                $params[] = $tz;
            }
            $params[] = $userId;
            $sql = "UPDATE pro_users SET " . implode(', ', $updates) . " WHERE id = ?";
            $u = $pdo->prepare($sql);
            $u->execute($params);
            logMessage('INFO', 'Pro user updated digest settings', ['user_id' => $userId, 'enabled' => $enabled, 'freq' => $freq, 'hour' => $hour, 'tz' => $tz]);
            send_json(['success' => true, 'digest_enabled' => $enabled, 'digest_frequency_days' => $freq, 'digest_hour' => $hour, 'digest_tz' => $tz]);
            break;

        case 'update_email':
            // Since account-recovery-relevant and doesn't require the current
            // password (many accounts here are magic-link-only, with no password
            // set at all), this is a high-value CSRF target - the confirmation
            // link goes to the attacker-supplied new address, so a forged request
            // combined with the attacker clicking their own emailed link would be
            // a full account takeover.
            if (!requireSameOriginRequest()) {
                logMessage('WARNING', 'Rejected cross-origin update_email request', ['user_id' => $userId]);
                send_json(['success' => false, 'error' => t('profile.error.invalid_origin')]);
            }
            $rawEmail = $_POST['email'] ?? '';
            // Detect suspicious patterns
            $suspicious = detectSuspiciousPatterns((string)$rawEmail);
            if (!empty($suspicious)) {
                logMessage('WARNING', 'Suspicious email update attempt', ['patterns' => $suspicious, 'user_id' => $userId]);
                // Flagga IP för blockering - never on base64_payload alone
                $flagPatterns = patternsWarrantingIpFlag($suspicious);
                if ($flagPatterns) {
                    flagMaliciousActivity(getVisitorIp(), 'Suspicious email update: ' . implode(', ', $flagPatterns)); // nosemgrep: php.lang.security.injection.tainted-sql-string.tainted-sql-string
                }
                send_json(['success' => false, 'error' => t('profile.error.invalid_request')]);
            }
            $newEmail = sanitizeEmail($rawEmail);
            if (!$newEmail) {
                send_json(['success' => false, 'error' => t('profile.error.invalid_email')]);
            }
            // Disallow using the service's own email domain for account addresses
            $forbiddenDomain = strtolower($config['email']['domain'] ?? 'manjo.me');
            $parts = explode('@', $newEmail);
            $domainPart = isset($parts[1]) ? strtolower($parts[1]) : '';
            if ($domainPart === $forbiddenDomain) {
                send_json(['success' => false, 'error' => t('profile.error.own_domain', ['domain' => $forbiddenDomain])]);
            }
            // Without the keys the check below would find nothing and the
            // change could never be applied (pii_crypto.php): refuse up front.
            if (!piiEmailRequireKeys('update_email')) {
                send_json(['success' => false, 'error' => t('profile.error.email_unavailable')]);
            }
            // The session alone does not move the account to another address.
            $storedHash = pro_user_password_hash($userId);
            if ($storedHash === null) {
                send_json(['success' => false, 'error' => t('profile.error.set_password_first')]);
            }
            if (profileRateLimited('account_password', $userId, 5, 20)) {
                send_json(['success' => false, 'rate_limited' => true, 'error' => t('profile.error.too_many_attempts')]);
            }
            $currentPassword = $_POST['current_password'] ?? '';
            if (!is_string($currentPassword) || !password_verify($currentPassword, $storedHash)) {
                logMessage('WARNING', 'Rejected update_email with invalid password', ['user_id' => $userId]);
                send_json(['success' => false, 'error' => t('profile.twofa.error_invalid_password')]);
            }
            // Ensure no other pro_user uses this email
            $stmt = $pdo->prepare("SELECT id FROM pro_users WHERE email_hash = ? AND id <> ? LIMIT 1");
            $stmt->execute([piiEmailLookupHash((string) $newEmail), $userId]);
            if ($stmt->fetch()) {
                send_json(['success' => false, 'error' => t('profile.error.email_in_use')]);
            }
            // Create pending change and send confirmation link to the NEW email address
            try {
                $token = bin2hex(random_bytes(24));
                $expires = date('Y-m-d H:i:s', strtotime('+2 hours'));
                $data = json_encode(['new_email' => $newEmail]);
                $ins = $pdo->prepare("INSERT INTO pending_profile_changes (user_id, action, data, token, expires_at) VALUES (?, 'update_email', ?, ?, ?)");
                $ins->execute([$userId, $data, pendingChangeStoredToken($pdo, $token), $expires]);

                // Send confirmation email to the new email address
                // The mail goes to the NEW address, which has no account: the language is the requesting account's.
                $locale = mailLocaleFor($pdo, $userId, $config['i18n'] ?? [], i18nLocale());
                $confirmUrl = mailUrl($config, 'pro_auth.php?confirm_profile_change=' . urlencode($token), $locale);
                $subject = mailEncodeSubject(t('mail.confirm_email.subject', [], $locale));
                $message = t('mail.confirm_email.body', ['link' => $confirmUrl], $locale);
                $from = $_ENV['EMAIL_FROM'] ?? ('noreply@' . ($config['email']['domain'] ?? 'manjo.me'));
                $headers = [];
                $headers[] = 'From: Mail Shield <' . $from . '>';
                $headers[] = 'MIME-Version: 1.0';
                $headers[] = 'Content-Type: text/plain; charset=UTF-8';
                $headersStr = implode("\r\n", $headers);
                @mail($newEmail, $subject, $message, $headersStr);

                logMessage('INFO', 'Pending email change created', ['user_id' => $userId] + emailLogContext((string) $newEmail, null, 'new_email_ref'));
                send_json(['success' => true, 'message' => t('profile.message.confirmation_sent')]);
            } catch (Exception $e) {
                logMessage('ERROR', 'Failed creating pending email change', ['error' => $e->getMessage(), 'user_id' => $userId]);
                send_json(['success' => false, 'error' => t('profile.error.confirm_failed')]);
            }
            break;

        case 'set_password':
            $password = $_POST['password'] ?? '';
            $confirm = $_POST['confirm'] ?? '';

            if (empty($password) || $password !== $confirm) {
                send_json(['success' => false, 'error' => t('profile.password.error_mismatch')]);
            }
            if (strlen($password) < 8) {
                send_json(['success' => false, 'error' => t('profile.password.error_short', ['min' => 8])]);
            }
            if (strlen($password) > 256) {
                send_json(['success' => false, 'error' => t('profile.password.error_long', ['max' => 256])]);
            }

            // Ensure password_hash column exists
            $colStmt = $pdo->query("SHOW COLUMNS FROM pro_users LIKE 'password_hash'");
            if ($colStmt->rowCount() === 0) {
                send_json(['success' => false, 'error' => t('profile.password.error_unavailable')]);
            }

            // Create pending change and send confirmation link to the current email address
            try {
                $hash = password_hash($password, PASSWORD_DEFAULT);
                $token = bin2hex(random_bytes(24));
                $expires = date('Y-m-d H:i:s', strtotime('+2 hours'));
                $data = json_encode(['password_hash' => $hash]);
                $ins = $pdo->prepare("INSERT INTO pending_profile_changes (user_id, action, data, token, expires_at) VALUES (?, 'set_password', ?, ?, ?)");
                $ins->execute([$userId, $data, pendingChangeStoredToken($pdo, $token), $expires]);

                // Send confirmation email to current user email
                $locale = mailLocaleFor($pdo, $userId, $config['i18n'] ?? [], i18nLocale());
                $confirmUrl = mailUrl($config, 'pro_auth.php?confirm_profile_change=' . urlencode($token), $locale);
                $to = $_SESSION['pro_user_email'] ?? '';
                $subject = mailEncodeSubject(t('mail.confirm_password.subject', [], $locale));
                $message = t('mail.confirm_password.body', ['link' => $confirmUrl], $locale);
                $from = $_ENV['EMAIL_FROM'] ?? ('noreply@' . ($config['email']['domain'] ?? 'manjo.me'));
                $headers = [];
                $headers[] = 'From: Mail Shield <' . $from . '>';
                $headers[] = 'MIME-Version: 1.0';
                $headers[] = 'Content-Type: text/plain; charset=UTF-8';
                $headersStr = implode("\r\n", $headers);
                @mail($to, $subject, $message, $headersStr);

                logMessage('INFO', 'Pending password change created', ['user_id' => $userId]);
                send_json(['success' => true, 'message' => t('profile.password.link_sent')]);
            } catch (Exception $e) {
                logMessage('ERROR', 'Failed creating pending password change', ['error' => $e->getMessage(), 'user_id' => $userId]);
                send_json(['success' => false, 'error' => t('profile.error.confirm_failed')]);
            }
            break;

        case 'rotate_signing_keys':
            // Executes immediately with no confirmation step at all - a forged
            // cross-site request would silently invalidate the victim's client-agent
            // signing keys, breaking their configured mail filtering (CSRF-triggered DoS).
            if (!requireSameOriginRequest()) {
                logMessage('WARNING', 'Rejected cross-origin rotate_signing_keys request', ['user_id' => $userId]);
                send_json(['success' => false, 'error' => t('profile.error.invalid_origin')]);
            }
            require_pro($userId);
            try {
                $keys = clientBackendRotateUserSigningKeys($userId);
                if (!$keys) {
                    send_json(['success' => false, 'error' => t('profile.agent.error_rotate')]);
                }

                logMessage('INFO', 'Rotated client signing keys', ['user_id' => $userId, 'key_id' => $keys['key_id'] ?? null]);
                send_json(['success' => true, 'message' => t(empty($keys['agents_failed']) ? 'profile.agent.rotated' : 'profile.agent.rotated_partial'), 'key_id' => $keys['key_id'] ?? null]);
            } catch (Exception $e) {
                logMessage('ERROR', 'Failed rotating client signing keys', ['error' => $e->getMessage(), 'user_id' => $userId]);
                send_json(['success' => false, 'error' => t('profile.agent.error_rotate')]);
            }
            break;

        case 'billing_portal':
            // Mints a one-time Paddle customer portal URL for the signed-in
            // account. Not Pro-gated: a degraded account must still be able to
            // cancel, fix its card or fetch invoices. The customer id comes
            // only from payments the webhook linked to this user id — nothing
            // in the request can point it at another customer — and only the
            // URL goes back to the browser, never the API key or session.
            if (!requireSameOriginRequest()) {
                logMessage('WARNING', 'Rejected cross-origin billing_portal request', ['user_id' => $userId]);
                send_json(['success' => false, 'error' => t('profile.error.invalid_origin')]);
            }
            require_once __DIR__ . '/paddle_sync.php';
            require_once __DIR__ . '/paddle_api.php';
            try {
                $portalTarget = paddlePortalTarget($pdo, $userId);
            } catch (Exception $e) {
                logMessage('ERROR', 'billing_portal: Paddle tables unavailable', ['user_id' => $userId, 'error' => $e->getMessage()]);
                send_json(['success' => false, 'error' => t('profile.error.billing_unavailable')]);
            }
            if ($portalTarget === null) {
                send_json(['success' => false, 'error' => t('profile.error.no_subscription')]);
            }
            try {
                $portalUrl = paddleCreatePortalUrl(paddleServerSettings($config), $portalTarget['customer_id'], $portalTarget['subscription_ids']);
            } catch (Exception $e) {
                logMessage('ERROR', 'billing_portal: could not create a Paddle portal session', ['user_id' => $userId, 'error' => $e->getMessage()]);
                send_json(['success' => false, 'error' => t('profile.error.billing_failed')]);
            }
            logMessage('INFO', 'Paddle customer portal session created', ['user_id' => $userId]);
            send_json(['success' => true, 'url' => $portalUrl]);
            break;

        case 'upgrade_with_voucher':
            // Deliberately NOT gated by require_pro() — this action exists so a
            // logged-in Regular account can become Pro. It also works on an
            // already-Pro account, where redeemVoucherForEmail() just extends
            // pro_expires_at (existing, wanted behavior — see #58).
            if (!requireSameOriginRequest()) {
                logMessage('WARNING', 'Rejected cross-origin upgrade_with_voucher request', ['user_id' => $userId]);
                send_json(['success' => false, 'error' => t('profile.error.invalid_origin')]);
            }
            try {
                // Email must come from the session's own account, never from
                // POST — otherwise a logged-in attacker could redeem a code
                // against an arbitrary email address instead of their own.
                $email = proUserEmail($pdo, $userId);
                if (!$email) {
                    send_json(['success' => false, 'error' => t('profile.error.user_not_found')]);
                }

                $code = trim((string) ($_POST['code'] ?? ''));
                $result = redeemVoucherForEmail($email, $code);

                if (!$result['success']) {
                    send_json(['success' => false, 'error' => t(voucherRedemptionErrorKey($result['error_code']))]);
                }

                $s = $pdo->prepare("SELECT pro_expires_at FROM pro_users WHERE id = ? LIMIT 1");
                $s->execute([$userId]);
                $expiresAt = $s->fetchColumn();

                logMessage('INFO', 'Regular account upgraded to Pro via voucher', ['user_id' => $userId]);
                send_json(['success' => true, 'account_type' => 'pro', 'pro_expires_at' => $expiresAt !== false ? $expiresAt : null]);
            } catch (Exception $e) {
                logMessage('ERROR', 'Failed upgrading account via voucher', ['error' => $e->getMessage(), 'user_id' => $userId]);
                send_json(['success' => false, 'error' => t('profile.error.redeem_failed')]);
            }
            break;

        case 'totp_status':
            try {
                $state = TwoFactorAuth::getState($userId);
                $enabled = TwoFactorAuth::isEnabledFor($userId);
                $pending = $state !== null && $state['status'] === 'pending';

                send_json([
                    'success' => true,
                    'enabled' => $enabled,
                    'pending' => $pending,
                    'recovery_codes_left' => $enabled ? TwoFactorAuth::countUnusedRecoveryCodes($userId) : 0,
                    'confirmed_at' => $state['confirmed_at'] ?? null,
                    'has_password' => pro_user_has_password($userId),
                ]);
            } catch (Exception $e) {
                logMessage('ERROR', 'Failed fetching 2FA status', ['error' => $e->getMessage(), 'user_id' => $userId]);
                send_json(['success' => false, 'error' => t('profile.twofa.error_status')]);
            }
            break;

        case 'totp_begin_enroll':
            // Starts/replaces a pending enrollment. Behind requireSameOriginRequest()
            // like every other state-changing action here, plus a per-user hourly cap
            // so a stolen session can't be used to spam pending secrets/QR renders.
            if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
                send_json(['success' => false, 'error' => t('profile.error.method_not_allowed')]);
            }
            if (!requireSameOriginRequest()) {
                logMessage('WARNING', 'Rejected cross-origin totp_begin_enroll request', ['user_id' => $userId]);
                send_json(['success' => false, 'error' => t('profile.error.invalid_origin')]);
            }
            try {
                if (TwoFactorAuth::isEnabledFor($userId)) {
                    send_json(['success' => false, 'error' => t('profile.twofa.error_already_enabled')]);
                }

                $pdo->exec("CREATE TABLE IF NOT EXISTS two_factor_enroll_requests (
                    id INT AUTO_INCREMENT PRIMARY KEY,
                    user_id INT NOT NULL,
                    requested_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    INDEX idx_user_time (user_id, requested_at)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

                $windowMinutes = 60;
                $maxRequests = 10;
                $rl = $pdo->prepare("SELECT COUNT(*) FROM two_factor_enroll_requests WHERE user_id = ? AND requested_at > DATE_SUB(NOW(), INTERVAL ? MINUTE)");
                $rl->execute([$userId, $windowMinutes]);
                if ((int) $rl->fetchColumn() >= $maxRequests) {
                    logMessage('WARNING', '2fa_enroll_rate_limited', ['user_id' => $userId]);
                    send_json(['success' => false, 'error' => t('profile.twofa.error_enroll_limited')]);
                }
                $pdo->prepare("INSERT INTO two_factor_enroll_requests (user_id) VALUES (?)")->execute([$userId]);

                $enrollment = TwoFactorAuth::startEnrollment($userId);
                $otpauthUri = $enrollment['otpauth_uri'];

                // Group the secret into 4-character blocks for manual entry, e.g. "ABCD EFGH ...".
                $manualKey = trim(chunk_split($enrollment['secret'], 4, ' '));

                send_json([
                    'success' => true,
                    'otpauth_uri' => $otpauthUri,
                    'qr_svg' => TwoFactorAuth::renderQrSvg($otpauthUri),
                    'manual_key' => $manualKey,
                    // 2FA can still be enrolled without a password (it protects password
                    // login specifically); the UI uses this to explain the code has no
                    // effect until a password is set.
                    'has_password' => pro_user_has_password($userId),
                ]);
            } catch (Exception $e) {
                logMessage('ERROR', 'Failed starting 2FA enrollment', ['error' => $e->getMessage(), 'user_id' => $userId]);
                send_json(['success' => false, 'error' => t('profile.twofa.error_start')]);
            }
            break;

        case 'totp_confirm_enroll':
            if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
                send_json(['success' => false, 'error' => t('profile.error.method_not_allowed')]);
            }
            if (!requireSameOriginRequest()) {
                logMessage('WARNING', 'Rejected cross-origin totp_confirm_enroll request', ['user_id' => $userId]);
                send_json(['success' => false, 'error' => t('profile.error.invalid_origin')]);
            }
            try {
                $code = trim((string) ($_POST['code'] ?? ''));
                $ip = getVisitorIp();

                if (TwoFactorAuth::isChallengeBlocked($userId, $ip)) {
                    send_json(['success' => false, 'error' => t('profile.twofa.error_too_many')]);
                }

                $activated = TwoFactorAuth::activate($userId, $code);
                TwoFactorAuth::recordAttempt($userId, $ip, $activated);

                if (!$activated) {
                    // Generic error: never reveal whether it was the code, a missing
                    // pending enrollment, or an expired step that failed.
                    send_json(['success' => false, 'error' => t('profile.twofa.error_invalid_code')]);
                }

                $recoveryCodes = TwoFactorAuth::generateRecoveryCodes($userId);
                send_2fa_notification_email($userId, 'enabled');

                send_json(['success' => true, 'recovery_codes' => $recoveryCodes]);
            } catch (Exception $e) {
                logMessage('ERROR', 'Failed confirming 2FA enrollment', ['error' => $e->getMessage(), 'user_id' => $userId]);
                send_json(['success' => false, 'error' => t('profile.twofa.error_confirm')]);
            }
            break;

        case 'totp_disable':
            // Works the same whether the session came from a password login or a
            // magic link — magic link is the recovery path for a lost authenticator.
            if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
                send_json(['success' => false, 'error' => t('profile.error.method_not_allowed')]);
            }
            if (!requireSameOriginRequest()) {
                logMessage('WARNING', 'Rejected cross-origin totp_disable request', ['user_id' => $userId]);
                send_json(['success' => false, 'error' => t('profile.error.invalid_origin')]);
            }
            try {
                $storedHash = pro_user_password_hash($userId);
                if ($storedHash !== null) {
                    if (profileRateLimited('account_password', $userId, 5, 20)) {
                        send_json(['success' => false, 'rate_limited' => true, 'error' => t('profile.error.too_many_attempts')]);
                    }
                    $password = (string) ($_POST['password'] ?? '');
                    if ($password === '' || !password_verify($password, $storedHash)) {
                        logMessage('WARNING', 'Rejected totp_disable with invalid password', ['user_id' => $userId]);
                        send_json(['success' => false, 'error' => t('profile.twofa.error_invalid_password')]);
                    }
                }
                // No password set: there is no password login to protect, so an
                // authenticated session alone is enough to disable.

                if (!TwoFactorAuth::isEnabledFor($userId) && TwoFactorAuth::getState($userId) === null) {
                    send_json(['success' => false, 'error' => t('profile.twofa.error_not_enabled')]);
                }

                TwoFactorAuth::disable($userId);
                send_2fa_notification_email($userId, 'disabled');
                // See issue #15: track how this session was authenticated (password
                // vs. magic link) so the lost-authenticator recovery path is visible
                // in log_viewer.php, not just that a disable happened.
                logMessage('INFO', '2fa_disabled', [
                    'user_id' => $userId,
                    'login_method' => $_SESSION['pro_login_method'] ?? 'unknown',
                ]);

                send_json(['success' => true]);
            } catch (Exception $e) {
                logMessage('ERROR', 'Failed disabling 2FA', ['error' => $e->getMessage(), 'user_id' => $userId]);
                send_json(['success' => false, 'error' => t('profile.twofa.error_disable')]);
            }
            break;

        case 'totp_recovery_regenerate':
            if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
                send_json(['success' => false, 'error' => t('profile.error.method_not_allowed')]);
            }
            if (!requireSameOriginRequest()) {
                logMessage('WARNING', 'Rejected cross-origin totp_recovery_regenerate request', ['user_id' => $userId]);
                send_json(['success' => false, 'error' => t('profile.error.invalid_origin')]);
            }
            try {
                if (!TwoFactorAuth::isEnabledFor($userId)) {
                    send_json(['success' => false, 'error' => t('profile.twofa.error_not_enabled')]);
                }

                $code = trim((string) ($_POST['code'] ?? ''));
                $ip = getVisitorIp();

                if (TwoFactorAuth::isChallengeBlocked($userId, $ip)) {
                    send_json(['success' => false, 'error' => t('profile.twofa.error_too_many')]);
                }

                $valid = TwoFactorAuth::verifyForUser($userId, $code);
                TwoFactorAuth::recordAttempt($userId, $ip, $valid);

                if (!$valid) {
                    send_json(['success' => false, 'error' => t('profile.twofa.error_invalid_code')]);
                }

                $recoveryCodes = TwoFactorAuth::generateRecoveryCodes($userId);
                // Regenerating codes is a security-sensitive event similar to a
                // password change — revoke trusted devices per the design doc
                // so a compromised device can't keep skipping the challenge.
                TwoFactorAuth::revokeAllTrustedDevices($userId);
                send_json(['success' => true, 'recovery_codes' => $recoveryCodes]);
            } catch (Exception $e) {
                logMessage('ERROR', 'Failed regenerating 2FA recovery codes', ['error' => $e->getMessage(), 'user_id' => $userId]);
                send_json(['success' => false, 'error' => t('profile.twofa.error_regenerate')]);
            }
            break;

        case 'trusted_devices_list':
            if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
                send_json(['success' => false, 'error' => t('profile.error.method_not_allowed')]);
            }
            if (!requireSameOriginRequest()) {
                logMessage('WARNING', 'Rejected cross-origin trusted_devices_list request', ['user_id' => $userId]);
                send_json(['success' => false, 'error' => t('profile.error.invalid_origin')]);
            }
            try {
                $devices = TwoFactorAuth::listTrustedDevices($userId);
                send_json(['success' => true, 'devices' => array_map(function ($d) {
                    return [
                        'id' => (int) $d['id'],
                        'label' => $d['label'],
                        'created_at' => $d['created_at'],
                        'last_used_at' => $d['last_used_at'],
                        'expires_at' => $d['expires_at'],
                    ];
                }, $devices)]);
            } catch (Exception $e) {
                logMessage('ERROR', 'Failed listing trusted devices', ['error' => $e->getMessage(), 'user_id' => $userId]);
                send_json(['success' => false, 'error' => t('profile.twofa.error_list_devices')]);
            }
            break;

        case 'trusted_devices_revoke':
            if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
                send_json(['success' => false, 'error' => t('profile.error.method_not_allowed')]);
            }
            if (!requireSameOriginRequest()) {
                logMessage('WARNING', 'Rejected cross-origin trusted_devices_revoke request', ['user_id' => $userId]);
                send_json(['success' => false, 'error' => t('profile.error.invalid_origin')]);
            }
            try {
                if (!empty($_POST['all'])) {
                    TwoFactorAuth::revokeAllTrustedDevices($userId);
                    send_json(['success' => true]);
                }

                $deviceId = isset($_POST['id']) ? (int) $_POST['id'] : 0;
                if ($deviceId <= 0) {
                    send_json(['success' => false, 'error' => t('profile.twofa.error_invalid_device')]);
                }
                $revoked = TwoFactorAuth::revokeTrustedDevice($userId, $deviceId);
                if (!$revoked) {
                    send_json(['success' => false, 'error' => t('profile.security.error_device_not_found')]);
                }
                send_json(['success' => true]);
            } catch (Exception $e) {
                logMessage('ERROR', 'Failed revoking trusted device', ['error' => $e->getMessage(), 'user_id' => $userId]);
                send_json(['success' => false, 'error' => t('profile.twofa.revoke_failed')]);
            }
            break;

        // "Stay signed in" (pro_remember.php). Not Pro-gated: it is part of
        // signing in, for every account. POST + same-origin via the gate above.
        case 'stay_signed_in_list':
            if (!proRememberAvailable($pdo)) {
                send_json(['success' => true, 'available' => false, 'current_days' => 0, 'devices' => []]);
            }
            try {
                $current = proRememberCurrentToken($userId);
                $currentId = $current ? (int) $current['id'] : 0;
                send_json([
                    'success' => true,
                    'available' => true,
                    'current_days' => $current ? (int) $current['days'] : 0,
                    'devices' => array_map(function ($d) use ($currentId) {
                        return [
                            'id' => (int) $d['id'],
                            'label' => $d['label'],
                            'days' => (int) $d['days'],
                            'created_at' => $d['created_at'],
                            'last_used_at' => $d['last_used_at'],
                            'expires_at' => $d['expires_at'],
                            'is_current' => (int) $d['id'] === $currentId,
                        ];
                    }, proRememberList($pdo, $userId)),
                ]);
            } catch (Exception $e) {
                logMessage('ERROR', 'Failed listing stay-signed-in devices', ['error' => $e->getMessage(), 'user_id' => $userId]);
                send_json(['success' => false, 'error' => t('profile.security.stay_error_list')]);
            }
            break;

        case 'stay_signed_in_set':
            // Replaces this browser's token (if any) with one for the chosen
            // period; 0 = until the browser is closed, i.e. no token.
            $days = proRememberNormaliseDays($_POST['days'] ?? '');
            if ($days === 0 && (string) ($_POST['days'] ?? '') !== '0') {
                send_json(['success' => false, 'error' => t('profile.security.stay_error_period')]);
            }
            if (!proRememberAvailable($pdo)) {
                send_json(['success' => false, 'error' => t('profile.security.stay_error_unavailable')]);
            }
            $tokenId = proRememberIssue($userId, $days);
            if ($days > 0 && $tokenId === null) {
                send_json(['success' => false, 'error' => t('profile.security.stay_save_failed')]);
            }
            send_json(['success' => true, 'current_days' => $days]);
            break;

        case 'stay_signed_in_revoke':
            if (!proRememberAvailable($pdo)) {
                send_json(['success' => false, 'error' => t('profile.security.stay_error_unavailable')]);
            }
            try {
                $current = proRememberCurrentToken($userId);
                if (!empty($_POST['others'])) {
                    $count = proRememberRevokeAll($pdo, $userId, $current ? (int) $current['id'] : null);
                    logMessage('INFO', 'Stay-signed-in tokens revoked', ['user_id' => $userId, 'count' => $count]);
                    send_json(['success' => true]);
                }
                $tokenId = isset($_POST['id']) ? (int) $_POST['id'] : 0;
                if ($tokenId <= 0 || !proRememberRevoke($pdo, $userId, $tokenId)) {
                    send_json(['success' => false, 'error' => t('profile.security.error_device_not_found')]);
                }
                if ($current && (int) $current['id'] === $tokenId) {
                    proRememberClearCookie();
                }
                logMessage('INFO', 'Stay-signed-in tokens revoked', ['user_id' => $userId, 'count' => 1]);
                send_json(['success' => true]);
            } catch (Exception $e) {
                logMessage('ERROR', 'Failed revoking stay-signed-in device', ['error' => $e->getMessage(), 'user_id' => $userId]);
                send_json(['success' => false, 'error' => t('profile.security.stay_remove_failed')]);
            }
            break;

        // Connected apps: personal access tokens for the MCP server (epic #318,
        // mcp_tokens.php). Creating one is Pro-only, like every other way of
        // wiring an integration up; listing and revoking are not, so a
        // degraded account can still take a credential away. POST +
        // same-origin through the gate above; the token itself is answered
        // once, here, and never stored or logged.
        case 'mcp_token_list':
            if (!mcpTokenAvailable($pdo)) {
                send_json(['success' => true, 'available' => false, 'tokens' => []]);
            }
            try {
                send_json([
                    'success' => true,
                    'available' => true,
                    'tokens' => array_map(static function ($t) {
                        return [
                            'id' => (int) $t['id'],
                            'name' => (string) $t['name'],
                            'token_prefix' => (string) $t['token_prefix'],
                            'scopes' => (string) $t['scopes'],
                            'created_at' => (string) $t['created_at'],
                            'last_used_at' => $t['last_used_at'] !== null ? (string) $t['last_used_at'] : null,
                            'expires_at' => $t['expires_at'] !== null ? (string) $t['expires_at'] : null,
                            'expired' => (bool) $t['expired'],
                            // An app the user approved on the consent page (#331)
                            // rather than a token created here. The name is the
                            // app's own, so it is data the client must escape.
                            'is_oauth' => (bool) ($t['is_oauth'] ?? false),
                            'oauth_client_name' => ($t['oauth_client_name'] ?? null) !== null ? (string) $t['oauth_client_name'] : null,
                            'grant_created_at' => ($t['grant_created_at'] ?? null) !== null ? (string) $t['grant_created_at'] : null,
                        ];
                    }, mcpTokenList($pdo, $userId)),
                ]);
            } catch (Exception $e) {
                logMessage('ERROR', 'Failed listing MCP access tokens', ['error' => $e->getMessage(), 'user_id' => $userId]);
                send_json(['success' => false, 'error' => t('profile.apps.error_list')]);
            }
            break;

        case 'mcp_token_create':
            require_pro($userId);
            if (!mcpTokenAvailable($pdo)) {
                send_json(['success' => false, 'error' => t('profile.apps.error_unavailable')]);
            }
            $rawTokenName = (string) ($_POST['name'] ?? '');
            $suspicious = detectSuspiciousPatterns($rawTokenName);
            if (!empty($suspicious)) {
                logMessage('WARNING', 'Suspicious access token name', ['patterns' => $suspicious, 'user_id' => $userId]);
                $flagPatterns = patternsWarrantingIpFlag($suspicious);
                if ($flagPatterns) {
                    flagMaliciousActivity(getVisitorIp(), 'Suspicious access token name: ' . implode(', ', $flagPatterns)); // nosemgrep: php.lang.security.injection.tainted-sql-string.tainted-sql-string
                }
                send_json(['success' => false, 'error' => t('profile.error.invalid_request')]);
            }
            // sanitizeString() trims but hands back an empty string for
            // whitespace, and an unlabelled token is one the user cannot
            // recognise in the list later, so require a real name.
            $tokenName = trim($rawTokenName) === '' ? null : sanitizeString($rawTokenName, 64, true);
            if ($tokenName === null) {
                send_json(['success' => false, 'error' => t('profile.apps.error_name_required')]);
            }
            $tokenScope = mcpTokenNormaliseScope($_POST['scopes'] ?? '');
            if ($tokenScope === null) {
                send_json(['success' => false, 'error' => t('profile.apps.error_access')]);
            }
            $tokenDays = mcpTokenNormaliseExpiryDays($_POST['expires_days'] ?? '');
            if ($tokenDays === null) {
                send_json(['success' => false, 'error' => t('profile.apps.error_expiry')]);
            }
            try {
                $created = mcpTokenCreate(
                    $pdo,
                    $userId,
                    $tokenName,
                    $tokenScope,
                    $tokenDays > 0 ? time() + $tokenDays * 86400 : null
                );
                if ($created === null) {
                    send_json([
                        'success' => false,
                        'error' => t('profile.apps.error_too_many', ['max' => MCP_TOKEN_MAX_PER_USER]),
                    ]);
                }
                // The id, never the token: the credential is answered to its
                // owner and is nowhere in the log or the database.
                logMessage('INFO', 'MCP access token created', ['user_id' => $userId, 'token_id' => $created['id'], 'scopes' => $created['scopes']]);
                send_json([
                    'success' => true,
                    'id' => $created['id'],
                    'token' => $created['token'],
                    'token_prefix' => $created['token_prefix'],
                    'name' => $created['name'],
                    'scopes' => $created['scopes'],
                    'expires_at' => $created['expires_at'],
                ]);
            } catch (Exception $e) {
                logMessage('ERROR', 'Failed creating MCP access token', ['error' => $e->getMessage(), 'user_id' => $userId]);
                send_json(['success' => false, 'error' => t('profile.apps.error_create')]);
            }
            break;

        case 'mcp_token_revoke':
            // Deliberately not Pro-gated: revoking is how a credential is taken
            // away, and that must keep working on a degraded account.
            if (!mcpTokenAvailable($pdo)) {
                send_json(['success' => false, 'error' => t('profile.apps.error_unavailable')]);
            }
            $tokenId = isset($_POST['id']) ? (int) $_POST['id'] : 0;
            try {
                if (!mcpTokenRevoke($pdo, $userId, $tokenId)) {
                    send_json(['success' => false, 'error' => t('profile.apps.error_not_found')]);
                }
                logMessage('INFO', 'MCP access token revoked', ['user_id' => $userId, 'token_id' => $tokenId]);
                send_json(['success' => true]);
            } catch (Exception $e) {
                logMessage('ERROR', 'Failed revoking MCP access token', ['error' => $e->getMessage(), 'user_id' => $userId]);
                send_json(['success' => false, 'error' => t('profile.apps.error_revoke')]);
            }
            break;

        case 'resend_pending_change':
            $pid = isset($_POST['id']) ? (int)$_POST['id'] : 0;
            if ($pid <= 0) {
                send_json(['success' => false, 'error' => t('profile.error.invalid_id')]);
            }
            try {
                $stmt = $pdo->prepare("SELECT id, user_id, action, data, used FROM pending_profile_changes WHERE id = ? LIMIT 1");
                $stmt->execute([$pid]);
                $pc = $stmt->fetch(PDO::FETCH_ASSOC);
                // An undo link belongs to the old address: never resent.
                if (!$pc || (int)$pc['user_id'] !== $userId || $pc['action'] === 'undo_update_email') {
                    send_json(['success' => false, 'error' => t('profile.error.pending_not_found')]);
                }
                if (profileRateLimited('pending_resend', $userId, 5)) {
                    send_json(['success' => false, 'rate_limited' => true, 'error' => t('profile.error.too_many_attempts')]);
                }
                if ((int)$pc['used'] === 1) {
                    send_json(['success' => false, 'error' => t('profile.error.pending_processed')]);
                }

                $token = bin2hex(random_bytes(24));
                $expires = date('Y-m-d H:i:s', strtotime('+2 hours'));
                $update = $pdo->prepare("UPDATE pending_profile_changes SET token = ?, expires_at = ? WHERE id = ?");
                $update->execute([pendingChangeStoredToken($pdo, $token), $expires, $pid]);

                $action = $pc['action'];
                $data = json_decode($pc['data'], true) ?: [];
                $locale = mailLocaleFor($pdo, $userId, $config['i18n'] ?? [], i18nLocale());
                $confirmUrl = mailUrl($config, 'pro_auth.php?confirm_profile_change=' . urlencode($token), $locale);
                $from = $_ENV['EMAIL_FROM'] ?? ('noreply@' . ($config['email']['domain'] ?? 'manjo.me'));
                $headers = [];
                $headers[] = 'From: Mail Shield <' . $from . '>';
                $headers[] = 'MIME-Version: 1.0';
                $headers[] = 'Content-Type: text/plain; charset=UTF-8';
                $headersStr = implode("\r\n", $headers);

                if ($action === 'update_email') {
                    $to = $data['new_email'] ?? '';
                    if (!$to) {
                        send_json(['success' => false, 'error' => t('profile.error.pending_email_missing')]);
                    }
                    // The resend uses the subject of the original mail.
                    $subject = mailEncodeSubject(t('mail.confirm_email.subject', [], $locale));
                    $message = t('mail.confirm_email_resend.body', ['link' => $confirmUrl], $locale);
                    @mail($to, $subject, $message, $headersStr);
                    send_json(['success' => true, 'message' => t('profile.message.resent_new_email')]);
                }

                if ($action === 'set_password') {
                    $to = $_SESSION['pro_user_email'] ?? '';
                    if (!$to) {
                        send_json(['success' => false, 'error' => t('profile.error.user_email_missing')]);
                    }
                    $subject = mailEncodeSubject(t('mail.confirm_password.subject', [], $locale));
                    $message = t('mail.confirm_password_resend.body', ['link' => $confirmUrl], $locale);
                    @mail($to, $subject, $message, $headersStr);
                    send_json(['success' => true, 'message' => t('profile.message.resent_your_email')]);
                }

                if ($action === 'delete_account') {
                    $to = $_SESSION['pro_user_email'] ?? '';
                    if (!$to) {
                        send_json(['success' => false, 'error' => t('profile.error.user_email_missing')]);
                    }
                    // The original mail's subject reads "Confirm account deletion", the resend's "Confirm your account deletion": two keys keep English byte-identical.
                    $subject = mailEncodeSubject(t('mail.confirm_delete_resend.subject', [], $locale));
                    $message = t('mail.confirm_delete_resend.body', ['link' => $confirmUrl], $locale);
                    $message = withSubscriptionNotice($pdo, $userId, $message, $locale);
                    @mail($to, $subject, $message, $headersStr);
                    send_json(['success' => true, 'message' => t('profile.message.resent_your_email')]);
                }

                send_json(['success' => false, 'error' => t('profile.error.pending_unsupported')]);
            } catch (Exception $e) {
                logMessage('ERROR', 'Failed resending pending profile confirmation', ['error' => $e->getMessage(), 'user_id' => $userId, 'pending_id' => $pid]);
                send_json(['success' => false, 'error' => t('profile.error.resend_failed')]);
            }
            break;

            case 'cancel_pending_change':
                $pid = isset($_POST['id']) ? (int)$_POST['id'] : 0;
                if ($pid <= 0) {
                    echo json_encode(['success' => false, 'error' => t('profile.error.invalid_id')]);
                    exit;
                }
                try {
                    $s = $pdo->prepare("SELECT id, user_id, used, action FROM pending_profile_changes WHERE id = ? LIMIT 1");
                    $s->execute([$pid]);
                    $p = $s->fetch(PDO::FETCH_ASSOC);
                    if (!$p || (int)$p['user_id'] !== $userId || $p['action'] === 'undo_update_email') {
                        echo json_encode(['success' => false, 'error' => t('profile.error.cancel_not_found')]);
                        exit;
                    }
                    if ((int)$p['used'] === 1) {
                        echo json_encode(['success' => false, 'error' => t('profile.error.cancel_processed')]);
                        exit;
                    }
                    $u = $pdo->prepare("UPDATE pending_profile_changes SET used = 1 WHERE id = ?");
                    $u->execute([$pid]);
                    logMessage('INFO', 'Pending profile change cancelled', ['user_id' => $userId, 'pending_id' => $pid]);
                    echo json_encode(['success' => true]);
                } catch (Exception $e) {
                    logMessage('ERROR', 'Failed cancelling pending change', ['error' => $e->getMessage(), 'user_id' => $userId]);
                    echo json_encode(['success' => false, 'error' => t('profile.error.cancel_failed')]);
                }
                break;

        case 'update_ttl':
            require_pro($userId);
            $ttl = (int)($_POST['ttl'] ?? 0);
            if ($ttl < 1 || $ttl > 7) {
                echo json_encode(['success' => false, 'error' => t('profile.error.ttl_range', ['min' => 1, 'max' => 7])]);
                exit;
            }
            $stmt = $pdo->prepare("UPDATE pro_users SET address_ttl_days = ? WHERE id = ?");
            $stmt->execute([$ttl, $userId]);
            logMessage('INFO', 'Pro user updated TTL', ['user_id' => $userId, 'ttl' => $ttl]);

            // If caller provided a current address, update its expires_at as well
            $address = trim($_POST['address'] ?? '');
            $updatedExpires = null;
            if ($address) {
                // Expect full address like unique@domain, extract local part
                $parts = explode('@', $address);
                if (count($parts) >= 1) {
                    $unique = $parts[0];
                    // Basic validation: allow common address characters
                    if (preg_match('/^[A-Za-z0-9._-]{1,128}$/', $unique)) {
                        try {
                            // Determine which column holds the local part: prefer unique_address, fallback to address
                            $col = 'unique_address';
                            $colStmt = $pdo->query("SHOW COLUMNS FROM temp_emails LIKE 'unique_address'");
                            if ($colStmt->rowCount() === 0) {
                                // Try 'address' column
                                $colStmt2 = $pdo->query("SHOW COLUMNS FROM temp_emails LIKE 'address'");
                                if ($colStmt2->rowCount() > 0) {
                                    $col = 'address';
                                }
                            }

                            // Update expires_at to created_at + ttl days. Only the caller's own
                            // Timed address takes the account lifetime; any other value
                            // matches no row and gets the same answer.
                            $uStmt = $pdo->prepare("UPDATE temp_emails SET expires_at = DATE_ADD(created_at, INTERVAL ? DAY) WHERE $col = ? AND pro_user_id = ? AND is_personal = 0");
                            $uStmt->execute([$ttl, $unique, $userId]);
                            if ($uStmt->rowCount() > 0) {
                                // Fetch the new expires_at to return to client
                                $s = $pdo->prepare("SELECT expires_at FROM temp_emails WHERE $col = ? AND pro_user_id = ? AND is_personal = 0 LIMIT 1");
                                $s->execute([$unique, $userId]);
                                $r = $s->fetch(PDO::FETCH_ASSOC);
                                if ($r && isset($r['expires_at'])) {
                                    $updatedExpires = $r['expires_at'];
                                    logMessage('INFO', 'Updated address expires_at for pro user', ['user_id' => $userId, 'address' => $unique, 'expires_at' => $updatedExpires]);
                                }
                            }
                        } catch (Exception $e) {
                            logMessage('ERROR', 'Failed updating temp_emails expires_at', ['error' => $e->getMessage(), 'address' => $unique]);
                        }
                    }
                }
            }
            $response = ['success' => true, 'ttl_days' => $ttl];
            if ($updatedExpires) {
                $response['expires_at'] = $updatedExpires;
            }
            echo json_encode($response); // nosemgrep: php.lang.security.injection.echoed-request.echoed-request
            break;

        // Retention holds (#369 step 4/5). Status is a pure read and stays
        // reachable without Pro, so a degraded account can still see the state
        // of a hold it started while it was Pro. Starting needs Pro; ending is
        // always allowed, because ending is how the account gets out of a hold
        // — the same split mcp_access_tokens' revoke keeps.
        case 'retention_hold_status':
            send_json(['success' => true, 'status' => proProfileRetentionStatus($userId)]);
            break;

        case 'retention_hold_start':
            require_pro($userId);
            $started = retentionHoldStart($pdo, $userId);
            if (!$started['ok']) {
                send_json(['success' => false, 'error' => i18nServiceError($started, (string) $started['error'])]);
            }
            send_json([
                'success' => true,
                'status' => proProfileRetentionStatus($userId),
                'extended' => $started['extended'],
            ]);
            break;

        case 'retention_hold_end':
            $ended = retentionHoldEnd($pdo, $userId);
            if (!$ended['ok']) {
                send_json(['success' => false, 'error' => i18nServiceError($ended, (string) $ended['error'])]);
            }
            send_json(['success' => true, 'status' => proProfileRetentionStatus($userId)]);
            break;

        // The account's interface language (epic #428, step 4/8). Not Pro-gated:
        // the language belongs to the account, not to the plan. '' means "follow
        // my browser" and is stored as NULL; anything else must be a language
        // that is switched on (LOCALES_ENABLED). This is the only place 'en' is
        // ever stored. Fail-open on a database without the column: nothing is
        // written and the answer says so.
        case 'set_locale':
            if (!requireSameOriginRequest()) {
                logMessage('WARNING', 'Rejected cross-origin set_locale request', ['user_id' => $userId]);
                send_json(['success' => false, 'error' => t('profile.error.invalid_origin')]);
            }
            if (!tableHasColumn('pro_users', 'locale')) {
                send_json(['success' => false, 'error' => t('profile.error.locale_unavailable')]);
            }
            $rawLocale = $_POST['locale'] ?? '';
            $enabledLocales = $config['i18n']['enabled'] ?? [i18nDefaultLocale()];
            if (!is_string($rawLocale)
                || ($rawLocale !== '' && (!in_array($rawLocale, (array) $enabledLocales, true) || !isset(i18nSupportedLocales()[$rawLocale])))) {
                send_json(['success' => false, 'error' => t('profile.error.invalid_locale')]);
            }
            $storedLocale = $rawLocale === '' ? null : $rawLocale;
            try {
                $pdo->prepare("UPDATE pro_users SET locale = ? WHERE id = ?")->execute([$storedLocale, $userId]);
            } catch (Exception $e) {
                logMessage('ERROR', 'Failed storing the account language', ['user_id' => $userId, 'error' => $e->getMessage()]);
                send_json(['success' => false, 'error' => t('profile.error.locale_failed')]);
            }
            logMessage('INFO', 'Account language changed', ['user_id' => $userId, 'locale' => $storedLocale]);
            send_json(['success' => true, 'locale' => $storedLocale]);
            break;

        case 'webhooks_list':
            try {
                // The routing columns only exist once migrate_webhook_addresses.php
                // has run, so they are selected conditionally rather than assumed.
                $routing = proWebhookRoutingAvailable();
                $routingCol = $routing ? ', include_temporary' : '';
                $s = $pdo->prepare("SELECT id, name, url, kind, config, secret, filter_mode, created_at{$routingCol} FROM pro_webhooks WHERE user_id = ? ORDER BY id DESC");
                $s->execute([$userId]);
                $rows = $s->fetchAll(PDO::FETCH_ASSOC);

                // Every hook's address links in one extra query (#251 step 4),
                // not one query per hook. The JOINs re-check the ownership the
                // link table cannot: only links pointing at one of this user's
                // own personal addresses are ever returned, so a stale row or a
                // hand-written one cannot surface someone else's address id.
                $linksByHook = [];
                if ($routing) {
                    $ls = $pdo->prepare("SELECT l.webhook_id, l.temp_email_id FROM pro_webhook_addresses l
                        JOIN pro_webhooks w ON w.id = l.webhook_id
                        JOIN temp_emails t ON t.id = l.temp_email_id AND t.pro_user_id = w.user_id AND t.is_personal = 1
                        WHERE w.user_id = ?");
                    $ls->execute([$userId]);
                    foreach ($ls->fetchAll(PDO::FETCH_NUM) as $link) {
                        $linksByHook[(int)$link[0]][] = (int)$link[1];
                    }
                }

                // Decode config JSON for response
                foreach ($rows as &$r) {
                    $r['config'] = $r['config'] ? json_decode($r['config'], true) : null;
                    // Credentials are shown masked (last four characters), never
                    // readable: they cannot be read back out of the page.
                    if (is_array($r['config'])) {
                        $r['config'] = webhookConfigMask($r['config'], (string) ($r['kind'] ?? 'generic'));
                    }
                    unset($r['secret']); // Do not expose secret in list
                    // Absent (pre-migration) reads as off / unlinked.
                    $r['include_temporary'] = $routing && (int)($r['include_temporary'] ?? 0) === 1;
                    $addressIds = $linksByHook[(int)$r['id']] ?? [];
                    sort($addressIds);
                    $r['address_ids'] = $addressIds;
                }
                echo json_encode(['success' => true, 'routing_available' => $routing, 'webhooks' => $rows]);
            } catch (Exception $e) {
                logMessage('ERROR', 'Failed listing webhooks', ['user_id' => $userId, 'error' => $e->getMessage()]);
                echo json_encode(['success' => false, 'error' => t('profile.webhooks.error_list')]);
            }
            break;

        // Replace one hook's whole address set in a single call (#251 step 4):
        // the UI sends what should be linked, not a diff. Also carries the
        // hook's include_temporary switch, because the Temporary addresses
        // control is a property of the same routing decision.
        case 'webhook_set_addresses':
            if (!requireSameOriginRequest()) {
                logMessage('WARNING', 'Rejected cross-origin webhook address change', ['user_id' => $userId]);
                send_json(['success' => false, 'error' => t('profile.error.invalid_origin')]);
            }
            require_pro($userId);
            if (!proWebhookRoutingAvailable()) {
                send_json(['success' => false, 'error' => t('profile.webhooks.error_routing_unavailable')]);
            }
            $wid = isset($_POST['id']) ? (int)$_POST['id'] : 0;
            if ($wid <= 0) {
                send_json(['success' => false, 'error' => t('profile.error.invalid_id')]);
            }
            // address_ids is optional and an empty list is meaningful: it is how
            // a hook is emptied. Present but not an array is a malformed request
            // rather than an empty set.
            $addressIds = [];
            if (array_key_exists('address_ids', $_POST)) {
                if (!is_array($_POST['address_ids'])) {
                    send_json(['success' => false, 'error' => t('profile.error.invalid_request')]);
                }
                foreach ($_POST['address_ids'] as $rawId) {
                    // Non-scalars are dropped rather than cast: (int)[] is 1, so
                    // casting blindly would turn junk into a plausible id.
                    if (!is_scalar($rawId)) {
                        continue;
                    }
                    $candidate = (int)$rawId;
                    if ($candidate > 0) {
                        $addressIds[$candidate] = $candidate;
                    }
                }
                $addressIds = array_values($addressIds);
                if (count($addressIds) > 50) {
                    send_json(['success' => false, 'error' => t('profile.webhooks.error_too_many')]);
                }
            }
            $includeTemporary = (($_POST['include_temporary'] ?? '') === '1');
            try {
                // Ensure ownership of the hook before anything is written.
                $s = $pdo->prepare("SELECT user_id FROM pro_webhooks WHERE id = ? LIMIT 1");
                $s->execute([$wid]);
                $row = $s->fetch(PDO::FETCH_ASSOC);
                if (!$row || (int)$row['user_id'] !== $userId) {
                    send_json(['success' => false, 'error' => t('profile.webhooks.error_not_found')]);
                }

                // Every id must be one of this user's own personal addresses.
                // One query, placeholders built from the count and the values
                // bound — never interpolated.
                if ($addressIds !== []) {
                    // Only the *count* of the ids reaches the SQL: the
                    // placeholder string is ('?' x N), reduced to '?' and ','
                    // by the preg_replace, and every id is bound separately.
                    // Same construct, and same suppression, as index.php's
                    // multi-address lookup.
                    $placeholders = implode(',', array_fill(0, count($addressIds), '?'));
                    $safePlaceholders = preg_replace('/[^?,]/', '', $placeholders);
                    // nosemgrep: php.lang.security.injection.tainted-sql-string.tainted-sql-string
                    $sql = "SELECT id FROM temp_emails WHERE pro_user_id = ? AND is_personal = 1 AND id IN ($safePlaceholders)";
                    // nosemgrep: php.lang.security.injection.tainted-callable.tainted-callable
                    $v = $pdo->prepare($sql);
                    $v->execute(array_merge([$userId], $addressIds));
                    $owned = array_map('intval', $v->fetchAll(PDO::FETCH_COLUMN));
                    if (count($owned) !== count($addressIds)) {
                        // All or nothing: a partially applied set would be a
                        // routing state the caller never asked for.
                        send_json(['success' => false, 'error' => t('profile.automation.error_address_not_found')]);
                    }
                }

                $pdo->beginTransaction();
                try {
                    $d = $pdo->prepare("DELETE FROM pro_webhook_addresses WHERE webhook_id = ?");
                    $d->execute([$wid]);
                    if ($addressIds !== []) {
                        $ins = $pdo->prepare("INSERT INTO pro_webhook_addresses (webhook_id, temp_email_id) VALUES (?, ?)");
                        foreach ($addressIds as $addressId) {
                            $ins->execute([$wid, $addressId]);
                        }
                    }
                    $u = $pdo->prepare("UPDATE pro_webhooks SET include_temporary = ? WHERE id = ? AND user_id = ?");
                    $u->execute([$includeTemporary ? 1 : 0, $wid, $userId]);
                    $pdo->commit();
                } catch (Exception $e) {
                    if ($pdo->inTransaction()) $pdo->rollBack();
                    throw $e;
                }
                sort($addressIds);
                logMessage('INFO', 'Webhook address routing updated', ['user_id' => $userId, 'webhook_id' => $wid, 'count' => count($addressIds)]);
                send_json(['success' => true, 'id' => $wid, 'address_ids' => $addressIds, 'include_temporary' => $includeTemporary]);
            } catch (Exception $e) {
                logMessage('ERROR', 'Failed updating webhook addresses', ['user_id' => $userId, 'webhook_id' => $wid, 'error' => $e->getMessage()]);
                send_json(['success' => false, 'error' => t('profile.webhooks.error_update_addresses')]);
            }
            break;

        // Since #315 the token is stored as feed_token_hash/feed_token_enc
        // (see feed_token.php), not as plaintext, and every write here clears
        // the old feed_token column. Guarded by feedTokenColumnsExist() so a
        // deploy that lands before migrate_feed_token_encryption.php has run
        // still works exactly as before, on the plaintext column - the
        // migration then backfills the hash/enc pair for whatever a caller
        // minted in the meantime.
        case 'feed_get_token':
            require_pro($userId);
            try {
                if (feedTokenColumnsExist('pro_users')) {
                    $s = $pdo->prepare("SELECT feed_token_hash, feed_token_enc FROM pro_users WHERE id = ? LIMIT 1");
                    $s->execute([$userId]);
                    $r = $s->fetch(PDO::FETCH_ASSOC);
                    if (empty($r['feed_token_hash'])) {
                        $pair = feedTokenNewPair();
                        if ($pair === null) {
                            feedTokenLogError('Could not create feed token: WEBHOOKS_KEY missing or encryption failed', ['user_id' => $userId]);
                            send_json(['success' => false, 'error' => t('profile.feeds.error_unavailable')]);
                        }
                        $u = $pdo->prepare("UPDATE pro_users SET feed_token_hash = ?, feed_token_enc = ?, feed_token = NULL WHERE id = ?");
                        $u->execute([$pair['feed_token_hash'], $pair['feed_token_enc'], $userId]);
                        logMessage('INFO', 'Generated new feed token for pro user', ['user_id' => $userId]);
                        send_json(['success' => true, 'token' => $pair['token']]);
                    }
                    $token = feedTokenOpen($r['feed_token_enc'] ?? null);
                    if ($token === null) {
                        feedTokenLogError('Could not decrypt feed token', ['user_id' => $userId]);
                        send_json(['success' => false, 'error' => t('profile.feeds.error_retrieve_regenerate')]);
                    }
                    send_json(['success' => true, 'token' => $token]);
                }

                $s = $pdo->prepare("SELECT feed_token FROM pro_users WHERE id = ? LIMIT 1");
                $s->execute([$userId]);
                $r = $s->fetch(PDO::FETCH_ASSOC);
                $token = $r['feed_token'] ?? null;
                if (empty($token)) {
                    // Generate a new token and persist
                    $token = bin2hex(random_bytes(32));
                    $u = $pdo->prepare("UPDATE pro_users SET feed_token = ? WHERE id = ?");
                    $u->execute([$token, $userId]);
                    logMessage('INFO', 'Generated new feed token for pro user', ['user_id' => $userId]);
                }
                send_json(['success' => true, 'token' => $token]);
            } catch (Exception $e) {
                logMessage('ERROR', 'Failed fetching/creating feed token', ['user_id' => $userId, 'error' => $e->getMessage()]);
                send_json(['success' => false, 'error' => t('profile.feeds.error_retrieve')]);
            }
            break;

        case 'feed_regenerate':
            require_pro($userId);
            try {
                if (feedTokenColumnsExist('pro_users')) {
                    $pair = feedTokenNewPair();
                    if ($pair === null) {
                        feedTokenLogError('Could not regenerate feed token: WEBHOOKS_KEY missing or encryption failed', ['user_id' => $userId]);
                        send_json(['success' => false, 'error' => t('profile.feeds.error_unavailable')]);
                    }
                    $u = $pdo->prepare("UPDATE pro_users SET feed_token_hash = ?, feed_token_enc = ?, feed_token = NULL WHERE id = ?");
                    $u->execute([$pair['feed_token_hash'], $pair['feed_token_enc'], $userId]);
                    logMessage('INFO', 'Regenerated feed token for pro user', ['user_id' => $userId]);
                    send_json(['success' => true, 'token' => $pair['token']]);
                }

                $new = bin2hex(random_bytes(32));
                $u = $pdo->prepare("UPDATE pro_users SET feed_token = ? WHERE id = ?");
                $u->execute([$new, $userId]);
                logMessage('INFO', 'Regenerated feed token for pro user', ['user_id' => $userId]);
                send_json(['success' => true, 'token' => $new]);
            } catch (Exception $e) {
                logMessage('ERROR', 'Failed regenerating feed token', ['user_id' => $userId, 'error' => $e->getMessage()]);
                send_json(['success' => false, 'error' => t('profile.feeds.error_regenerate')]);
            }
            break;

        // Per-address feeds (#160). Pro-only, exactly like the account-wide
        // feed above, and only ever for personal addresses: an id is looked up
        // with ownership AND is_personal = 1 in the same query, so another
        // user's address or a temporary one is rejected without a token being
        // minted. Mirrors index.php's delete_personal lookup.
        case 'address_feed_get_token':
            require_pro($userId);
            try {
                $addressId = (int)($_POST['id'] ?? 0);
                if (!$addressId) {
                    send_json(['success' => false, 'error' => t('profile.automation.error_invalid_address')]);
                }

                if (feedTokenColumnsExist('temp_emails')) {
                    $s = $pdo->prepare("SELECT feed_token_hash, feed_token_enc FROM temp_emails WHERE id = ? AND pro_user_id = ? AND is_personal = 1 LIMIT 1");
                    $s->execute([$addressId, $userId]);
                    $row = $s->fetch(PDO::FETCH_ASSOC);
                    if (!$row) {
                        send_json(['success' => false, 'error' => t('profile.automation.error_address_not_found')]);
                    }
                    if (empty($row['feed_token_hash'])) {
                        $pair = feedTokenNewPair();
                        if ($pair === null) {
                            feedTokenLogError('Could not create per-address feed token: WEBHOOKS_KEY missing or encryption failed', ['user_id' => $userId, 'address_id' => $addressId]);
                            send_json(['success' => false, 'error' => t('profile.feeds.error_unavailable')]);
                        }
                        $u = $pdo->prepare("UPDATE temp_emails SET feed_token_hash = ?, feed_token_enc = ?, feed_token = NULL WHERE id = ? AND pro_user_id = ? AND is_personal = 1");
                        $u->execute([$pair['feed_token_hash'], $pair['feed_token_enc'], $addressId, $userId]);
                        logMessage('INFO', 'Generated new per-address feed token', ['user_id' => $userId, 'address_id' => $addressId]);
                        send_json(['success' => true, 'token' => $pair['token']]);
                    }
                    $token = feedTokenOpen($row['feed_token_enc'] ?? null);
                    if ($token === null) {
                        feedTokenLogError('Could not decrypt per-address feed token', ['user_id' => $userId, 'address_id' => $addressId]);
                        send_json(['success' => false, 'error' => t('profile.feeds.error_retrieve_regenerate')]);
                    }
                    send_json(['success' => true, 'token' => $token]);
                }

                if (!tableHasColumn('temp_emails', 'feed_token')) {
                    // Migration not run: no per-address feeds exist yet.
                    send_json(['success' => false, 'error' => t('profile.feeds.error_retrieve')]);
                }
                $s = $pdo->prepare("SELECT feed_token FROM temp_emails WHERE id = ? AND pro_user_id = ? AND is_personal = 1 LIMIT 1");
                $s->execute([$addressId, $userId]);
                $row = $s->fetch(PDO::FETCH_ASSOC);
                if (!$row) {
                    send_json(['success' => false, 'error' => t('profile.automation.error_address_not_found')]);
                }
                $token = $row['feed_token'] ?? null;
                if (empty($token)) {
                    // Generate a new token and persist
                    $token = bin2hex(random_bytes(32));
                    $u = $pdo->prepare("UPDATE temp_emails SET feed_token = ? WHERE id = ? AND pro_user_id = ? AND is_personal = 1");
                    $u->execute([$token, $addressId, $userId]);
                    logMessage('INFO', 'Generated new per-address feed token', ['user_id' => $userId, 'address_id' => $addressId]);
                }
                send_json(['success' => true, 'token' => $token]);
            } catch (Exception $e) {
                logMessage('ERROR', 'Failed fetching/creating per-address feed token', ['user_id' => $userId, 'error' => $e->getMessage()]);
                send_json(['success' => false, 'error' => t('profile.feeds.error_retrieve')]);
            }
            break;

        case 'address_feed_regenerate':
            require_pro($userId);
            try {
                $addressId = (int)($_POST['id'] ?? 0);
                if (!$addressId) {
                    send_json(['success' => false, 'error' => t('profile.automation.error_invalid_address')]);
                }

                if (feedTokenColumnsExist('temp_emails')) {
                    $s = $pdo->prepare("SELECT id FROM temp_emails WHERE id = ? AND pro_user_id = ? AND is_personal = 1 LIMIT 1");
                    $s->execute([$addressId, $userId]);
                    if (!$s->fetch(PDO::FETCH_ASSOC)) {
                        send_json(['success' => false, 'error' => t('profile.automation.error_address_not_found')]);
                    }
                    $pair = feedTokenNewPair();
                    if ($pair === null) {
                        feedTokenLogError('Could not regenerate per-address feed token: WEBHOOKS_KEY missing or encryption failed', ['user_id' => $userId, 'address_id' => $addressId]);
                        send_json(['success' => false, 'error' => t('profile.feeds.error_unavailable')]);
                    }
                    $u = $pdo->prepare("UPDATE temp_emails SET feed_token_hash = ?, feed_token_enc = ?, feed_token = NULL WHERE id = ? AND pro_user_id = ? AND is_personal = 1");
                    $u->execute([$pair['feed_token_hash'], $pair['feed_token_enc'], $addressId, $userId]);
                    logMessage('INFO', 'Regenerated per-address feed token', ['user_id' => $userId, 'address_id' => $addressId]);
                    send_json(['success' => true, 'token' => $pair['token']]);
                }

                if (!tableHasColumn('temp_emails', 'feed_token')) {
                    send_json(['success' => false, 'error' => t('profile.feeds.error_regenerate')]);
                }
                $s = $pdo->prepare("SELECT id FROM temp_emails WHERE id = ? AND pro_user_id = ? AND is_personal = 1 LIMIT 1");
                $s->execute([$addressId, $userId]);
                if (!$s->fetch(PDO::FETCH_ASSOC)) {
                    send_json(['success' => false, 'error' => t('profile.automation.error_address_not_found')]);
                }
                $new = bin2hex(random_bytes(32));
                $u = $pdo->prepare("UPDATE temp_emails SET feed_token = ? WHERE id = ? AND pro_user_id = ? AND is_personal = 1");
                $u->execute([$new, $addressId, $userId]);
                logMessage('INFO', 'Regenerated per-address feed token', ['user_id' => $userId, 'address_id' => $addressId]);
                send_json(['success' => true, 'token' => $new]);
            } catch (Exception $e) {
                logMessage('ERROR', 'Failed regenerating per-address feed token', ['user_id' => $userId, 'error' => $e->getMessage()]);
                send_json(['success' => false, 'error' => t('profile.feeds.error_regenerate')]);
            }
            break;

        case 'address_feed_disable':
            require_pro($userId);
            try {
                if (!tableHasColumn('temp_emails', 'feed_token') && !feedTokenColumnsExist('temp_emails')) {
                    send_json(['success' => false, 'error' => t('profile.feeds.error_disable')]);
                }
                $addressId = (int)($_POST['id'] ?? 0);
                if (!$addressId) {
                    send_json(['success' => false, 'error' => t('profile.automation.error_invalid_address')]);
                }
                $s = $pdo->prepare("SELECT id FROM temp_emails WHERE id = ? AND pro_user_id = ? AND is_personal = 1 LIMIT 1");
                $s->execute([$addressId, $userId]);
                if (!$s->fetch(PDO::FETCH_ASSOC)) {
                    send_json(['success' => false, 'error' => t('profile.automation.error_address_not_found')]);
                }
                // Clears all three columns, whichever exist, so no credential
                // (plaintext or ciphertext) survives a disable.
                $hashEncClause = feedTokenColumnsExist('temp_emails') ? ", feed_token_hash = NULL, feed_token_enc = NULL" : "";
                $u = $pdo->prepare("UPDATE temp_emails SET feed_token = NULL{$hashEncClause} WHERE id = ? AND pro_user_id = ? AND is_personal = 1");
                $u->execute([$addressId, $userId]);
                logMessage('INFO', 'Disabled per-address feed', ['user_id' => $userId, 'address_id' => $addressId]);
                send_json(['success' => true]);
            } catch (Exception $e) {
                logMessage('ERROR', 'Failed disabling per-address feed', ['user_id' => $userId, 'error' => $e->getMessage()]);
                send_json(['success' => false, 'error' => t('profile.feeds.error_disable')]);
            }
            break;

        // Per-address hook pause (#251 step 4). Same shape as the per-address
        // feed actions above: a preference on the address, never a credential,
        // and ownership resolved with id + pro_user_id + is_personal = 1 in one
        // query — another user's address and a temporary one are both simply
        // "not found". Pausing keeps the address' links; it only silences them
        // (see ImapProcessor::hooksForDestination()).
        case 'address_hooks_pause':
        case 'address_hooks_resume':
            if (!requireSameOriginRequest()) {
                logMessage('WARNING', 'Rejected cross-origin per-address hook change', ['user_id' => $userId]);
                send_json(['success' => false, 'error' => t('profile.error.invalid_origin')]);
            }
            require_pro($userId);
            $pause = ($action === 'address_hooks_pause');
            try {
                if (!tableHasColumn('temp_emails', 'hooks_paused')) {
                    send_json(['success' => false, 'error' => t('profile.automation.error_hooks_update')]);
                }
                $addressId = (int)($_POST['id'] ?? 0);
                if (!$addressId) {
                    send_json(['success' => false, 'error' => t('profile.automation.error_invalid_address')]);
                }
                $s = $pdo->prepare("SELECT id FROM temp_emails WHERE id = ? AND pro_user_id = ? AND is_personal = 1 LIMIT 1");
                $s->execute([$addressId, $userId]);
                if (!$s->fetch(PDO::FETCH_ASSOC)) {
                    send_json(['success' => false, 'error' => t('profile.automation.error_address_not_found')]);
                }
                $u = $pdo->prepare("UPDATE temp_emails SET hooks_paused = ? WHERE id = ? AND pro_user_id = ? AND is_personal = 1");
                $u->execute([$pause ? 1 : 0, $addressId, $userId]);
                logMessage('INFO', $pause ? 'Paused hooks for address' : 'Resumed hooks for address', ['user_id' => $userId, 'address_id' => $addressId]);
                send_json(['success' => true, 'hooks_paused' => $pause]);
            } catch (Exception $e) {
                logMessage('ERROR', 'Failed updating per-address hook state', ['user_id' => $userId, 'error' => $e->getMessage()]);
                send_json(['success' => false, 'error' => t('profile.automation.error_hooks_update')]);
            }
            break;

        case 'webhook_create':
            require_pro($userId);
            // Expects: name, url, kind (generic|pushover), config (JSON), secret (optional)
            $rawName = $_POST['name'] ?? '';
            $rawUrl = $_POST['url'] ?? '';
            $rawKind = $_POST['kind'] ?? 'generic';
            $rawHookConfig = $_POST['config'] ?? null;
            $rawSecret = $_POST['secret'] ?? '';

            // Detect suspicious patterns in all inputs
            // The secret is left out: it is only ever used as an HMAC key and
            // never rendered, and a long random secret trips base64_payload.
            foreach ([$rawName, $rawUrl] as $input) {
                $suspicious = detectSuspiciousPatterns((string)$input);
                if (!empty($suspicious)) {
                    logMessage('WARNING', 'Suspicious webhook input', ['patterns' => $suspicious, 'user_id' => $userId]);
                    // Flagga IP för blockering - never on base64_payload
                    // alone: a long webhook secret or URL matches it.
                    $flagPatterns = patternsWarrantingIpFlag($suspicious);
                    if ($flagPatterns) {
                        flagMaliciousActivity(getVisitorIp(), 'Suspicious webhook input: ' . implode(', ', $flagPatterns)); // nosemgrep: php.lang.security.injection.tainted-sql-string.tainted-sql-string
                    }
                    send_json(['success' => false, 'error' => t('profile.error.invalid_request')]);
                }
            }

            // Sanitize name: strip HTML, null bytes, limit to 100 chars
            $name = sanitizeString($rawName, 100, true);
            $url = sanitizeString($rawUrl, 2048, true);
            $kind = sanitizeAlphanumeric($rawKind, 20) ?: 'generic';
            // 100 characters at most: encrypted, that still fits
            // pro_webhooks.secret (VARCHAR(191)); 256 did not. Refused, not cut.
            if (strlen((string) $rawSecret) > 100) {
                send_json(['success' => false, 'error' => t('profile.webhooks.error_secret_long', ['max' => 100])]);
            }
            $secret = sanitizeString($rawSecret, 100, true) ?? '';

            if (empty($url)) {
                send_json(['success' => false, 'error' => t('profile.webhooks.error_url_required')]);
            }
            // Validate URL format and require https for security
            if (!filter_var($url, FILTER_VALIDATE_URL)) {
                send_json(['success' => false, 'error' => t('profile.webhooks.error_url_format')]);
            }
            if (strlen($url) > 2048) {
                send_json(['success' => false, 'error' => t('profile.webhooks.error_url_long', ['max' => 2048])]);
            }
            // Only allow https URLs that resolve to a public (non-internal) address.
            // Webhooks are meant for third-party external services, so unlike some
            // other integrations in this app there's no legitimate case for allowing
            // localhost/private-network targets here.
            $parsedUrl = parse_url($url);
            $scheme = $parsedUrl['scheme'] ?? '';
            if ($scheme !== 'https') {
                send_json(['success' => false, 'error' => t('profile.webhooks.error_https_only')]);
            }
            if (resolveUrlToPublicTarget($url) === null) {
                send_json(['success' => false, 'error' => t('profile.webhooks.error_not_public')]);
            }
            if (!in_array($kind, ['generic', 'pushover'])) {
                send_json(['success' => false, 'error' => t('profile.webhooks.error_kind')]);
            }

            // Validate config JSON
            $configArr = null;
            if ($rawHookConfig) {
                // Limit config size to prevent abuse
                if (is_string($rawHookConfig) && strlen($rawHookConfig) > 4096) {
                    send_json(['success' => false, 'error' => t('profile.webhooks.error_config_large', ['max' => '4KB'])]);
                }
                if (is_string($rawHookConfig)) {
                    $configArr = json_decode($rawHookConfig, true, 10); // max depth 10
                } else {
                    $configArr = $rawHookConfig;
                }
                if ($configArr === null && $rawHookConfig) {
                    send_json(['success' => false, 'error' => t('profile.webhooks.error_config_json')]);
                }
                // Its keys are sent as fields (Pushover) or merged into the body
                // (generic), so it has to be a JSON object, not a list or scalar.
                if (!is_array($configArr) || ($configArr !== [] && array_keys($configArr) === range(0, count($configArr) - 1))) {
                    send_json(['success' => false, 'error' => t('profile.webhooks.error_config_object')]);
                }
                // Custom headers (generic hooks) are checked here so a bad one is
                // refused now, not on every delivery.
                if ($kind === 'generic') {
                    try {
                        ImapProcessor::webhookHeaders($configArr);
                    } catch (InvalidArgumentException $e) {
                        send_json(['success' => false, 'error' => $e->getMessage()]);
                    }
                }
            }

            // Pushover must include token and user
            if ($kind === 'pushover') {
                if (empty($configArr['token']) || empty($configArr['user'])) {
                    send_json(['success' => false, 'error' => t('profile.webhooks.error_pushover_config')]);
                }
            }

            try {
                // Encrypt secret if provided
                $storedSecret = null;
                if ($secret !== '') {
                    $storedSecret = webhookSecretEncrypt($secret);
                    if ($storedSecret === null) {
                        // No WEBHOOKS_KEY: refuse rather than store it readable.
                        logMessage('ERROR', 'Webhook secret could not be encrypted (WEBHOOKS_KEY missing?)', ['user_id' => $userId]);
                        send_json(['success' => false, 'error' => t('profile.webhooks.error_secrets_unavailable')]);
                    }
                }
                // Credentials in the config (Pushover's token and user key)
                // are stored encrypted; the plaintext $configArr is kept for
                // the test send below. Fail closed, as for the secret.
                $storedConfig = $configArr;
                if (is_array($configArr)) {
                    $storedConfig = webhookConfigSeal($configArr, $kind);
                    if ($storedConfig === null) {
                        logMessage('ERROR', 'Webhook credentials could not be encrypted (WEBHOOKS_KEY missing?)', ['user_id' => $userId]);
                        send_json(['success' => false, 'error' => t('profile.webhooks.error_credentials_unavailable')]);
                    }
                }
                $ins = $pdo->prepare("INSERT INTO pro_webhooks (user_id, name, url, kind, config, secret) VALUES (?, ?, ?, ?, ?, ?)");
                $ins->execute([$userId, $name ?: null, $url, $kind, $storedConfig ? json_encode($storedConfig) : null, $storedSecret]);
                $id = (int)$pdo->lastInsertId();
                logMessage('INFO', 'Webhook created', ['user_id' => $userId, 'webhook_id' => $id]);
                // Attempt an immediate test delivery so the user can verify the webhook
                try {
                    $payload = [
                        'type' => 'test',
                        'message' => 'This is a test delivery for your newly created webhook.',
                        'webhook_id' => $id,
                        'created_at' => date('Y-m-d H:i:s')
                    ];

                    // If pushover, send using pushover API
                    $httpCode = 0;
                    $respBody = null;
                    if ($kind === 'pushover') {
                        $token = $configArr['token'] ?? null;
                        $userKey = $configArr['user'] ?? null;
                        if (!empty($token) && !empty($userKey)) {
                            // Same fields as a real delivery, so the test proves the config.
                            $post = ImapProcessor::pushoverPostFields($configArr, $payload['message'], 'Mail Shield Test');
                            if (function_exists('curl_init')) {
                                $ch = curl_init('https://api.pushover.net/1/messages.json');
                                curl_setopt($ch, CURLOPT_POST, 1);
                                curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($post));
                                curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
                                curl_setopt($ch, CURLOPT_TIMEOUT, 10);
                                curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type: application/x-www-form-urlencoded']);
                                $respBody = curl_exec($ch);
                                $err = curl_error($ch);
                                $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE) ?: 0;
                                curl_close($ch);
                                if ($respBody === false) {
                                    $respBody = $err ?: '';
                                }
                            } else {
                                $ch = curl_init('https://api.pushover.net/1/messages.json');
                                curl_setopt($ch, CURLOPT_POST, 1);
                                curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($post));
                                curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
                                curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type: application/x-www-form-urlencoded']);
                                curl_setopt($ch, CURLOPT_TIMEOUT, 5);
                                curl_setopt($ch, CURLOPT_FOLLOWLOCATION, false);
                                $resp = curl_exec($ch);
                                $err = curl_error($ch);
                                $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE) ?: 0;
                                curl_close($ch);
                                $respBody = $resp === false ? ($err ?: 'curl_exec failed') : $resp;
                            }
                        }
                    } else {
                        // Generic JSON POST, config merged in as on a real delivery
                        $payloadJson = json_encode(ImapProcessor::genericWebhookBody($configArr ?? [], $payload), JSON_UNESCAPED_UNICODE);
                        $signature = null;
                        if (!empty($storedSecret)) {
                            $secretPlain = webhookSecretDecrypt($storedSecret);
                            if (!empty($secretPlain)) {
                                $signature = 'sha256=' . hash_hmac('sha256', $payloadJson, $secretPlain);
                            }
                        }
                        // Already validated above, so this does not throw.
                        $headers = ImapProcessor::webhookHeaders($configArr ?? [], $signature);
                        // Re-resolve right before dispatch (not just at validation time above) and
                        // pin the connection to the validated IP, so a DNS change between
                        // validation and connect time can't redirect the request internally.
                        $dispatchTarget = resolveUrlToPublicTarget($url);
                        if ($dispatchTarget === null) {
                            $respBody = 'Target host could not be resolved to a permitted address';
                            $httpCode = 0;
                        } elseif (function_exists('curl_init')) {
                            $ch = curl_init($url);
                            curl_setopt($ch, CURLOPT_POST, 1);
                            curl_setopt($ch, CURLOPT_POSTFIELDS, $payloadJson);
                            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
                            curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
                            curl_setopt($ch, CURLOPT_TIMEOUT, 5);
                            curl_setopt($ch, CURLOPT_FOLLOWLOCATION, false);
                            curl_setopt($ch, CURLOPT_RESOLVE, outboundResolveList($dispatchTarget));
                            $respBody = outboundCurlExec($ch);
                            $err = curl_error($ch);
                            $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE) ?: 0;
                            curl_close($ch);
                            if ($respBody === false) $respBody = $err ?: '';
                        } else {
                            $respBody = 'cURL extension not available';
                            $httpCode = 0;
                        }
                    }

                    // Record delivery attempt
                    try {
                        $dstmt = $pdo->prepare("INSERT INTO pro_webhook_deliveries (webhook_id, user_id, payload, attempts, status, last_error, response_body, response_code, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, NOW(), NOW())");
                        $status = ($httpCode >= 200 && $httpCode < 300) ? 'succeeded' : 'failed';
                        // What the delivery list shows under a failed row, as the worker writes it.
                        $lastError = $status === 'failed' ? 'HTTP ' . (int) $httpCode : null;
                        $dstmt->execute([$id, $userId, json_encode($payload, JSON_UNESCAPED_UNICODE), 1, $status, $lastError, $respBody, $httpCode]);
                    } catch (Exception $e) {
                        logMessage('WARNING', 'Failed recording webhook test delivery', ['error' => $e->getMessage(), 'webhook_id' => $id]);
                    }
                } catch (Exception $e) {
                    // Non-fatal — creation succeeded even if test delivery failed
                    logMessage('WARNING', 'Test webhook delivery failed', ['error' => $e->getMessage(), 'webhook_id' => $id]);
                }

                send_json(['success' => true, 'id' => $id]);
            } catch (Exception $e) {
                logMessage('ERROR', 'Failed creating webhook', ['user_id' => $userId, 'error' => $e->getMessage()]);
                send_json(['success' => false, 'error' => t('profile.webhooks.error_create')]);
            }
            break;

        case 'webhook_delete':
            require_pro($userId);
            $wid = isset($_POST['id']) ? (int)$_POST['id'] : 0;
            if ($wid <= 0) {
                echo json_encode(['success' => false, 'error' => t('profile.error.invalid_id')]);
                exit;
            }
            try {
                // Ensure ownership
                $s = $pdo->prepare("SELECT user_id FROM pro_webhooks WHERE id = ? LIMIT 1");
                $s->execute([$wid]);
                $row = $s->fetch(PDO::FETCH_ASSOC);
                if (!$row || (int)$row['user_id'] !== $userId) {
                    echo json_encode(['success' => false, 'error' => t('profile.webhooks.error_not_found')]);
                    exit;
                }
                $pdo->beginTransaction();
                $d = $pdo->prepare("DELETE FROM pro_webhooks WHERE id = ?");
                $d->execute([$wid]);
                $pdo->prepare("DELETE FROM pro_webhook_deliveries WHERE webhook_id = ? AND user_id = ?")->execute([$wid, $userId]);
                // pro_webhook_addresses has no foreign key, so its rows go
                // explicitly (#251 step 4). Left behind they would route the
                // next hook that reuses this id to the old addresses.
                if (tableHasColumn('pro_webhook_addresses', 'webhook_id')) {
                    $dl = $pdo->prepare("DELETE FROM pro_webhook_addresses WHERE webhook_id = ?");
                    $dl->execute([$wid]);
                }
                $pdo->commit();
                logMessage('INFO', 'Webhook deleted', ['user_id' => $userId, 'webhook_id' => $wid]);
                send_json(['success' => true]);
            } catch (Exception $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                logMessage('ERROR', 'Failed deleting webhook', ['user_id' => $userId, 'error' => $e->getMessage()]);
                send_json(['success' => false, 'error' => t('profile.webhooks.error_delete')]);
            }
            break;

        case 'webhook_set_filter_mode':
            require_pro($userId);
            // Toggle webhook between 'all' (active) and 'paused' modes
            $wid = isset($_POST['id']) ? (int)$_POST['id'] : 0;
            $mode = $_POST['filter_mode'] ?? '';
            if ($wid <= 0) {
                send_json(['success' => false, 'error' => t('profile.error.invalid_id')]);
            }
            if (!in_array($mode, ['all', 'paused'], true)) {
                send_json(['success' => false, 'error' => t('profile.webhooks.error_filter_mode')]);
            }
            try {
                // Ensure ownership
                $s = $pdo->prepare("SELECT user_id, filter_mode FROM pro_webhooks WHERE id = ? LIMIT 1");
                $s->execute([$wid]);
                $row = $s->fetch(PDO::FETCH_ASSOC);
                if (!$row || (int)$row['user_id'] !== $userId) {
                    send_json(['success' => false, 'error' => t('profile.webhooks.error_not_found')]);
                }
                $u = $pdo->prepare("UPDATE pro_webhooks SET filter_mode = ? WHERE id = ?");
                $u->execute([$mode, $wid]);
                logMessage('INFO', 'Webhook filter_mode updated', ['user_id' => $userId, 'webhook_id' => $wid, 'filter_mode' => $mode]);
                send_json(['success' => true, 'filter_mode' => $mode]);
            } catch (Exception $e) {
                logMessage('ERROR', 'Failed updating webhook filter_mode', ['user_id' => $userId, 'error' => $e->getMessage()]);
                send_json(['success' => false, 'error' => t('profile.webhooks.error_update')]);
            }
            break;

        case 'webhook_deliveries':
            require_pro($userId);
            // Optional: webhook_id, limit
            $wid = isset($_GET['webhook_id']) ? (int)$_GET['webhook_id'] : null;
            $limit = isset($_GET['limit']) ? min(200, (int)$_GET['limit']) : 50;
            try {
                if ($wid) {
                    $s = $pdo->prepare("SELECT d.* FROM pro_webhook_deliveries d JOIN pro_webhooks h ON h.id = d.webhook_id WHERE d.webhook_id = ? AND h.user_id = ? ORDER BY d.created_at DESC LIMIT ?");
                    $s->bindValue(1, $wid, PDO::PARAM_INT);
                    $s->bindValue(2, $userId, PDO::PARAM_INT);
                    $s->bindValue(3, $limit, PDO::PARAM_INT);
                    $s->execute();
                } else {
                    $s = $pdo->prepare("SELECT d.* FROM pro_webhook_deliveries d JOIN pro_webhooks h ON h.id = d.webhook_id WHERE h.user_id = ? ORDER BY d.created_at DESC LIMIT ?");
                    $s->bindValue(1, $userId, PDO::PARAM_INT);
                    $s->bindValue(2, $limit, PDO::PARAM_INT);
                    $s->execute();
                }
                $rows = $s->fetchAll(PDO::FETCH_ASSOC);
                send_json(['success' => true, 'deliveries' => $rows]);
            } catch (Exception $e) {
                logMessage('ERROR', 'Failed listing webhook deliveries', ['user_id' => $userId, 'error' => $e->getMessage()]);
                send_json(['success' => false, 'error' => t('profile.webhooks.error_deliveries')]);
            }
            break;

        case 'delete_account':
            // Create a pending profile change for account deletion and send a confirmation magic link
            try {
                $token = bin2hex(random_bytes(24));
                $expires = date('Y-m-d H:i:s', strtotime('+2 hours'));
                $data = json_encode(['requested_by' => $userId]);
                $ins = $pdo->prepare("INSERT INTO pending_profile_changes (user_id, action, data, token, expires_at) VALUES (?, 'delete_account', ?, ?, ?)");
                $ins->execute([$userId, $data, pendingChangeStoredToken($pdo, $token), $expires]);

                // Send confirmation email with magic link
                $locale = mailLocaleFor($pdo, $userId, $config['i18n'] ?? [], i18nLocale());
                $confirmUrl = mailUrl($config, 'pro_auth.php?confirm_profile_change=' . urlencode($token), $locale);
                $to = $_SESSION['pro_user_email'] ?? '';
                $subject = mailEncodeSubject(t('mail.confirm_delete.subject', [], $locale));
                // 2 = the hours in the '+2 hours' expiry above; a number is a placeholder, never part of the copy.
                $message = t('mail.confirm_delete.body', ['link' => $confirmUrl, 'hours' => 2], $locale);
                $message = withSubscriptionNotice($pdo, $userId, $message, $locale);
                $from = $_ENV['EMAIL_FROM'] ?? ('noreply@' . ($config['email']['domain'] ?? 'manjo.me'));
                $headers = [];
                $headers[] = 'From: Mail Shield <' . $from . '>';
                $headers[] = 'MIME-Version: 1.0';
                $headers[] = 'Content-Type: text/plain; charset=UTF-8';
                $headersStr = implode("\r\n", $headers);
                @mail($to, $subject, $message, $headersStr);

                logMessage('INFO', 'Pending account deletion created', ['user_id' => $userId]);
                send_json(['success' => true, 'message' => t('profile.password.link_sent')]);
            } catch (Exception $e) {
                logMessage('ERROR', 'Failed creating pending account deletion', ['error' => $e->getMessage(), 'user_id' => $userId]);
                send_json(['success' => false, 'error' => t('profile.error.confirm_failed')]);
            }
            break;

        default:
            echo json_encode(['success' => false, 'error' => t('profile.error.unknown_action')]);
            break;
    }
} catch (Exception $e) {
    logMessage('ERROR', 'pro_profile error', ['error' => $e->getMessage()]);
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
}

exit;
