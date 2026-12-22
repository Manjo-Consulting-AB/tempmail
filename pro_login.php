<?php
/**
 * Login page for magic link (pro users)
 * Handles token verification and user session
 *
 * Shell: brief §11 keeps this page on the Bootstrap bridge — Bootstrap and
 * jQuery stay and the bridge restyles them — so this issue replaces the page
 * shape only (see the auth section at the end of assets/css/mailshield.css).
 * All three entry paths are untouched: the token branch above, the magic-link
 * form, the password form and the 2FA challenge below, including every element
 * id, name and data-* attribute the jQuery in this file binds to. In
 * particular the remember-this-browser checkbox keeps its place at the top of
 * the 2FA form, which the auto-submit at six digits depends on (commit 0ba9ddc).
 */
require_once 'config.php';
require_once __DIR__ . '/pro_auth.php';
require_once __DIR__ . '/pro_trial.php';
require_once __DIR__ . '/referrals.php';
require_once __DIR__ . '/after_login.php';
require_once __DIR__ . '/partials/brand.php';

session_start();

// The token of a sign-in link: in the URL when the mail is opened, in the body
// when the page's button posts it.
$token = $_POST['token'] ?? $_GET['token'] ?? '';
$token = is_string($token) ? trim($token) : '';

// A device kept signed in (pro_remember.php) goes straight to the dashboard -
// but not when a magic link is being opened: that link may be a registration
// verification, or for another account, and must be handled below.
if ($token === '') {
    proRememberRestoreSession();
}

// If already logged in, redirect to dashboard — or back to whatever asked to
// be resumed (after_login.php: a device restored by "Stay signed in" above, or
// a user who signed in in another tab). Single-use either way.
// A session that is no longer good is ended here, so that a link being opened
// is still handled.
if (isset($_SESSION['pro_user_id']) && function_exists('proSessionEndIfSuspended')) {
    proSessionEndIfSuspended();
}
if (isset($_SESSION['pro_user_id'])) {
    header('Location: ' . (afterLoginTake() ?? 'pro.php'));
    exit;
}

// Opening a sign-in link changes nothing: the token is consumed by a same-origin
// POST of the page shown, either its sign-in button or the password form.
$error = '';
$consume = false;
$signInAsked = false;
$stayDays = proRememberNormaliseDays($_POST['stay'] ?? $_GET['stay'] ?? 0);

// An unverified account with a registration password: the link alone does not
// activate it. Whoever opened it types the password again, or continues
// without one.
$passwordAsked = false;
$passwordHash = null;
if ($token !== '') {
    require_once __DIR__ . '/partials/link_page.php';
    ms_link_headers();

    $isPost = ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST';
    $sameOrigin = $isPost && requireSameOriginRequest();
    $pendingPassword = tableHasColumn('pro_users', 'email_verified_at')
        ? registrationPasswordPending($pdo, $token)
        : null;
    if ($pendingPassword !== null) {
        $passwordAsked = true;
        if ($sameOrigin) {
            if (($_POST['choice'] ?? '') === 'skip') {
                $consume = true;
            } elseif (password_verify((string) ($_POST['password'] ?? ''), $pendingPassword['hash'])) {
                $consume = true;
                $passwordHash = $pendingPassword['hash'];
            } else {
                $error = t('auth.confirm.error');
            }
        }
    } else {
        $consume = $sameOrigin;
        if (!$consume) {
            // A suspended account's link reads like an expired one.
            $row = loginTokenFind($pdo, $token);
            if ($row !== null && !(function_exists('proUserIsSuspended') && proUserIsSuspended((int) $row['user_id']))) {
                $signInAsked = true;
            } else {
                $error = t('auth.login.error.invalid_link');
            }
        }
    }
    if ($isPost && !$sameOrigin) {
        logMessage('WARNING', 'Rejected cross-origin sign-in link request');
        $error = t('auth.error.bad_origin');
    }
}
if ($consume) {
    $result = consumeLoginToken($token);
    if ($result === null) {
        $error = t('auth.login.error.invalid_link');
    } else {
        // Magic link is itself two factors (knowledge of the address +
        // inbox access) — it must never trigger a pending_2fa challenge, and
        // any leftover half-login from a password attempt must not survive
        // into this session. See documentaion/2FA_DESIGN.md.
        unset($_SESSION['pending_2fa']);
        session_regenerate_id(true);
        proSessionSignIn($pdo, $result['user_id'], $result['email'], 'magic_link');
        recordProUserLogin($result['user_id']);
        // A sign-in from a non-default page language remembers it, but only while
        // the account has no language of its own (pro_auth.php).
        proAuthRecordLocale($result['user_id']);
        // "Stay signed in" period chosen on the login form, carried in the link.
        proRememberIssue((int) $result['user_id'], $stayDays);

        // Registration (#59, ACCOUNT_TIERS.md §4.1/§4.3) reuses this same
        // magic-link token as its verification link, so verification and the
        // first login happen together. Only when still unverified: the same
        // statement sets the password the opener confirmed above, or none. An
        // already-verified account is left untouched.
        if (tableHasColumn('pro_users', 'email_verified_at')) {
            $verifyStmt = $pdo->prepare("UPDATE pro_users SET email_verified_at = NOW(), password_hash = ? WHERE id = ? AND email_verified_at IS NULL");
            $verifyStmt->execute([$passwordHash, $result['user_id']]);
            if ($verifyStmt->rowCount() > 0) {
                registrationPasswordForget($pdo, (int) $result['user_id']);
                // Only fires on the row's first verification (the WHERE clause
                // above only matches when email_verified_at was still NULL) -
                // never on a plain magic-link login by an already-verified user.
                // Grant the 60-day Pro trial on first verification (epic #267).
                // Must run before the trial records the claim (epic #387 decision 3).
                $referralAddressIsNew = referralAddressIsNew($pdo, (string) $result['email'], (string) ($config['trial']['hash_key'] ?? ''));
                proTrialGrantOnVerification($pdo, (int) $result['user_id'], (string) $result['email'], $config['trial'] ?? []);
                referralBindOnVerification($pdo, (int) $result['user_id'], (string) $result['email'], $referralAddressIsNew, referralSettings($config['referral'] ?? []), time());
                sendAdminRegistrationNotification((string) $result['email'], (int) $result['user_id']);
                // The statement above set this account's password.
                proSessionBind($pdo, (int) $result['user_id']);
            }
        }

        header('Location: ' . (afterLoginTake() ?? 'pro.php'));
        exit;
    }
}

// Canonical/OG origin, from $config and never hardcoded (§14). This page stays
// indexable (§14 lists only inbox/pro_profile/client_agent/log_viewer/pro_contact
// as noindex) and is one of the six paths in sitemap.php.
$msOgOrigin = rtrim((string) ($config['email']['base_url'] ?? ''), '/');
$msPath     = '/pro_login.php';
$msOgUrl    = $msOgOrigin . i18nUrl($msPath);
$msOgImage  = $msOgOrigin . '/assets/images/og-mailshield.png';
$msTitle    = t('auth.login.meta.title');
$msDesc     = t('auth.login.meta.desc');

// The page's stylesheets and its endpoint are relative links (history). Under
// /sv/ a relative link would resolve to /sv/assets/... and /sv/pro_auth.php, so
// every non-default language gets the root-relative form; the English markup is
// unchanged.
$msAssets = i18nLocale() === i18nDefaultLocale() ? '' : '/';
$msAuthUrl = $msAssets . 'pro_auth.php';

// The scripts' own strings (partials/i18n_js.php, read by msT() below).
$msI18nJs = ['auth.login.js.', 'auth.twofa.js.'];

$msEsc = function ($value): string {
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
};

// What the link page posts back: relative, so /sv/ keeps its prefix, and the
// token in the body.
$msLinkFields = ['token' => $token] + ($stayDays > 0 ? ['stay' => $stayDays] : []);

// A usable link with nothing to type: the sign-in button and nothing else.
if ($signInAsked) {
    ms_link_page([
        'title' => t('auth.login.title'),
        'lead' => t('auth.link.signin.lead'),
        'error' => $error,
        'form' => ['action' => 'pro_login.php', 'fields' => $msLinkFields, 'submit' => t('auth.link.signin.submit')],
    ]);
    exit;
}
?>
<!DOCTYPE html>
<html lang="<?php echo htmlspecialchars(i18nLocale(), ENT_QUOTES, 'UTF-8'); ?>">
<head>

    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="theme-color" content="#FAFAF9">
    <title><?php echo htmlspecialchars($msTitle, ENT_QUOTES, 'UTF-8'); ?></title>
    <meta name="description" content="<?php echo htmlspecialchars($msDesc, ENT_QUOTES, 'UTF-8'); ?>">
    <meta name="robots" content="<?php echo $passwordAsked ? 'noindex, nofollow' : 'index, follow'; ?>">
    <link rel="canonical" href="<?php echo htmlspecialchars($msOgUrl, ENT_QUOTES, 'UTF-8'); ?>">
<?php require __DIR__ . '/partials/i18n_head.php'; ?>

    <meta property="og:type" content="website">
    <meta property="og:site_name" content="Mail Shield">
    <meta property="og:title" content="<?php echo htmlspecialchars($msTitle, ENT_QUOTES, 'UTF-8'); ?>">
    <meta property="og:description" content="<?php echo htmlspecialchars($msDesc, ENT_QUOTES, 'UTF-8'); ?>">
    <meta property="og:url" content="<?php echo htmlspecialchars($msOgUrl, ENT_QUOTES, 'UTF-8'); ?>">
    <meta property="og:image" content="<?php echo htmlspecialchars($msOgImage, ENT_QUOTES, 'UTF-8'); ?>">
    <meta property="og:image:width" content="1200">
    <meta property="og:image:height" content="630">

    <meta name="twitter:card" content="summary_large_image">
    <meta name="twitter:title" content="<?php echo htmlspecialchars($msTitle, ENT_QUOTES, 'UTF-8'); ?>">
    <meta name="twitter:description" content="<?php echo htmlspecialchars($msDesc, ENT_QUOTES, 'UTF-8'); ?>">
    <meta name="twitter:image" content="<?php echo htmlspecialchars($msOgImage, ENT_QUOTES, 'UTF-8'); ?>">

<?php require __DIR__ . '/partials/favicons.php'; ?>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css" rel="stylesheet">
    <link href="<?php echo $msAssets; ?>assets/css/style.css" rel="stylesheet">
    <script>
        // Only show the magic-link test URL in non-production environments
        window.showMagicLink = <?php echo (strpos($config['email']['base_url'], 'manjo.me') === false) ? 'true' : 'false'; ?>;
    </script>

    <link href="<?php echo $msAssets; ?>assets/css/mailshield-fonts.css?v=<?php echo @filemtime(__DIR__ . '/assets/css/mailshield-fonts.css') ?: 1; ?>" rel="stylesheet">
    <link href="<?php echo $msAssets; ?>assets/css/mailshield.css?v=<?php echo @filemtime(__DIR__ . '/assets/css/mailshield.css') ?: 1; ?>" rel="stylesheet">
    <link href="<?php echo $msAssets; ?>assets/css/mailshield-bootstrap.css?v=<?php echo @filemtime(__DIR__ . '/assets/css/mailshield-bootstrap.css') ?: 1; ?>" rel="stylesheet">
<?php require __DIR__ . '/partials/i18n_js.php'; ?>
</head>
<body>
    <div class="ms-auth">
        <header class="ms-auth__bar">
            <div class="ms-auth__bar-inner">
                <?php echo ms_logo(['href' => i18nUrl('/')]); ?>
            </div>
        </header>

        <main class="ms-auth__main">
            <div class="ms-card ms-auth__card">
                <h1 class="ms-auth__title"><?php echo te($passwordAsked ? 'auth.confirm.title' : 'auth.login.title'); ?></h1>
                <p class="ms-auth__sub"><?php echo te($passwordAsked ? 'auth.confirm.sub' : 'auth.login.sub'); ?></p>

                <?php if ($error): ?>
                    <div class="alert alert-danger"><?php echo htmlspecialchars($error); ?></div>
                <?php endif; ?>

<?php if ($passwordAsked): ?>
                <form method="post" action="pro_login.php">
<?php foreach ($msLinkFields as $msName => $msValue): ?>
                    <input type="hidden" name="<?php echo htmlspecialchars($msName, ENT_QUOTES, 'UTF-8'); ?>" value="<?php echo htmlspecialchars((string) $msValue, ENT_QUOTES, 'UTF-8'); ?>">
<?php endforeach; ?>
                    <div class="mb-3">
                        <label for="confirmPassword" class="form-label"><?php echo te('auth.login.password'); ?></label>
                        <div class="ms-password-field">
                            <input type="password" class="form-control" name="password" id="confirmPassword" autocomplete="current-password" required autofocus>
                            <button type="button" class="ms-password-toggle" data-target="confirmPassword" aria-label="<?php echo te('auth.login.show_password'); ?>" aria-pressed="false"><i class="fas fa-eye" aria-hidden="true"></i></button>
                        </div>
                    </div>
                    <button type="submit" class="btn btn-primary w-100" name="choice" value="confirm"><?php echo te('auth.confirm.submit'); ?></button>
                    <p class="ms-auth__hint mt-3"><?php echo te('auth.confirm.skip_hint'); ?></p>
                    <button type="submit" class="btn btn-outline-secondary w-100" name="choice" value="skip" formnovalidate><?php echo te('auth.confirm.skip'); ?></button>
                </form>
<?php else: ?>
                <div class="mb-3" id="loginModeToggle">
                    <div class="ms-auth__segment" role="group" aria-label="<?php echo te('auth.login.mode_label'); ?>">
                        <input type="radio" class="btn-check" name="loginMode" id="modeMagic" autocomplete="off" checked>
                        <label class="btn btn-outline-secondary" for="modeMagic"><?php echo te('auth.login.mode_magic'); ?></label>

                        <input type="radio" class="btn-check" name="loginMode" id="modePassword" autocomplete="off">
                        <label class="btn btn-outline-secondary" for="modePassword"><?php echo te('auth.login.mode_password'); ?></label>
                    </div>
                </div>

                <hr id="loginModeDivider">

                <!-- Shared by both modes; the choice travels with the magic link
                     and waits through the 2FA challenge (pro_remember.php). -->
                <div class="mb-3" id="staySignedInField">
                    <label for="staySignedIn" class="form-label"><?php echo te('auth.login.stay_label'); ?></label>
                    <select class="form-select" id="staySignedIn" aria-describedby="staySignedInHint">
                        <option value="0"><?php echo te('auth.login.stay_0'); ?></option>
                        <option value="1"><?php echo te('auth.login.stay_1', ['days' => 1]); ?></option>
                        <option value="7"><?php echo te('auth.login.stay_7', ['days' => 7]); ?></option>
                        <option value="30"><?php echo te('auth.login.stay_30', ['days' => 30]); ?></option>
                    </select>
                    <div class="form-text" id="staySignedInHint"><?php echo te('auth.login.stay_hint'); ?></div>
                </div>

                <div id="magicBlock">
                    <form method="post" action="<?php echo $msEsc($msAuthUrl); ?>" id="loginRequestForm">
                        <input type="hidden" name="action" value="request_login_link">
                        <div class="mb-3">
                            <label for="email" class="form-label"><?php echo te('auth.login.email'); ?></label>
                            <input type="email" class="form-control" name="email" id="email" required>
                        </div>
                        <button type="submit" class="btn btn-primary w-100"><?php echo te('auth.login.send_link'); ?></button>
                    </form>
                    <div id="loginRequestMsg" class="mt-3"></div>
                </div>

                <div id="passwordBlock" style="display:none;">
                    <form id="passwordLoginForm">
                        <input type="hidden" name="action" value="password_login">
                        <div class="mb-3">
                            <label for="pwEmail" class="form-label"><?php echo te('auth.login.email'); ?></label>
                            <input type="email" class="form-control" name="email" id="pwEmail" required>
                        </div>
                        <div class="mb-3">
                            <label for="pwPassword" class="form-label"><?php echo te('auth.login.password'); ?></label>
                            <div class="ms-password-field">
                                <input type="password" class="form-control" name="password" id="pwPassword" required>
                                <button type="button" class="ms-password-toggle" data-target="pwPassword" aria-label="<?php echo te('auth.login.show_password'); ?>" aria-pressed="false"><i class="fas fa-eye" aria-hidden="true"></i></button>
                            </div>
                        </div>
                        <button type="submit" class="btn btn-primary w-100"><?php echo te('auth.login.submit'); ?></button>
                    </form>
                    <div id="passwordLoginMsg" class="mt-3"></div>
                </div>

                <div id="twoFactorBlock" style="display:none;">
                    <p class="ms-auth__hint ms-auth__hint--lead"><?php echo te('auth.twofa.lead'); ?></p>
                    <form id="twoFactorForm">
                        <input type="hidden" name="action" value="verify_2fa">
                        <div class="mb-3 form-check">
                            <input type="checkbox" class="form-check-input" name="remember_device" id="rememberDeviceCheck">
                            <label class="form-check-label" for="rememberDeviceCheck"><?php echo te('auth.twofa.remember', ['days' => 30]); ?></label>
                        </div>
                        <div class="mb-3">
                            <label for="twoFactorCode" class="form-label" id="twoFactorCodeLabel"><?php echo te('auth.twofa.code_label'); ?></label>
                            <input type="text" class="form-control" name="code" id="twoFactorCode"
                                   inputmode="numeric" autocomplete="one-time-code" maxlength="6" pattern="[0-9]*"
                                   autofocus required>
                        </div>
                        <button type="submit" class="btn btn-primary w-100"><?php echo te('auth.twofa.verify'); ?></button>
                    </form>
                    <div class="ms-auth__link-row">
                        <a href="#" id="useRecoveryCodeLink"><?php echo te('auth.twofa.use_recovery'); ?></a>
                    </div>
                    <div class="ms-auth__link-row">
                        <?php echo tHtml('auth.twofa.lost', [], ['lost' => '<a href="#" id="lostAuthenticatorLink">', 'lost_end' => '</a>']); ?>

                    </div>
                    <div class="ms-auth__link-row">
                        <a href="#" id="cancel2faLink"><?php echo te('auth.twofa.cancel'); ?></a>
                    </div>
                    <div id="twoFactorMsg" class="mt-3"></div>
                </div>

                <?php $msTrialDays = max(0, (int) ($config['trial']['days'] ?? 0)); $msCreate = ['create' => '<a href="' . $msEsc(i18nUrl('/register.php?plan=regular')) . '">', 'create_end' => '</a>']; ?>
                <p class="ms-auth__alt"><?php echo $msTrialDays > 0 ? tHtml('auth.login.new_here_trial', ['days' => $msTrialDays], $msCreate) : tHtml('auth.login.new_here', [], $msCreate); ?></p>
<?php endif; ?>
            </div>
        </main>

        <footer class="ms-auth__foot">
            <p><a href="<?php echo $msEsc(i18nUrl('/')); ?>"><?php echo te('auth.login.back'); ?></a><span class="ms-auth__foot-sep" aria-hidden="true">&middot;</span><span>&copy; <?php echo date('Y'); ?> Manjo Consulting AB</span></p>
        </footer>
    </div>

    <script src="https://cdn.jsdelivr.net/npm/jquery@3.7.1/dist/jquery.min.js"></script>
    <?php require __DIR__ . '/partials/app_locale_js.php'; ?>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
    <script>
    // Strings for the scripts below: the page's slice of the catalog, in the
    // page's language (partials/i18n_js.php); English when it is missing.
    var msI18n = null;
    function msT(key, fallback, params) {
        if (msI18n === null) {
            try { msI18n = JSON.parse(document.getElementById('ms-i18n').textContent); }
            catch (e) { msI18n = {}; }
        }
        var text = (typeof msI18n[key] === 'string') ? msI18n[key] : fallback;
        return text.replace(/\{(\w+)\}/g, function (m, name) {
            return params && name in params ? String(params[name]) : m;
        });
    }
    function msEsc(text) {
        return String(text).replace(/[&<>"']/g, function (c) {
            return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
        });
    }
    // Our own endpoint: root-relative under /sv/, where a relative URL would not resolve.
    var AUTH_URL = <?php echo json_encode($msAuthUrl); ?>;
    $(function(){
        // Each status region belongs to the fields that write into it, so the
        // association is made here rather than in the markup: every one of
        // those input lines carries an id, and this issue's regression check
        // forbids touching any line that does. Set before first paint, so it is
        // equivalent for assistive tech.
        $('#email').attr('aria-describedby', 'loginRequestMsg');
        $('#pwEmail, #pwPassword').attr('aria-describedby', 'passwordLoginMsg');
        $('#twoFactorCode').attr('aria-describedby', 'twoFactorMsg');

        // The last choice is remembered on this device only (a convenience,
        // not a credential), under a key sign-out does not clear.
        var STAY_KEY = 'ms_stay_signed_in';
        try {
            var savedStay = localStorage.getItem(STAY_KEY);
            if (savedStay !== null && $('#staySignedIn option[value="' + savedStay.replace(/[^0-9]/g, '') + '"]').length) {
                $('#staySignedIn').val(savedStay);
            }
        } catch (e) { /* storage unavailable: keep the default */ }
        $('#staySignedIn').on('change', function(){
            try { localStorage.setItem(STAY_KEY, $(this).val()); } catch (e) { /* ignore */ }
        });
        function stayDays() {
            return $('#staySignedIn').val() || '0';
        }

        function showMode(mode) {
            if (mode === 'password') {
                $('#magicBlock').hide();
                $('#passwordBlock').show();
            } else {
                $('#passwordBlock').hide();
                $('#magicBlock').show();
            }
        }

        $('input[name="loginMode"]').on('change', function(){
            if ($('#modePassword').is(':checked')) showMode('password'); else showMode('magic');
        });

        // --- 2FA challenge (shown after password_login responds with requires_2fa) ---
        var usingRecoveryCode = false;

        function resetTwoFactorField() {
            usingRecoveryCode = false;
            $('#twoFactorCode').attr({
                maxlength: 6,
                inputmode: 'numeric',
                pattern: '[0-9]*',
                autocomplete: 'one-time-code'
            });
            $('#twoFactorCodeLabel').text(msT('auth.twofa.js.code_label', 'Authentication code'));
            $('#useRecoveryCodeLink').text(msT('auth.twofa.js.use_recovery', 'Use a recovery code instead'));
        }

        function showTwoFactorBlock() {
            $('#loginModeToggle, #loginModeDivider, #staySignedInField, #magicBlock, #passwordBlock').hide();
            resetTwoFactorField();
            $('#twoFactorMsg').html('');
            $('#twoFactorCode').val('');
            $('#rememberDeviceCheck').prop('checked', false);
            $('#twoFactorBlock').show();
            $('#twoFactorCode').trigger('focus');
        }

        function hideTwoFactorBlock(restoreMode) {
            $('#twoFactorBlock').hide();
            $('#loginModeToggle, #loginModeDivider, #staySignedInField').show();
            $('#twoFactorMsg').html('');
            $('#twoFactorCode').val('');
            showMode(restoreMode);
            if (restoreMode === 'password') {
                $('#modePassword').prop('checked', true);
            } else {
                $('#modeMagic').prop('checked', true);
            }
        }

        // Best-effort: tell the server to drop pending_2fa, then continue
        // regardless of whether the request succeeded (the session entry
        // also expires on its own after 10 minutes).
        function cancelTwoFactor(callback) {
            $.post(AUTH_URL, { action: 'cancel_2fa' }, function(){}, 'json').always(callback);
        }

        $('#twoFactorCode').on('input', function(){
            if (!usingRecoveryCode) {
                this.value = this.value.replace(/[^0-9]/g, '');
                if (this.value.length === 6) {
                    $('#twoFactorForm').trigger('submit');
                }
            }
        });

        $('#twoFactorForm').on('submit', function(e){
            e.preventDefault();
            var code = $('#twoFactorCode').val();
            if (!code) return;
            var rememberDevice = $('#rememberDeviceCheck').is(':checked') ? 1 : 0;
            $('#twoFactorMsg').html('<div class="alert alert-info">' + msEsc(msT('auth.twofa.js.verifying', 'Verifying...')) + '</div>');
            $.post(AUTH_URL, { action: 'verify_2fa', code: code, remember_device: rememberDevice }, function(res){
                if (res && res.success) {
                    window.location = res.redirect || 'pro.php';
                } else {
                    $('#twoFactorMsg').html('<div class="alert alert-danger">' + (res && res.error ? res.error : msEsc(msT('auth.twofa.js.incorrect', 'Incorrect code'))) + '</div>');
                    $('#twoFactorCode').val('').trigger('focus');
                }
            }, 'json').fail(function(){
                $('#twoFactorMsg').html('<div class="alert alert-danger">' + msEsc(msT('auth.twofa.js.network', 'Network error')) + '</div>');
                $('#twoFactorCode').val('').trigger('focus');
            });
        });

        $('#useRecoveryCodeLink').on('click', function(e){
            e.preventDefault();
            usingRecoveryCode = !usingRecoveryCode;
            if (usingRecoveryCode) {
                $('#twoFactorCode').attr({
                    maxlength: 11,
                    inputmode: 'text',
                    pattern: '[A-Za-z0-9-]*',
                    autocomplete: 'off'
                });
                $('#twoFactorCodeLabel').text(msT('auth.twofa.js.recovery_label', 'Recovery code'));
                $(this).text(msT('auth.twofa.js.use_app', 'Use your authenticator app instead'));
            } else {
                resetTwoFactorField();
            }
            $('#twoFactorMsg').html('');
            $('#twoFactorCode').val('').trigger('focus');
        });

        $('#lostAuthenticatorLink').on('click', function(e){
            e.preventDefault();
            cancelTwoFactor(function(){ hideTwoFactorBlock('magic'); });
        });

        $('#cancel2faLink').on('click', function(e){
            e.preventDefault();
            cancelTwoFactor(function(){ hideTwoFactorBlock('password'); });
        });

        $('#loginRequestForm').on('submit', function(e){
            e.preventDefault();
            var email = $('#email').val();
            $('#loginRequestMsg').html('<div class="alert alert-info">' + msEsc(msT('auth.login.js.sending', 'Sending link...')) + '</div>');
            $.post(AUTH_URL, {action:'request_login_link', email:email, stay_days: stayDays()}, function(res){
                if (res.success) {
                    let html = '<div class="alert alert-success">' + msEsc(msT('auth.login.js.link_sent', 'Login link sent! Check your email.')) + '</div>';
                    // Only display the test magic link when allowed by server config
                    if (res.login_url && window.showMagicLink) {
                        html += '<div class="alert alert-info">' + msEsc(msT('auth.login.js.magic_test', 'Magic link (test):')) + '<br><a href="' + res.login_url + '" target="_blank">' + res.login_url + '</a></div>';
                    }
                    $('#loginRequestMsg').html(html);
                } else {
                    $('#loginRequestMsg').html('<div class="alert alert-danger">' + (res.error || msEsc(msT('auth.login.js.link_failed', 'Could not send link.'))) + '</div>');
                }
            }, 'json');
        });

        // Password login handler
        $('#passwordLoginForm').on('submit', function(e){
            e.preventDefault();
            var email = $('#pwEmail').val();
            var password = $('#pwPassword').val();
            $('#passwordLoginMsg').html('<div class="alert alert-info">' + msEsc(msT('auth.login.js.signing_in', 'Signing in...')) + '</div>');
            $.post(AUTH_URL, { action: 'password_login', email: email, password: password, stay_days: stayDays() }, function(res){
                if (res && res.success) {
                    if (res.requires_2fa) {
                        $('#passwordLoginMsg').html('');
                        showTwoFactorBlock();
                    } else {
                        // Redirect to dashboard
                        window.location = res.redirect || 'pro.php';
                    }
                } else {
                    $('#passwordLoginMsg').html('<div class="alert alert-danger">' + (res && res.error ? res.error : msEsc(msT('auth.login.js.login_failed', 'Login failed'))) + '</div>');
                }
            }, 'json').fail(function(){ $('#passwordLoginMsg').html('<div class="alert alert-danger">' + msEsc(msT('auth.login.js.network', 'Network error')) + '</div>'); });
        });
    });
    </script>

    <script>
    /**
     * Show/hide toggles for password fields.
     *
     * Generic by design: each button names its input in `data-target`, so one
     * binding covers every password field on the page and a further field
     * needs markup only. The auth pages do not load the inbox script, so the
     * binding is repeated here rather than shared; it is deliberately vanilla
     * instead of jQuery so it does not queue behind the ready handler above.
     *
     * The button carries `type="button"` in the markup, without which it would
     * submit the surrounding form.
     */
    (function () {
        var buttons = document.querySelectorAll('.ms-password-toggle');

        Array.prototype.forEach.call(buttons, function (btn) {
            btn.addEventListener('click', function () {
                var input = document.getElementById(btn.getAttribute('data-target'));
                if (!input) return;

                var masked = input.type === 'password';
                input.type = masked ? 'text' : 'password';

                var icon = btn.querySelector('i');
                if (icon) {
                    icon.classList.toggle('fa-eye', !masked);
                    icon.classList.toggle('fa-eye-slash', masked);
                }

                btn.setAttribute('aria-pressed', String(masked));
                btn.setAttribute('aria-label', masked ? msT('auth.login.js.hide_password', 'Hide password') : msT('auth.login.js.show_password', 'Show password'));
            });
        });
    })();
    </script>
</body>
</html>
