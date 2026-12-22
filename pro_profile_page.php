<?php
require_once 'config.php';
session_start();
// A suspended account is signed out before anything trusts the session.
if (function_exists('proSessionEndIfSuspended')) {
    proSessionEndIfSuspended();
}
if (function_exists('i18nUseAppLocale')) {
    i18nUseAppLocale($pdo, isset($_SESSION['pro_user_id']) ? (int) $_SESSION['pro_user_id'] : null, $_SERVER, $config['i18n'] ?? []);
}

if (!isset($_SESSION['pro_user_id']) || !$_SESSION['pro_user_id']) {
    header('Location: pro_login.php');
    exit;
}

$userEmail = $_SESSION['pro_user_email'] ?? '';

// Tier for the Plan card's one-line status. proUserIsPro() is the single
// entitlement source (see documentaion/ACCOUNT_TIERS.md) and fails closed, so a
// lookup error states the free plan rather than claiming Pro.
$accountIsPro = proUserIsPro((int) $_SESSION['pro_user_id']);

// Sticky-address cap for this account (null = no cap, an admin); epic #387.
$stickyLimit = stickyLimitFor((int) $_SESSION['pro_user_id']);

// Referrals (epic #387 step 8). The Invite friends card, the bonus-address
// line and the referred-account note appear only while referral.enabled is on
// and the referrals table exists; otherwise nothing below runs a query and
// the page renders as before. Everything is fail-open: an error hides the
// card, it never breaks the page.
$referralOn = false;
$referralSettings = [];
$referralCode = null;
$referralSummary = ['joined' => 0, 'pending' => 0, 'rewarded' => 0, 'own' => null];
$referralLifetime = false;
$referralLink = '';
try {
    require_once __DIR__ . '/referrals.php';
    $referralSettings = referralSettings($config['referral'] ?? []);
    $referralOn = $referralSettings['enabled'] && tableHasColumn('referrals', 'status');
    if ($referralOn) {
        $referralUserId = (int) $_SESSION['pro_user_id'];
        $referralCode = referralEnsureCode($pdo, $referralUserId);
        $referralSummary = referralSummaryFor($pdo, $referralUserId, time());
        if ($referralCode !== null) {
            $referralLink = rtrim((string) ($config['email']['base_url'] ?? ''), '/') . '/invite/' . $referralCode;
        }
        // Lifetime means a Pro account with no expiry. A Regular account can
        // also have a NULL expiry, but it is rewarded with months, not Sticky
        // slots (referralRunRewards()), so it must not see the Lifetime copy.
        if ($accountIsPro) {
            $stmt = $pdo->prepare("SELECT pro_expires_at FROM pro_users WHERE id = ? LIMIT 1");
            $stmt->execute([$referralUserId]);
            $referralExpires = $stmt->fetchColumn();
            $referralLifetime = $referralExpires === null || $referralExpires === '';
        }
    }
} catch (Throwable $e) {
    $referralOn = false;
    logMessage('WARNING', 'Failed preparing the referral card', ['user_id' => (int) $_SESSION['pro_user_id']]);
}
$referralBonusSlots = ($referralOn && $stickyLimit !== null && $stickyLimit > 10) ? $stickyLimit - 10 : 0;

// When a Pro account's time runs out (the 60-day trial of epic #267, or a
// voucher), for display only: entitlement is still decided by proUserIsPro()
// above. A time-limited Pro account keeps the voucher field, because
// redeemVoucherForEmail() adds a code's days after the current end date rather
// than replacing it - without the field, a trial account could not stay on Pro.
$accountProExpiresAt = null;
if ($accountIsPro) {
    try {
        $stmt = $pdo->prepare("SELECT pro_expires_at FROM pro_users WHERE id = ? LIMIT 1");
        $stmt->execute([(int) $_SESSION['pro_user_id']]);
        $expires = $stmt->fetchColumn();
        if (is_string($expires) && $expires !== '' && strtotime($expires) !== false) {
            $accountProExpiresAt = $expires;
        }
    } catch (Exception $e) {
        // Fall back to the plain "You're on Pro." note.
        logMessage('WARNING', 'Failed reading pro_expires_at for the Plan card', ['user_id' => (int) $_SESSION['pro_user_id'], 'error' => $e->getMessage()]);
    }
}

// Whether the account has a Paddle payment linked to it (paddle_webhook.php),
// which is what the Plan card's "Manage billing" button needs: the portal is
// opened for that payment's Paddle customer. Only existence is read here; the
// portal URL itself is minted per click by pro_profile.php (billing_portal).
// Fails closed — no Paddle tables yet, or an error, just hides the button.
$hasPaddleBilling = false;
try {
    require_once __DIR__ . '/paddle_sync.php';
    $hasPaddleBilling = paddlePortalTarget($pdo, (int) $_SESSION['pro_user_id']) !== null;
} catch (Exception $e) {
    logMessage('WARNING', 'Failed checking for Paddle billing', ['user_id' => (int) $_SESSION['pro_user_id'], 'error' => $e->getMessage()]);
}

// Deleting the account does not cancel a live subscription: say so by the button.
$deleteNotice = function_exists('paddleDeletionNoticeNeeded') && paddleDeletionNoticeNeeded($pdo, (int) $_SESSION['pro_user_id'])
    ? t('profile.delete_subscription.notice', ['button' => t('profile.account.billing_btn')])
    : '';

// Whether the account owns any webhook at all — the existence check behind the
// per-address Pause/Start control (#251 step 5). kind is deliberately not
// consulted: Pushover is just another hook now, and a paused hook is still a
// configured one, so the control stays visible. Only the existence of a row is
// read here, never any hook's config or secret.
$hasAnyWebhook = false;
try {
    $stmt = $pdo->prepare("SELECT 1 FROM pro_webhooks WHERE user_id = ? LIMIT 1");
    $stmt->execute([(int) $_SESSION['pro_user_id']]);
    $hasAnyWebhook = (bool) $stmt->fetchColumn();
} catch (Exception $e) {
    // Fail closed: better no control than one whose toggle cannot work.
    logMessage('ERROR', 'Failed checking for webhooks', ['user_id' => (int) $_SESSION['pro_user_id'], 'error' => $e->getMessage()]);
}

// Whether the per-hook address routing exists yet (#251). All three columns
// arrive together with migrate_webhook_addresses.php; until they do, the page
// shows neither the per-hook checkboxes nor the per-address control, and says
// so in one line under the webhook list.
$hookRoutingAvailable = tableHasColumn('pro_webhook_addresses', 'webhook_id')
    && tableHasColumn('pro_webhooks', 'include_temporary')
    && tableHasColumn('temp_emails', 'hooks_paused');

// Whether an app can connect at all yet (epic #318, #320). Until
// migrate_mcp_tokens.php has run no token resolves, so the "Connected apps"
// card renders its unavailable line instead of a form that cannot work.
$mcpTokensAvailable = tableHasColumn('mcp_access_tokens', 'token_hash');

// Whether a client can connect by signing in yet (#331, step 6). This is the
// same pair mcp.php advertises the flow on — the operator's OAUTH_ENABLED
// switch and migrate_oauth.php — so the connect help never promises a sign-in
// that is not there, and falls back to the token wording while OAuth is off.
// oauthDiscoveryEnabled() itself fails closed, so neither half missing means
// "token only".
require_once __DIR__ . '/oauth_server.php';
$mcpSignInAvailable = oauthDiscoveryEnabled($pdo);

// The endpoint the card's connect help points at (#324). Built from the
// configured origin, never a literal: rtrim() tolerates the trailing slash
// base_url is stored with, and the example cannot go stale if BASE_URL changes.
$mcpEndpoint = rtrim((string) ($config['email']['base_url'] ?? ''), '/') . '/mcp';

// The "Stay signed in" periods and their cap (pro_remember.php), for the card's options and copy.
require_once __DIR__ . '/pro_remember.php';

// How long a browser ticked "Remember this browser" at the 2FA prompt skips the code: TwoFactorAuth::TRUSTED_DEVICE_TTL_DAYS
// (private there), passed to the copy as a number so no catalog value holds it.
$twofaTrustedDays = 30;

// The Language card (epic #428, step 4/8): shown only when the app area is
// offered in more than one language (the '@app' gate in i18nTranslatedPages(),
// still ['en'] until step 7/8) and the locale column exists, so it stays
// hidden until Swedish is switched on and a database without the migration
// never shows a control that cannot save. Fail-open: any error hides it.
$localeCardOn = false;
$localeCurrent = '';
$localeChoices = [];
try {
    $localeChoices = i18nPageLocales('@app', (array) ($config['i18n']['enabled'] ?? [i18nDefaultLocale()]));
    if (count($localeChoices) > 1 && tableHasColumn('pro_users', 'locale')) {
        $localeCardOn = true;
        $localeCurrent = i18nAccountLocale($pdo, (int) $_SESSION['pro_user_id']) ?? '';
    }
} catch (Throwable $e) {
    $localeCardOn = false;
}

// The Claude Desktop entry, as one string so it stays a single <pre> block.
// It is the token route: Desktop's Connectors screen signs in over OAuth when
// that is switched on (the lead sentence says so), while a client whose config
// only takes a command needs the stdio bridge below, exactly as Claude Code's
// own `mcp add` example does for its transport. Both placeholders are the same
// <token> the user copies below.
$mcpDesktopConfig = '{
  "mcpServers": {
    "mailshield": {
      "command": "npx",
      "args": ["mcp-remote", "' . $mcpEndpoint . '", "--header", "Authorization: Bearer <token>"]
    }
  }
}';

?>
<!DOCTYPE html>
<html lang="<?php echo htmlspecialchars(i18nLocale(), ENT_QUOTES, 'UTF-8'); ?>">
<head>

    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="theme-color" content="#FAFAF9">
    <meta name="robots" content="noindex, nofollow">
    <title><?php echo te('profile.section.page_title'); ?></title>
<?php require __DIR__ . '/partials/favicons.php'; ?>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css" rel="stylesheet">
    <link href="assets/css/style.css" rel="stylesheet">
    <style>
        #tfaQrContainer svg { max-width: 200px; width: 100%; height: auto; }
    </style>
    <link href="assets/css/mailshield-fonts.css?v=<?php echo @filemtime(__DIR__ . '/assets/css/mailshield-fonts.css') ?: 1; ?>" rel="stylesheet">
    <link href="assets/css/mailshield.css?v=<?php echo @filemtime(__DIR__ . '/assets/css/mailshield.css') ?: 1; ?>" rel="stylesheet">
    <link href="assets/css/mailshield-bootstrap.css?v=<?php echo @filemtime(__DIR__ . '/assets/css/mailshield-bootstrap.css') ?: 1; ?>" rel="stylesheet">
</head>
<body>
    <div class="main-container">
        <div class="header">
            <?php require 'partials/nav.php'; ?>
        </div>

        <!-- Settings: six groups behind a rail of anchors — not a stack of
             full-width cards, and deliberately not tabs. Anchored navigation
             keeps every section in the document flow, so no control that this
             page's own scripts bind by id can end up inside a panel that is
             hidden when they run; deep links and find-in-page keep working too. -->
        <main class="ms-settings">
            <h1 class="ms-settings__title"><?php echo te('profile.section.title'); ?></h1>

            <div class="ms-settings__grid">
                <nav class="ms-settings__rail" aria-label="<?php echo te('profile.section.rail_label'); ?>">
                    <ul class="ms-settings__rail-list">
                        <li><a class="ms-settings__rail-link" href="#settings-account" aria-current="location"><?php echo te('profile.section.account'); ?></a></li>
                        <li><a class="ms-settings__rail-link" href="#settings-addresses"><?php echo te('profile.section.addresses'); ?></a></li>
                        <li><a class="ms-settings__rail-link" href="#settings-automation"><?php echo te('profile.section.automation'); ?></a></li>
                        <li><a class="ms-settings__rail-link" href="#settings-security"><?php echo te('profile.section.security'); ?></a></li>
                        <li><a class="ms-settings__rail-link" href="#settings-agent"><?php echo te('profile.section.agent'); ?></a></li>
                        <li><a class="ms-settings__rail-link" href="#settings-delete"><?php echo te('profile.section.delete'); ?></a></li>
                    </ul>
                </nav>

                <div class="ms-settings__content">
                    <!-- Email, password and signing-key outcomes all report here.
                         It sticks under the nav while it has content, so an error
                         raised from a group far down the page is still read. -->
                    <div id="proProfileAlert" class="ms-settings__alert"></div>

                    <form id="proProfileForm">
                        <section class="ms-settings__section" id="settings-account">
                            <h2 class="ms-settings__section-title"><?php echo te('profile.section.account'); ?></h2>
                            <p class="ms-settings__section-lede"><?php echo te('profile.section.account_lede'); ?></p>

                            <div class="ms-card">
                                <h3 class="ms-card__title"><?php echo te('profile.account.plan_title'); ?></h3>
                                <p class="ms-card__desc"><?php echo te('profile.account.plan_desc'); ?></p>
                                <?php if ($accountIsPro && $accountProExpiresAt !== null) : ?>
                                <p class="ms-card__note"><?php echo te('profile.account.plan_pro_until', ['date' => i18nDate(strtotime($accountProExpiresAt))]); ?></p>
                                <?php elseif ($accountIsPro) : ?>
                                <p class="ms-card__note"><?php echo te('profile.account.plan_pro'); ?></p>
                                <?php else : ?>
                                <p class="ms-card__note"><?php echo te('profile.account.plan_free'); ?></p>
                                <?php endif; ?>
                                <?php if ($referralOn && $referralSummary['own'] !== null) : ?>
                                <p class="ms-card__note"><?php echo te('profile.account.plan_invited', ['plan_months' => 12, 'date' => i18nDate(strtotime($referralSummary['own']['window_ends_at'])), 'total_months' => (int) (12 + $referralSettings['bonus_months'])]); ?></p>
                                <?php endif; ?>
                                <?php if ($hasPaddleBilling) : ?>
                                <div class="mb-3">
                                    <p class="form-text"><?php echo te('profile.account.billing_help'); ?></p>
                                    <button type="button" id="billingPortalBtn" class="btn btn-secondary"><?php echo te('profile.account.billing_btn'); ?></button>
                                </div>
                                <?php endif; ?>
                                <div id="upgradeToProSection" class="d-none">
                                    <?php if ($accountProExpiresAt !== null) : ?>
                                    <p class="form-text"><?php echo tHtml('profile.account.upgrade_extend', [], ['plan' => '<a href="' . htmlspecialchars(i18nUrl('/pricing.php'), ENT_QUOTES, 'UTF-8') . '">', 'plan_end' => '</a>']); ?></p>
                                    <?php else : ?>
                                    <p class="form-text"><?php echo tHtml('profile.account.upgrade_switch', [], ['plan' => '<a href="' . htmlspecialchars(i18nUrl('/pricing.php'), ENT_QUOTES, 'UTF-8') . '">', 'plan_end' => '</a>']); ?></p>
                                    <?php endif; ?>
                                    <div class="d-flex align-items-center flex-wrap" style="gap:10px;">
                                        <input type="text" id="voucherCodeInput" class="form-control" placeholder="<?php echo te('profile.account.voucher_placeholder'); ?>" style="max-width:220px;" />
                                        <button type="button" id="redeemVoucherBtn" class="btn btn-primary"><?php echo te($accountProExpiresAt !== null ? 'profile.account.voucher_extend' : 'profile.account.voucher_upgrade'); ?></button>
                                    </div>
                                    <div id="voucherMsg" class="mt-2"></div>
                                </div>
                            </div>

                            <?php if ($referralOn && $referralCode !== null) : ?>
                            <div class="ms-card" id="referralCard">
                                <h3 class="ms-card__title"><?php echo te('profile.account.invite_title'); ?></h3>
                                <?php if ($referralLifetime) : ?>
                                <p class="ms-card__desc"><?php echo te('profile.account.invite_lifetime', ['plan_months' => 12, 'window_days' => (int) $referralSettings['window_days'], 'total_months' => (int) (12 + $referralSettings['bonus_months']), 'sticky_bonus' => (int) $referralSettings['sticky_bonus']]); ?></p>
                                <?php else : ?>
                                <p class="ms-card__desc"><?php echo te('profile.account.invite_regular', ['bonus_months' => (int) $referralSettings['bonus_months'], 'plan_months' => 12, 'window_days' => (int) $referralSettings['window_days'], 'total_months' => (int) (12 + $referralSettings['bonus_months'])]); ?></p>
                                <?php endif; ?>
                                <div class="input-group mb-2" style="max-width:520px;">
                                    <input type="text" id="referralLinkInput" class="form-control" value="<?php echo htmlspecialchars($referralLink, ENT_QUOTES, 'UTF-8'); ?>" readonly aria-label="<?php echo te('profile.account.invite_link_label'); ?>" />
                                    <button type="button" id="referralCopyBtn" class="btn btn-secondary"><?php echo te('profile.account.invite_copy'); ?></button>
                                </div>
                                <p class="ms-card__note"><?php echo te('profile.account.invite_stats', ['joined' => (int) $referralSummary['joined'], 'pending' => (int) $referralSummary['pending'], 'rewarded' => (int) $referralSummary['rewarded']]); ?></p>
                                <p class="form-text"><?php echo te('profile.account.invite_hold', ['hold_days' => (int) $referralSettings['hold_days']]); ?></p>
                            </div>
                            <?php endif; ?>

                            <div class="ms-card">
                                <h3 class="ms-card__title"><?php echo te('profile.account.email_title'); ?></h3>
                                <p class="ms-card__desc"><?php echo te('profile.account.email_desc'); ?></p>
                                <div class="mb-3">
                                    <label class="form-label"><?php echo te('profile.account.email_label'); ?></label>
                                    <input type="email" class="form-control" id="proEmail" />
                                </div>
                                <div class="mb-3">
                                    <label class="form-label" for="proCurrentPassword"><?php echo te('profile.account.current_password_label'); ?></label>
                                    <div class="ms-password-field">
                                        <input type="password" class="form-control" id="proCurrentPassword" autocomplete="current-password" />
                                        <button type="button" class="ms-password-toggle" data-target="proCurrentPassword" aria-label="<?php echo te('profile.password.show'); ?>" aria-pressed="false"><i class="fas fa-eye" aria-hidden="true"></i></button>
                                    </div>
                                </div>
                                <button type="button" id="saveProfileEmailBtn" class="btn btn-primary"><?php echo te('profile.account.email_save'); ?></button>
                            </div>

                            <?php if ($localeCardOn) : ?>
                            <div class="ms-card" id="languageCard">
                                <h3 class="ms-card__title"><?php echo te('profile.account.language_title'); ?></h3>
                                <p class="ms-card__desc"><?php echo te('profile.account.language_desc'); ?></p>
                                <div class="mb-3">
                                    <label class="form-label" for="languageSelect"><?php echo te('profile.account.language_label'); ?></label>
                                    <select class="form-select w-auto" id="languageSelect">
                                        <option value=""<?php echo $localeCurrent === '' ? ' selected' : ''; ?>><?php echo te('profile.account.language_follow'); ?></option>
<?php foreach ($localeChoices as $localeCode) : ?>
                                        <option value="<?php echo htmlspecialchars($localeCode, ENT_QUOTES, 'UTF-8'); ?>"<?php echo $localeCurrent === $localeCode ? ' selected' : ''; ?>><?php echo htmlspecialchars(i18nSupportedLocales()[$localeCode] ?? $localeCode, ENT_QUOTES, 'UTF-8'); ?></option>
<?php endforeach; ?>
                                    </select>
                                </div>
                                <button type="button" id="saveLanguageBtn" class="btn btn-primary"><?php echo te('profile.account.language_save'); ?></button>
                            </div>
                            <?php endif; ?>

                        </section>

                        <section class="ms-settings__section" id="settings-addresses">
                            <h2 class="ms-settings__section-title"><?php echo te('profile.section.addresses'); ?></h2>
                            <p class="ms-settings__section-lede"><?php echo te('profile.section.addresses_lede'); ?></p>

                            <div class="ms-card">
                                <h3 class="ms-card__title"><?php echo te('profile.addresses.sticky_title'); ?></h3>
                                <p class="ms-card__desc"><?php echo te('profile.addresses.sticky_desc', ['max' => 10]); ?><?php if ($referralBonusSlots > 0) : ?> <?php echo te('profile.addresses.sticky_bonus', ['count' => (int) $referralBonusSlots]); ?><?php endif; ?></p>
                                <div class="d-flex align-items-center mb-2 flex-wrap">
                                    <div class="input-group" style="max-width:420px;">
                                        <input id="personalLocal" class="form-control" placeholder="<?php echo te('profile.addresses.local_part_placeholder'); ?>" aria-label="<?php echo te('profile.addresses.local_part_label'); ?>" />
                                        <span class="input-group-text">@<?php echo htmlspecialchars($config['email']['domain']); ?></span>
                                    </div>
                                    <button type="button" id="createPersonalBtn" class="btn btn-primary btn-sm btn-create-personal ms-3"><?php echo te('profile.addresses.create'); ?></button>
                                    <div id="personalMsg" style="margin-left:10px; color:#9ecbff; margin-top:6px;"></div>
                                </div>
                                <div>
                                    <span id="personalCounterLabel" class="text-muted"><?php echo te('profile.addresses.counter_label'); ?></span>
                                    <span id="personalCounterBadge" class="badge bg-secondary ms-2">0/10</span>
                                </div>
                                <div id="personalList" class="mt-3"></div>
                                <div id="personalCooldown" class="mt-3 d-none">
                                    <h4 class="ms-card__subtitle"><?php echo te('profile.addresses.cooldown_title'); ?></h4>
                                    <p class="form-text text-muted"><?php echo te('profile.addresses.cooldown_note', ['months' => (int)($config['address_cooldown']['months'] ?? 6), 'max' => (int)($config['address_cooldown']['max_per_user'] ?? 30)]); ?></p>
                                    <div id="personalCooldownList"></div>
                                </div>
                                <div id="personalCreateProNote" class="form-text text-muted d-none"><?php echo te('profile.addresses.create_pro_note'); ?></div>
                                <div id="personalFeedProNote" class="form-text text-muted d-none"><?php echo te('profile.addresses.feed_pro_note'); ?></div>
                            </div>

                            <div class="ms-card">
                                <h3 class="ms-card__title"><?php echo te('profile.hold.title'); ?></h3>
                                <?php $msHoldDays = (int)($config['retention_hold']['days'] ?? 30); $msHoldMax = (int)($config['retention_hold']['max_per_year'] ?? 4); ?>
                                <p class="ms-card__desc"><?php echo te('profile.hold.desc', ['min_days' => 1, 'max_days' => 7, 'hold_days' => $msHoldDays, 'hold_max' => $msHoldMax]); ?></p>
                                <div class="d-flex align-items-center flex-wrap">
                                    <select id="ttlSelect" class="form-select w-auto"></select>
                                    <div id="ttlMsg" style="margin-left:10px; color:#9ecbff;"></div>
                                    <div id="ttlHoldConfirm" class="d-none ms-3">
                                        <span id="ttlHoldConfirmText" class="text-muted me-2"></span>
                                        <button type="button" id="ttlHoldStartBtn" class="btn btn-sm btn-primary me-1"><?php echo te('profile.hold.start'); ?></button>
                                        <button type="button" id="ttlHoldCancelBtn" class="btn btn-sm btn-outline-secondary"><?php echo te('profile.common.cancel'); ?></button>
                                    </div>
                                </div>
                                <div id="ttlHoldNote" class="form-text text-muted mt-2 d-none"></div>
                                <div id="ttlProNote" class="form-text text-muted d-none"><?php echo te('profile.hold.pro_note', ['hours' => 24, 'min_days' => 1, 'max_days' => 7]); ?></div>
                            </div>
                        </section>

                        <section class="ms-settings__section" id="settings-automation">
                            <h2 class="ms-settings__section-title"><?php echo te('profile.section.automation'); ?></h2>
                            <p class="ms-settings__section-lede"><?php echo te('profile.automation.lede'); ?></p>

                            <div class="ms-card">
                                <h3 class="ms-card__title"><?php echo te('profile.webhooks.title'); ?></h3>
                                <p class="ms-card__desc"><?php echo te('profile.webhooks.desc'); ?></p>
                                <div class="row">
                                    <div class="col-md-6">
                                        <label class="form-label"><?php echo te('profile.webhooks.name_label'); ?></label>
                                        <input id="whName" class="form-control" placeholder="<?php echo te('profile.webhooks.name_placeholder_pushover'); ?>" />
                                    </div>
                                    <div class="col-md-6">
                                        <label class="form-label"><?php echo te('profile.webhooks.kind_label'); ?></label>
                                        <select id="whKind" class="form-select">
                                            <option value="generic"><?php echo te('profile.webhooks.kind_generic'); ?></option>
                                            <option value="pushover"><?php echo te('profile.webhooks.kind_pushover'); ?></option>
                                        </select>
                                    </div>
                                </div>
                                <div class="mb-2 mt-2">
                                    <label class="form-label"><?php echo te('profile.webhooks.url_label'); ?></label>
                                    <input id="whUrl" class="form-control" placeholder="https://example.com/webhook" />
                                </div>
                                <div class="mb-2">
                                    <label class="form-label"><?php echo te('profile.webhooks.config_label'); ?></label>
                                    <input id="whConfig" class="form-control" placeholder='{"token":"...","user":"..."}' />
                                    <div class="form-text"><?php echo tHtml('profile.webhooks.config_help', [], ['code' => '<code>', 'code_end' => '</code>', 'example' => '<code>{"headers":{"Authorization":"Bearer ..."}}</code>']); ?></div>
                                </div>
                                <div class="mb-2">
                                    <label class="form-label"><?php echo te('profile.webhooks.secret_label'); ?></label>
                                    <input id="whSecret" class="form-control" placeholder="<?php echo te('profile.webhooks.secret_placeholder'); ?>" />
                                    <div class="form-text"><?php echo tHtml('profile.webhooks.secret_help', [], ['code' => '<code>', 'code_end' => '</code>']); ?></div>
                                </div>
                                <div class="mb-2">
                                    <button id="whCreateBtn" class="btn btn-primary"><?php echo te('profile.webhooks.create_btn'); ?></button>
                                </div>
                                <div id="whProNote" class="form-text text-muted d-none"><?php echo te('profile.webhooks.pro_note'); ?></div>
                                <div id="whMsg" class="mt-2"></div>

                                <h4 class="ms-card__subtitle"><?php echo te('profile.webhooks.list_title'); ?></h4>
                                <div id="webhookList"></div>
                            </div>

                            <div class="ms-card">
                                <h3 class="ms-card__title"><?php echo te('profile.feeds.title'); ?></h3>
                                <p class="ms-card__desc"><?php echo tHtml('profile.feeds.desc', [], ['strong' => '<strong>', 'strong_end' => '</strong>']); ?></p>
                                <div class="input-group">
                                    <input type="text" id="feedUrlInput" class="form-control" placeholder="<?php echo te('profile.feeds.url_loading'); ?>" readonly />
                                    <div class="btn-group btn-group-sm" role="group" aria-label="<?php echo te('profile.feeds.actions_label'); ?>">
                                        <button id="copyFeedToken" class="btn btn-sm btn-outline-secondary"><?php echo te('profile.feeds.copy'); ?></button>
                                        <button id="openFeedBtn" class="btn btn-sm btn-outline-secondary"><?php echo te('profile.feeds.open'); ?></button>
                                        <button id="regenFeedToken" class="btn btn-sm btn-danger"><?php echo te('profile.feeds.regenerate'); ?></button>
                                    </div>
                                </div>
                                <div class="form-text"><?php echo te('profile.feeds.help'); ?></div>
                                <div id="feedProNote" class="form-text text-muted d-none"><?php echo te('profile.feeds.pro_note'); ?></div>
                            </div>

                            <div class="ms-card">
                                <h3 class="ms-card__title"><?php echo te('profile.digest.title'); ?></h3>
                                <p class="ms-card__desc"><?php echo te('profile.digest.desc'); ?></p>
                                <div class="form-check form-switch">
                                    <input class="form-check-input" type="checkbox" id="digestEnabled" />
                                    <label class="form-check-label" for="digestEnabled"><?php echo te('profile.digest.enable'); ?></label>
                                </div>
                                <div class="mt-3">
                                    <label class="form-label"><?php echo te('profile.digest.frequency_label'); ?></label>
                                    <select id="digestFrequency" class="form-select" style="width:150px;">
                                    </select>
                                </div>
                                <div class="mt-3 d-flex flex-wrap" style="gap:12px; align-items:center;">
                                    <div>
                                        <label class="form-label mb-1"><?php echo te('profile.digest.hour_label'); ?></label>
                                        <select id="digestHour" class="form-select" style="width:120px;"></select>
                                    </div>
                                    <div>
                                        <label class="form-label mb-1"><?php echo te('profile.digest.tz_label'); ?></label>
                                        <select id="digestTz" class="form-select" style="min-width:220px;"></select>
                                    </div>
                                </div>
                                <div id="digestNote" class="form-text text-muted"><?php echo te('profile.digest.note', ['hours' => 24, 'days' => 1]); ?></div>
                                <div class="mt-2 alert alert-info p-2" style="font-size:0.95rem;">
                                    <?php echo tHtml('profile.digest.tip', ['domain' => $config['email']['domain']], ['strong' => '<strong>', 'strong_end' => '</strong>']); ?>
                                </div>
                            </div>
                        </section>

                        <section class="ms-settings__section" id="settings-security">
                            <h2 class="ms-settings__section-title"><?php echo te('profile.section.security'); ?></h2>
                            <p class="ms-settings__section-lede"><?php echo te('profile.security.lede'); ?></p>

                            <div class="ms-card" id="staySignedInCard">
                                <h3 class="ms-card__title"><?php echo te('profile.security.stay_title'); ?></h3>
                                <p class="ms-card__desc"><?php echo te('profile.security.stay_desc', ['max_days' => PRO_REMEMBER_MAX_AGE_DAYS]); ?></p>
                                <div id="staySignedInAlert"></div>
                                <p id="staySignedInUnavailable" class="text-muted d-none"><?php echo te('profile.security.not_available'); ?></p>
                                <div id="staySignedInControls" class="d-none">
                                    <div class="mb-3">
                                        <label class="form-label" for="staySignedInSelect"><?php echo te('profile.security.stay_select_label'); ?></label>
                                        <select id="staySignedInSelect" class="form-select" style="max-width:260px;">
                                            <option value="0"><?php echo te('profile.security.stay_opt_session'); ?></option>
<?php foreach (proRememberAllowedDays() as $stayDays): ?>
                                            <option value="<?php echo (int) $stayDays; ?>"><?php echo te($stayDays === 1 ? 'profile.security.stay_opt_one' : 'profile.security.stay_opt_other', ['count' => $stayDays]); ?></option>
<?php endforeach; ?>
                                        </select>
                                        <div class="form-text"><?php echo te('profile.security.stay_help'); ?></div>
                                    </div>
                                    <button type="button" id="staySignedInSaveBtn" class="btn btn-secondary"><?php echo te('profile.security.save'); ?></button>

                                    <h4 class="ms-card__subtitle mt-4"><?php echo te('profile.security.stay_devices_title'); ?></h4>
                                    <p class="form-text"><?php echo te('profile.security.stay_devices_help'); ?></p>
                                    <p id="staySignedInEmpty" class="text-muted d-none"><?php echo te('profile.security.stay_none'); ?></p>
                                    <ul id="staySignedInList" class="list-group mb-2"></ul>
                                    <button type="button" id="staySignedInRevokeOthersBtn" class="btn btn-sm btn-outline-danger d-none"><?php echo te('profile.security.stay_remove_others'); ?></button>
                                </div>
                            </div>

                            <!-- Connected apps: apps connected through the OAuth
                                 consent page (#331) and personal access tokens for
                                 the MCP server (mcp_tokens.php, #320). A token value
                                 is rendered once, from the create response, and never
                                 fetched again — nothing on the server can show it a
                                 second time, so a lost token is revoked and replaced.
                                 Both groups are filled from mcp_token_list and told
                                 apart by its is_oauth flag; an app's name is its own
                                 (attacker-controlled) so it is inserted with .text(),
                                 never as markup. -->
                            <div class="ms-card" id="connectedAppsCard">
                                <h3 class="ms-card__title"><?php echo te('profile.apps.title'); ?></h3>
                                <p class="ms-card__desc"><?php echo te($mcpSignInAvailable ? 'profile.apps.desc_oauth' : 'profile.apps.desc_tokens'); ?></p>
<?php if (!$mcpTokensAvailable): ?>
                                <p class="text-muted" id="connectedAppsUnavailable"><?php echo te('profile.security.not_available'); ?></p>
<?php else: ?>
                                <div id="connectedAppsAlert"></div>

                                <p id="connectedAppsGrantsEmpty" class="text-muted d-none"><?php echo te($mcpSignInAvailable ? 'profile.apps.grants_empty_oauth' : 'profile.apps.grants_empty_tokens'); ?></p>
                                <ul id="connectedAppsGrantList" class="list-group mb-2"></ul>

                                <h4 class="ms-card__subtitle mt-4"><?php echo te('profile.apps.tokens_title'); ?></h4>
                                <p class="form-text"><?php echo te('profile.apps.tokens_help'); ?></p>

                                <div class="mb-3">
                                    <label class="form-label" for="connectedAppsName"><?php echo te('profile.apps.name_label'); ?></label>
                                    <input type="text" class="form-control" id="connectedAppsName" maxlength="64" placeholder="<?php echo te('profile.apps.name_placeholder'); ?>" style="max-width:320px;">
                                </div>
                                <div class="mb-3">
                                    <label class="form-label" for="connectedAppsScope"><?php echo te('profile.apps.access_label'); ?></label>
                                    <select id="connectedAppsScope" class="form-select" style="max-width:320px;">
                                        <option value="read" selected><?php echo te('profile.apps.scope_read'); ?></option>
                                        <option value="read,write"><?php echo te('profile.apps.scope_write'); ?></option>
                                    </select>
                                    <div class="form-text"><?php echo te('profile.apps.access_help'); ?></div>
                                </div>
                                <div class="mb-3">
                                    <label class="form-label" for="connectedAppsExpiry"><?php echo te('profile.apps.expires_label'); ?></label>
                                    <select id="connectedAppsExpiry" class="form-select" style="max-width:320px;">
<?php foreach (mcpTokenExpiryChoices() as $expiryDays): ?>
                                        <option value="<?php echo (int) $expiryDays; ?>"<?php echo $expiryDays === 0 ? ' selected' : ''; ?>><?php echo $expiryDays === 0 ? te('profile.apps.expires_never') : te('profile.apps.expires_after', ['days' => $expiryDays]); ?></option>
<?php endforeach; ?>
                                    </select>
                                </div>
                                <button type="button" id="connectedAppsCreateBtn" class="btn btn-secondary"><?php echo te('profile.apps.create_btn'); ?></button>
                                <div id="connectedAppsProNote" class="form-text text-muted d-none"><?php echo te('profile.apps.pro_note'); ?></div>

                                <div id="connectedAppsNewToken" class="d-none mt-3">
                                    <div class="alert alert-warning mb-2">
                                        <?php echo tHtml('profile.apps.token_once', [], ['strong' => '<strong>', 'strong_end' => '</strong>']); ?>
                                    </div>
                                    <div class="d-flex align-items-center flex-wrap" style="gap:8px;">
                                        <code id="connectedAppsNewTokenValue" style="word-break:break-all;"></code>
                                        <button type="button" id="connectedAppsCopyBtn" class="btn btn-sm btn-outline-secondary"><?php echo te('profile.feeds.copy'); ?></button>
                                    </div>
                                </div>

                                <p id="connectedAppsEmpty" class="text-muted d-none"><?php echo te('profile.apps.tokens_empty'); ?></p>
                                <ul id="connectedAppsList" class="list-group mb-2"></ul>

                                <!-- How to connect (#324, #331 step 6). The lead
                                     depends on the same switch mcp.php advertises
                                     the flow on: with OAuth on, adding the endpoint
                                     and signing in is the way in, and the copyable
                                     examples below are the token alternative for a
                                     client that only takes a header. With OAuth off
                                     the token wording is all there is — never a
                                     sign-in that cannot happen. Anything the client
                                     can read leaves Mail Shield for whoever runs
                                     that client, so the line that says so sits with
                                     them. -->
<?php /* The endpoint goes into these sentences as a placeholder, never as part of a catalog value. */ ?>
                                <h4 class="ms-card__subtitle mt-4"><?php echo te('profile.apps.connect_title'); ?></h4>
<?php if ($mcpSignInAvailable): ?>
                                <p class="form-text"><?php echo tHtml('profile.apps.connect_oauth', ['endpoint' => $mcpEndpoint], ['code' => '<code>', 'code_end' => '</code>']); ?></p>
                                <p class="form-text"><?php echo te('profile.apps.connect_header'); ?></p>
<?php else: ?>
                                <p class="form-text"><?php echo tHtml('profile.apps.connect_tokens', ['endpoint' => $mcpEndpoint], ['code' => '<code>', 'code_end' => '</code>']); ?></p>
<?php endif; ?>
                                <p class="form-text mb-1"><?php echo te('profile.apps.client_claude_code'); ?></p>
                                <pre class="p-2 border rounded mb-3" style="white-space:pre-wrap; word-break:break-word;"><code>claude mcp add --transport http mailshield <?php echo htmlspecialchars($mcpEndpoint, ENT_QUOTES, 'UTF-8'); ?> --header "Authorization: Bearer &lt;token&gt;"</code></pre>
                                <p class="form-text mb-1"><?php echo tHtml('profile.apps.client_claude_desktop', [], ['code' => '<code>', 'code_end' => '</code>']); ?></p>
                                <pre class="p-2 border rounded mb-0" style="white-space:pre-wrap; word-break:break-word;"><code><?php echo htmlspecialchars($mcpDesktopConfig, ENT_QUOTES, 'UTF-8'); ?></code></pre>
                                <p class="form-text"><?php echo tHtml('profile.apps.connect_replace', ['placeholder' => '<token>'], ['code' => '<code>', 'code_end' => '</code>']); ?></p>
<?php endif; ?>
                            </div>

                            <div class="ms-card">
                                <h3 class="ms-card__title"><?php echo te('profile.twofa.title'); ?></h3>
                                <p class="ms-card__desc"><?php echo te('profile.twofa.desc'); ?></p>
                                <div id="twoFactorSection">
                                    <p id="tfaStatusLine" class="mb-2"><?php echo te('profile.twofa.status_loading'); ?></p>
                                    <p class="form-text"><?php echo te('profile.twofa.help_password'); ?></p>
                                    <p class="form-text"><?php echo te('profile.twofa.help_lost'); ?></p>
                                    <div id="tfaNoPasswordNote" class="alert alert-info d-none">
                                        <?php echo tHtml('profile.twofa.no_password', [], ['link' => '<a href="#proPassword">', 'link_end' => '</a>']); ?>
                                    </div>
                                    <div id="tfaAlert"></div>

                                    <div id="tfaDisabledState" class="d-none">
                                        <button type="button" id="tfaEnableBtn" class="btn btn-primary"><?php echo te('profile.twofa.enable_btn'); ?></button>
                                    </div>

                                    <div id="tfaEnrollStep" class="d-none">
                                        <p><?php echo te('profile.twofa.scan'); ?></p>
                                        <div id="tfaQrContainer" class="mb-2"></div>
                                        <details class="mb-3">
                                            <summary style="cursor:pointer;"><?php echo te('profile.twofa.cant_scan'); ?></summary>
                                            <div class="mt-2 d-flex align-items-center flex-wrap" style="gap:8px;">
                                                <code id="tfaManualKey"></code>
                                                <button type="button" id="tfaCopyKeyBtn" class="btn btn-sm btn-outline-secondary"><?php echo te('profile.feeds.copy'); ?></button>
                                            </div>
                                        </details>
                                        <div class="mb-2">
                                            <label class="form-label" for="tfaCodeInput"><?php echo te('profile.twofa.code_label'); ?></label>
                                            <input type="text" class="form-control" id="tfaCodeInput" inputmode="numeric" autocomplete="one-time-code" maxlength="6" pattern="[0-9]*" style="max-width:160px;">
                                        </div>
                                        <button type="button" id="tfaConfirmBtn" class="btn btn-primary"><?php echo te('profile.twofa.confirm_btn'); ?></button>
                                        <button type="button" id="tfaCancelEnrollBtn" class="btn btn-link"><?php echo te('profile.common.cancel'); ?></button>
                                    </div>

                                    <div id="tfaRecoveryCodesBox" class="d-none">
                                        <div class="alert alert-warning">
                                            <?php echo tHtml('profile.twofa.recovery_once', [], ['strong' => '<strong>', 'strong_end' => '</strong>']); ?>
                                        </div>
                                        <pre id="tfaRecoveryCodesList" class="p-3 border rounded" style="white-space:pre-wrap; word-break:break-word;"></pre>
                                        <div class="mb-2">
                                            <button type="button" id="tfaCopyRecoveryBtn" class="btn btn-sm btn-outline-secondary"><?php echo te('profile.twofa.copy_all'); ?></button>
                                            <button type="button" id="tfaDownloadRecoveryBtn" class="btn btn-sm btn-outline-secondary"><?php echo te('profile.twofa.download'); ?></button>
                                        </div>
                                        <div class="form-check mb-2">
                                            <input class="form-check-input" type="checkbox" id="tfaSavedCodesCheck">
                                            <label class="form-check-label" for="tfaSavedCodesCheck"><?php echo te('profile.twofa.saved_check'); ?></label>
                                        </div>
                                        <button type="button" id="tfaCloseRecoveryBtn" class="btn btn-primary" disabled><?php echo te('profile.twofa.done'); ?></button>
                                    </div>

                                    <div id="tfaEnabledState" class="d-none">
                                        <div id="tfaLowCodesWarning" class="alert alert-warning d-none">
                                            <?php echo tHtml('profile.twofa.low_codes', [], ['count' => '<span id="tfaCodesLeftCount"></span>']); ?>
                                            <button type="button" id="tfaRegenBtn" class="btn btn-sm btn-warning ms-2"><?php echo te('profile.twofa.regen_btn'); ?></button>
                                        </div>
                                        <button type="button" id="tfaDisableBtn" class="btn btn-outline-danger"><?php echo te('profile.twofa.disable_btn'); ?></button>

                                        <div id="tfaTrustedDevicesSection" class="mt-4">
                                            <h4 class="ms-card__subtitle"><?php echo te('profile.twofa.trusted_title'); ?></h4>
                                            <p class="form-text"><?php echo te('profile.twofa.trusted_help', ['days' => $twofaTrustedDays]); ?></p>
                                            <div id="tfaTrustedDevicesAlert"></div>
                                            <p id="tfaTrustedDevicesEmpty" class="text-muted d-none"><?php echo te('profile.twofa.trusted_none'); ?></p>
                                            <ul id="tfaTrustedDevicesList" class="list-group mb-2"></ul>
                                            <button type="button" id="tfaRevokeAllDevicesBtn" class="btn btn-sm btn-outline-danger d-none"><?php echo te('profile.twofa.revoke_all'); ?></button>
                                        </div>
                                    </div>

                                    <div id="tfaRegenForm" class="d-none mt-2">
                                        <label class="form-label" for="tfaRegenCodeInput"><?php echo te('profile.twofa.regen_label'); ?></label>
                                        <input type="text" class="form-control mb-2" id="tfaRegenCodeInput" inputmode="numeric" autocomplete="one-time-code" maxlength="6" pattern="[0-9]*" style="max-width:160px;">
                                        <button type="button" id="tfaRegenConfirmBtn" class="btn btn-primary btn-sm"><?php echo te('profile.twofa.generate'); ?></button>
                                        <button type="button" id="tfaRegenCancelBtn" class="btn btn-link btn-sm"><?php echo te('profile.common.cancel'); ?></button>
                                    </div>

                                    <div id="tfaDisableForm" class="d-none mt-2">
                                        <div id="tfaDisablePasswordField" class="mb-2">
                                            <label class="form-label" for="tfaDisablePasswordInput"><?php echo te('profile.twofa.password_label'); ?></label>
                                            <!-- The width constraint sits on the wrapper, not the
                                                 field: the toggle is positioned against the wrapper,
                                                 so the two have to be the same box. -->
                                            <div class="ms-password-field" style="max-width:260px;">
                                                <input type="password" class="form-control" id="tfaDisablePasswordInput">
                                                <button type="button" class="ms-password-toggle" data-target="tfaDisablePasswordInput" aria-label="<?php echo te('profile.password.show'); ?>" aria-pressed="false"><i class="fas fa-eye" aria-hidden="true"></i></button>
                                            </div>
                                        </div>
                                        <button type="button" id="tfaDisableConfirmBtn" class="btn btn-danger btn-sm"><?php echo te('profile.twofa.disable_btn'); ?></button>
                                        <button type="button" id="tfaDisableCancelBtn" class="btn btn-link btn-sm"><?php echo te('profile.common.cancel'); ?></button>
                                    </div>
                                </div>
                            </div>

                            <div class="ms-card">
                                <h3 class="ms-card__title"><?php echo te('profile.password.title'); ?></h3>
                                <p class="ms-card__desc"><?php echo te('profile.password.desc'); ?></p>
                                <!-- Current-password field removed: users can change password without supplying previous password -->
                                <div class="mb-3">
                                    <label class="form-label"><?php echo te('profile.password.new_label'); ?></label>
                                    <div class="ms-password-field">
                                        <input type="password" class="form-control" id="proPassword" />
                                        <button type="button" class="ms-password-toggle" data-target="proPassword" aria-label="<?php echo te('profile.password.show'); ?>" aria-pressed="false"><i class="fas fa-eye" aria-hidden="true"></i></button>
                                    </div>
                                </div>
                                <div class="mb-3">
                                    <label class="form-label"><?php echo te('profile.password.confirm_label'); ?></label>
                                    <div class="ms-password-field">
                                        <input type="password" class="form-control" id="proPasswordConfirm" />
                                        <button type="button" class="ms-password-toggle" data-target="proPasswordConfirm" aria-label="<?php echo te('profile.password.show'); ?>" aria-pressed="false"><i class="fas fa-eye" aria-hidden="true"></i></button>
                                    </div>
                                </div>
                                <button type="button" id="saveProfilePasswordBtn" class="btn btn-secondary"><?php echo te('profile.password.set_btn'); ?></button>
                            </div>
                        </section>

                        <section class="ms-settings__section" id="settings-agent">
                            <h2 class="ms-settings__section-title"><?php echo te('profile.section.agent'); ?></h2>
                            <p class="ms-settings__section-lede"><?php echo te('profile.agent.lede'); ?></p>

                            <div class="ms-card">
                                <h3 class="ms-card__title"><?php echo te('profile.agent.title'); ?></h3>
                                <p class="ms-card__desc"><?php echo te('profile.agent.desc'); ?></p>
                                <button type="button" id="rotateSigningKeysBtn" class="btn btn-primary"><?php echo te('profile.agent.rotate_btn'); ?></button>
                                <div id="signingKeysProNote" class="form-text text-muted d-none"><?php echo te('profile.agent.pro_note'); ?></div>
                            </div>
                        </section>

                        <section class="ms-settings__section" id="settings-delete">
                            <h2 class="ms-settings__section-title"><?php echo te('profile.section.delete'); ?></h2>

                            <div class="ms-card">
                                <p class="ms-card__desc"><?php echo te('profile.delete.desc_permanent'); ?></p>
                                <p class="ms-card__desc"><?php echo te('profile.delete.desc_email'); ?></p>
<?php if ($deleteNotice !== '') : ?>
                                <p class="ms-card__desc" id="deleteSubscriptionNotice"><strong><?php echo htmlspecialchars($deleteNotice); ?></strong></p>
<?php endif; ?>
                                <button type="button" id="deleteAccountBtn" class="btn btn-danger"><?php echo te('profile.delete.btn'); ?></button>
                            </div>
                        </section>
                    </form>
                </div>
            </div>
        </main>
    </div>

    <script src="https://cdn.jsdelivr.net/npm/jquery@3.7.1/dist/jquery.min.js"></script>
    <?php require __DIR__ . '/partials/app_locale_js.php'; ?>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
    <!-- NOTE: app.js is intentionally NOT included here to avoid auto-refresh email polling -->
<?php
// The scripts' own strings (partials/i18n_js.php, read by msT() below): the groups of
// profile.* keys the cards' scripts use, and the four expiry-line texts the app pages use
// (app.common.expiry_*). profile.apps.* is listed key group by key group: its sentences
// are drawn on the server, both OAuth branches of "How to connect" among them, and with
// OAuth off the page must not carry the sign-in wording at all, not even in this JSON.
$msI18nJs = [
    'profile.common.', 'profile.account.', 'profile.addresses.', 'profile.hold.', 'profile.automation.',
    'profile.webhooks.', 'profile.feeds.', 'profile.digest.', 'profile.security.', 'profile.twofa.',
    'profile.password.', 'profile.agent.', 'profile.delete.',
    'profile.apps.scope_', 'profile.apps.used_', 'profile.apps.expiry_', 'profile.apps.grant_meta', 'profile.apps.token_meta',
    'profile.apps.connected_app', 'profile.apps.token_default_name', 'profile.apps.revoke', 'profile.apps.name_required',
    'profile.apps.created', 'profile.apps.error_create',
    'app.common.expiry_',
];
require __DIR__ . '/partials/i18n_js.php';
?>
    <script>
        // msT(key, fallback, params): a string of this page's language from the JSON
        // above, or the English fallback; {name} placeholders are filled in. Exactly as
        // documentaion/I18N.md section 4. The value is plain text: put it in with
        // .text() / textContent, or run it through escapeHtml() when it goes into HTML.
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

        // One message in the alert area at the top of the settings. The text is set as text,
        // never as HTML: it may be a server message or an app-supplied string.
        function profileAlert(type, text) {
            $('#proProfileAlert').empty().append($('<div class="alert"></div>').addClass('alert-' + type).text(text));
        }

        // On page load, fetch profile and populate (reuse same endpoints)
        $(function(){
            profileAlert('info', msT('profile.common.loading', 'Loading profile...'));
<?php if ($referralOn && $referralCode !== null) : ?>
            // Invite friends: copy the link (epic #387 step 8). The button
            // says "Copied" for 2 s; with no clipboard API the input's text
            // is selected so the visitor can copy it by hand. No alert().
            (function () {
                var btn = document.getElementById('referralCopyBtn');
                var input = document.getElementById('referralLinkInput');
                if (!btn || !input) return;
                var timer = null;
                function flash() {
                    btn.textContent = msT('profile.account.invite_copied', 'Copied');
                    clearTimeout(timer);
                    timer = setTimeout(function () { btn.textContent = msT('profile.account.invite_copy', 'Copy link'); }, 2000);
                }
                function selectInput() {
                    input.focus();
                    input.select();
                    input.setSelectionRange(0, input.value.length);
                }
                btn.addEventListener('click', function () {
                    if (navigator.clipboard && navigator.clipboard.writeText) {
                        navigator.clipboard.writeText(input.value).then(flash, selectInput);
                    } else {
                        selectInput();
                    }
                });
            })();
<?php endif; ?>


            // Assume Pro until get_profile says otherwise, so nothing gets disabled/shown
            // before we actually know the account tier (avoids a flash of the wrong state,
            // and matches today's reality where existing accounts are Pro).
            var isProAccount = true;

            // Whether the account has any webhook at all (#251 step 5), rendered
            // server-side. This is the existence check, not any hook's paused
            // state, and it is not the address's own pause — that comes per row
            // from list_personal. It is kept in step with the webhook list
            // afterwards, so creating or deleting the account's last webhook on
            // this page shows or hides the address controls without a reload.
            var hasAnyWebhook = <?php echo $hasAnyWebhook ? 'true' : 'false'; ?>;

            // Whether the routing schema is in place, also rendered server-side.
            // With it off the page renders no checkboxes and no row control, and
            // says why under the webhook list.
            var hookRoutingAvailable = <?php echo $hookRoutingAvailable ? 'true' : 'false'; ?>;

            // The two lists the page renders from, shared because each one's
            // markup embeds the other's state: a hook's "Triggers for" group
            // lists the personal addresses, and each of those rows shows the
            // address' pause hint. Either arriving alone re-renders both.
            var personalAddresses = [];
            var lastWebhooks = [];

            // Rendered from $accountProExpiresAt above: true for a Pro account
            // with an end date, i.e. one that can still extend with a voucher.
            var proHasExpiry = <?php echo $accountProExpiresAt !== null ? 'true' : 'false'; ?>;

            // Gray out the Pro-only sections for Regular accounts. Called once, from the
            // get_profile callback below, before anything else on the page runs its own
            // (independent) load calls.
            function applyProGating(isPro) {
                isProAccount = isPro;
                if (isPro) {
                    // A time-limited Pro account (trial or voucher) keeps the
                    // voucher field so it can extend; lifetime Pro has no use for it.
                    $('#upgradeToProSection').toggleClass('d-none', !proHasExpiry);
                    return;
                }
                $('#upgradeToProSection').removeClass('d-none');

                // Default lifetime: fixed to 1 day for Regular
                $('#ttlSelect').prop('disabled', true);
                $('#ttlProNote').removeClass('d-none');

                // Digest emails: Pro-only regardless of TTL
                $('#digestEnabled').prop('checked', false).prop('disabled', true);
                $('#digestFrequency, #digestHour, #digestTz').prop('disabled', true);
                $('#digestNote').text(msT('profile.digest.pro_required', 'Digest emails require a Pro account.'));

                // Personal addresses: creation is Pro-only (list/delete stay available)
                $('#personalLocal').prop('disabled', true);
                $('#createPersonalBtn').prop('disabled', true);
                $('#personalCreateProNote').removeClass('d-none');

                // Per-address RSS feeds (#162): Pro-only. Rows rendered before this
                // ran are caught here; rows rendered after it read isProAccount.
                // Deleting an address stays enabled either way.
                $('.ms-address-row__feed').prop('disabled', true);
                $('#personalFeedProNote').removeClass('d-none');

                // Per-address hook control (#251 step 5): same Pro-only rule,
                // same two paths — rows already in the DOM are caught here,
                // later ones read isProAccount. The per-hook address checkboxes
                // are built by renderWebhooks(), which reads isProAccount too.
                $('.ms-address-row__hooks').prop('disabled', true);
                $('.ms-hook-routing input').prop('disabled', true);

                // Webhooks
                $('#whName, #whKind, #whUrl, #whConfig, #whSecret, #whCreateBtn').prop('disabled', true);
                $('#whProNote').removeClass('d-none');

                // Client signing keys
                $('#rotateSigningKeysBtn').prop('disabled', true);
                $('#signingKeysProNote').removeClass('d-none');

                // Pro RSS Feed
                $('#copyFeedToken, #openFeedBtn, #regenFeedToken').prop('disabled', true);
                $('#feedProNote').removeClass('d-none');

                // Connected apps (access tokens): creating one is Pro-only,
                // like every other way of wiring an integration up. Revoking is
                // deliberately left enabled — taking a credential away must
                // keep working on a degraded account.
                $('#connectedAppsName, #connectedAppsScope, #connectedAppsExpiry, #connectedAppsCreateBtn').prop('disabled', true);
                $('#connectedAppsProNote').removeClass('d-none');
            }

            $('#redeemVoucherBtn').on('click', function(){
                var code = $.trim($('#voucherCodeInput').val() || '');
                var $msg = $('#voucherMsg');
                // Every message goes in as text: the error is the server's, in the page's language.
                var say = function (type, text) {
                    $msg.empty().append($('<div class="alert"></div>').addClass('alert-' + type).text(text));
                };
                if (!code) {
                    say('danger', msT('profile.account.voucher_enter', 'Enter a voucher code'));
                    return;
                }
                var $btn = $(this).prop('disabled', true);
                say('info', msT('profile.account.voucher_checking', 'Checking code...'));
                $.post('pro_profile.php', { action: 'upgrade_with_voucher', code: code }, function(res){
                    if (res && res.success) {
                        say('success', proHasExpiry ? msT('profile.account.voucher_extended', 'Pro extended! Reloading...') : msT('profile.account.voucher_upgraded', 'Upgraded to Pro! Reloading...'));
                        setTimeout(function(){ window.location.reload(); }, 1200);
                    } else {
                        $btn.prop('disabled', false);
                        say('danger', (res && res.error) ? res.error : msT('profile.account.voucher_failed', 'Could not redeem code'));
                    }
                }, 'json').fail(function(){
                    $btn.prop('disabled', false);
                    say('danger', msT('profile.common.network_error', 'Network error'));
                });
            });

            $('#saveProfileEmailBtn').on('click', function(e){
                e.preventDefault();
                var email = $('#proEmail').val();
                profileAlert('info', msT('profile.account.email_saving', 'Saving email...'));
                var currentPassword = $('#proCurrentPassword').val();
                $.post('pro_profile.php', { action: 'update_email', email: email, current_password: currentPassword }, function(res){
                    if (res && res.success) {
                        $('#proCurrentPassword').val('');
                        profileAlert('success', res.message || msT('profile.account.email_sent', 'Verification email sent. Please check your inbox.'));
                    } else {
                        profileAlert('danger', res && res.error ? res.error : msT('profile.account.email_failed', 'Failed to save email'));
                    }
                }, 'json').fail(function(){
                    profileAlert('danger', msT('profile.common.network_error', 'Network error'));
                });
            });

            // Language (the card exists only when the app is offered in more than one language).
            // The page reloads on success so everything on it, the server-rendered text included,
            // comes back in the chosen language.
            $('#saveLanguageBtn').on('click', function(e){
                e.preventDefault();
                var $btn = $(this).prop('disabled', true);
                profileAlert('info', msT('profile.account.language_saving', 'Saving language...'));
                $.post('pro_profile.php', { action: 'set_locale', locale: $('#languageSelect').val() }, function(res){
                    if (res && res.success) {
                        profileAlert('success', msT('profile.account.language_saved', 'Language saved. Reloading...'));
                        setTimeout(function(){ window.location.reload(); }, 600);
                    } else {
                        $btn.prop('disabled', false);
                        profileAlert('danger', res && res.error ? res.error : msT('profile.account.language_failed', 'Could not save the language'));
                    }
                }, 'json').fail(function(){
                    $btn.prop('disabled', false);
                    profileAlert('danger', msT('profile.common.network_error', 'Network error'));
                });
            });

            $('#saveProfilePasswordBtn').on('click', function(e){
                e.preventDefault();
                var password = $('#proPassword').val();
                var confirm = $('#proPasswordConfirm').val();
                profileAlert('info', msT('profile.password.saving', 'Saving password...'));
                $.post('pro_profile.php', { action: 'set_password', password: password, confirm: confirm }, function(res){
                    if (res && res.success) {
                        $('#proProfileAlert').empty();
                        $('#proPassword').val('');
                        $('#proPasswordConfirm').val('');
                        $('#saveProfilePasswordBtn')
                            .removeClass('btn-secondary')
                            .addClass('btn-success')
                            .text(msT('profile.password.sent_btn', 'Verification email sent'));
                    } else {
                        profileAlert('danger', res && res.error ? res.error : msT('profile.password.failed', 'Failed to set password'));
                    }
                }, 'json').fail(function(){
                    profileAlert('danger', msT('profile.common.network_error', 'Network error'));
                });
            });

            // Two-factor authentication (TOTP)
            function tfaAlert(type, msg) {
                $('#tfaAlert').empty().append($('<div>').addClass('alert alert-' + type).text(msg));
            }

            var tfaState = {};

            function tfaResetPanels() {
                $('#tfaDisabledState, #tfaEnrollStep, #tfaRecoveryCodesBox, #tfaEnabledState, #tfaRegenForm, #tfaDisableForm').addClass('d-none');
            }

            function tfaRenderStatus(st) {
                tfaState = st;
                tfaResetPanels();
                if (!st.has_password) {
                    $('#tfaNoPasswordNote').removeClass('d-none');
                } else {
                    $('#tfaNoPasswordNote').addClass('d-none');
                }

                if (st.enabled) {
                    var left = parseInt(st.recovery_codes_left || 0, 10);
                    var text = msT('profile.twofa.status_active', 'Active');
                    if (st.confirmed_at) {
                        var d = new Date(String(st.confirmed_at).replace(' ', 'T') + 'Z');
                        var dd = String(d.getUTCDate()).padStart(2, '0');
                        var mm = String(d.getUTCMonth() + 1).padStart(2, '0');
                        var yyyy = d.getUTCFullYear();
                        text = msT('profile.twofa.status_active_since', 'Active since {date}', { date: dd + '/' + mm + '/' + yyyy });
                    }
                    var codesLeft = left === 1 ? msT('profile.twofa.codes_one', '{count} recovery code left', { count: left }) : msT('profile.twofa.codes_other', '{count} recovery codes left', { count: left });
                    $('#tfaStatusLine').text(msT('profile.twofa.status_join', '{status} — {left}', { status: text, left: codesLeft }));
                    $('#tfaCodesLeftCount').text(left);
                    $('#tfaLowCodesWarning').toggleClass('d-none', left > 3);
                    $('#tfaEnabledState').removeClass('d-none');
                    tfaLoadTrustedDevices();
                } else if (st.pending) {
                    $('#tfaStatusLine').text(msT('profile.twofa.status_pending', 'Setup started, not yet confirmed'));
                    $('#tfaDisabledState').removeClass('d-none');
                } else {
                    $('#tfaStatusLine').text(msT('profile.twofa.status_disabled', 'Disabled'));
                    $('#tfaDisabledState').removeClass('d-none');
                }
            }

            function tfaLoadStatus() {
                $.post('pro_profile.php', { action: 'totp_status' }, function(res){
                    if (res && res.success) {
                        tfaRenderStatus(res);
                    } else {
                        $('#tfaStatusLine').text(msT('profile.twofa.status_failed', 'Could not load status'));
                    }
                }, 'json').fail(function(){
                    $('#tfaStatusLine').text(msT('profile.twofa.status_network', 'Network error loading status'));
                });
            }

            $('#tfaEnableBtn').on('click', function(){
                tfaAlert('info', msT('profile.twofa.starting', 'Starting setup...'));
                $.post('pro_profile.php', { action: 'totp_begin_enroll' }, function(res){
                    if (res && res.success) {
                        $('#tfaAlert').empty();
                        tfaResetPanels();
                        $('#tfaEnrollStep').removeClass('d-none');
                        if (res.qr_svg) {
                            // Server-rendered SVG derived from our own otpauth URI, not user input.
                            $('#tfaQrContainer').html(res.qr_svg);
                            $('#tfaEnrollStep details').prop('open', false);
                        } else {
                            $('#tfaQrContainer').empty().append($('<p>').addClass('text-muted').text(msT('profile.twofa.qr_unavailable', 'QR code unavailable — enter the key manually below.')));
                            $('#tfaEnrollStep details').prop('open', true);
                        }
                        $('#tfaManualKey').text(res.manual_key || '');
                        $('#tfaCodeInput').val('').trigger('focus');
                    } else {
                        tfaAlert('danger', (res && res.error) ? res.error : msT('profile.twofa.start_failed', 'Could not start setup'));
                    }
                }, 'json').fail(function(){ tfaAlert('danger', msT('profile.common.network_error', 'Network error')); });
            });

            $('#tfaCopyKeyBtn').on('click', function(){
                var key = ($('#tfaManualKey').text() || '').replace(/\s+/g, '');
                if (!key) return;
                navigator.clipboard && navigator.clipboard.writeText(key).catch(function(){
                    alert(msT('profile.feeds.copy_failed', 'Could not copy to clipboard'));
                });
            });

            $('#tfaCancelEnrollBtn').on('click', function(){
                $('#tfaEnrollStep').addClass('d-none');
                $('#tfaCodeInput').val('');
                $('#tfaManualKey').empty();
                $('#tfaQrContainer').empty();
                $('#tfaAlert').empty();
                tfaLoadStatus();
            });

            $('#tfaConfirmBtn').on('click', function(){
                var code = ($('#tfaCodeInput').val() || '').trim();
                if (!code) { tfaAlert('danger', msT('profile.twofa.enter_code', 'Enter the 6-digit code')); return; }
                tfaAlert('info', msT('profile.twofa.confirming', 'Confirming...'));
                $.post('pro_profile.php', { action: 'totp_confirm_enroll', code: code }, function(res){
                    if (res && res.success) {
                        $('#tfaAlert').empty();
                        $('#tfaEnrollStep').addClass('d-none');
                        $('#tfaCodeInput').val('');
                        $('#tfaManualKey').empty();
                        $('#tfaQrContainer').empty();
                        tfaShowRecoveryCodes(res.recovery_codes || []);
                    } else {
                        tfaAlert('danger', (res && res.error) ? res.error : msT('profile.twofa.confirm_failed', 'Could not confirm code'));
                    }
                }, 'json').fail(function(){ tfaAlert('danger', msT('profile.common.network_error', 'Network error')); });
            });

            function tfaShowRecoveryCodes(codes) {
                var $list = $('#tfaRecoveryCodesList').empty();
                codes.forEach(function(c){
                    $list.append(document.createTextNode(c + '\n'));
                });
                $('#tfaSavedCodesCheck').prop('checked', false);
                $('#tfaCloseRecoveryBtn').prop('disabled', true);
                $('#tfaRecoveryCodesBox').removeClass('d-none').data('codes', codes);
            }

            $('#tfaSavedCodesCheck').on('change', function(){
                $('#tfaCloseRecoveryBtn').prop('disabled', !this.checked);
            });

            $('#tfaCopyRecoveryBtn').on('click', function(){
                var codes = $('#tfaRecoveryCodesBox').data('codes') || [];
                if (!codes.length) return;
                navigator.clipboard && navigator.clipboard.writeText(codes.join('\n')).catch(function(){
                    alert(msT('profile.feeds.copy_failed', 'Could not copy to clipboard'));
                });
            });

            $('#tfaDownloadRecoveryBtn').on('click', function(){
                var codes = $('#tfaRecoveryCodesBox').data('codes') || [];
                if (!codes.length) return;
                var blob = new Blob([codes.join('\n') + '\n'], { type: 'text/plain' });
                var url = URL.createObjectURL(blob);
                var a = document.createElement('a');
                a.href = url;
                a.download = 'tempmail-recovery-codes.txt';
                document.body.appendChild(a);
                a.click();
                document.body.removeChild(a);
                setTimeout(function(){ URL.revokeObjectURL(url); }, 1000);
            });

            $('#tfaCloseRecoveryBtn').on('click', function(){
                $('#tfaRecoveryCodesBox').addClass('d-none').removeData('codes');
                $('#tfaRecoveryCodesList').empty();
                tfaLoadStatus();
            });

            $('#tfaRegenBtn').on('click', function(){
                $('#tfaRegenForm').removeClass('d-none');
                $('#tfaRegenCodeInput').val('').trigger('focus');
            });

            $('#tfaRegenCancelBtn').on('click', function(){
                $('#tfaRegenForm').addClass('d-none');
                $('#tfaRegenCodeInput').val('');
            });

            $('#tfaRegenConfirmBtn').on('click', function(){
                var code = ($('#tfaRegenCodeInput').val() || '').trim();
                if (!code) { tfaAlert('danger', msT('profile.twofa.enter_current', 'Enter a current code')); return; }
                tfaAlert('info', msT('profile.twofa.regenerating', 'Generating new codes...'));
                $.post('pro_profile.php', { action: 'totp_recovery_regenerate', code: code }, function(res){
                    if (res && res.success) {
                        $('#tfaAlert').empty();
                        $('#tfaRegenForm').addClass('d-none');
                        $('#tfaRegenCodeInput').val('');
                        $('#tfaEnabledState').addClass('d-none');
                        tfaShowRecoveryCodes(res.recovery_codes || []);
                    } else {
                        tfaAlert('danger', (res && res.error) ? res.error : msT('profile.twofa.regen_failed', 'Could not generate new codes'));
                    }
                }, 'json').fail(function(){ tfaAlert('danger', msT('profile.common.network_error', 'Network error')); });
            });

            $('#tfaDisableBtn').on('click', function(){
                $('#tfaDisableForm').removeClass('d-none');
                $('#tfaDisablePasswordField').toggleClass('d-none', !tfaState.has_password);
                $('#tfaDisablePasswordInput').val('').trigger('focus');
            });

            $('#tfaDisableCancelBtn').on('click', function(){
                $('#tfaDisableForm').addClass('d-none');
                $('#tfaDisablePasswordInput').val('');
            });

            $('#tfaDisableConfirmBtn').on('click', function(){
                if (!window.confirm('Disable two-factor authentication?')) return;
                var post = { action: 'totp_disable' };
                if (tfaState.has_password) {
                    post.password = $('#tfaDisablePasswordInput').val();
                }
                tfaAlert('info', msT('profile.twofa.disabling', 'Disabling...'));
                $.post('pro_profile.php', post, function(res){
                    if (res && res.success) {
                        $('#tfaDisableForm').addClass('d-none');
                        $('#tfaDisablePasswordInput').val('');
                        tfaAlert('success', msT('profile.twofa.disabled', 'Two-factor authentication disabled'));
                        tfaLoadStatus();
                    } else {
                        tfaAlert('danger', (res && res.error) ? res.error : msT('profile.twofa.error_disable', 'Could not disable two-factor authentication'));
                    }
                }, 'json').fail(function(){ tfaAlert('danger', msT('profile.common.network_error', 'Network error')); });
            });

            function tfaFormatDate(s) {
                if (!s) return '';
                var d = new Date(String(s).replace(' ', 'T') + 'Z');
                if (isNaN(d.getTime())) return '';
                var dd = String(d.getUTCDate()).padStart(2, '0');
                var mm = String(d.getUTCMonth() + 1).padStart(2, '0');
                var yyyy = d.getUTCFullYear();
                return dd + '/' + mm + '/' + yyyy;
            }

            function tfaRenderTrustedDevices(devices) {
                var $list = $('#tfaTrustedDevicesList').empty();
                $('#tfaTrustedDevicesEmpty').toggleClass('d-none', devices.length > 0);
                $('#tfaRevokeAllDevicesBtn').toggleClass('d-none', devices.length === 0);

                devices.forEach(function(dev){
                    var $li = $('<li>').addClass('list-group-item d-flex justify-content-between align-items-center flex-wrap');
                    var $info = $('<div>');
                    $info.append($('<div>').text(dev.label || msT('profile.security.unknown_device', 'Unknown device')));
                    $info.append(
                        $('<div>').addClass('text-muted small').text(
                            msT('profile.twofa.device_meta', 'Added {created} — last used {used} — expires {expires}', {
                                created: tfaFormatDate(dev.created_at),
                                used: tfaFormatDate(dev.last_used_at),
                                expires: tfaFormatDate(dev.expires_at)
                            })
                        )
                    );
                    var $btn = $('<button>').attr('type', 'button').addClass('btn btn-sm btn-outline-danger').text(msT('profile.apps.revoke', 'Revoke')).data('id', dev.id);
                    $li.append($info).append($btn);
                    $list.append($li);
                });
            }

            function tfaLoadTrustedDevices() {
                $.post('pro_profile.php', { action: 'trusted_devices_list' }, function(res){
                    if (res && res.success) {
                        tfaRenderTrustedDevices(res.devices || []);
                    }
                }, 'json');
            }

            $('#tfaTrustedDevicesList').on('click', 'button', function(){
                var id = $(this).data('id');
                if (!window.confirm(msT('profile.twofa.revoke_confirm', 'Revoke this trusted device? The next sign-in from it will require a code again.'))) return;
                $.post('pro_profile.php', { action: 'trusted_devices_revoke', id: id }, function(res){
                    if (res && res.success) {
                        tfaLoadTrustedDevices();
                    } else {
                        $('#tfaTrustedDevicesAlert').empty().append($('<div>').addClass('alert alert-danger').text((res && res.error) ? res.error : msT('profile.twofa.revoke_failed', 'Could not revoke device')));
                    }
                }, 'json').fail(function(){
                    $('#tfaTrustedDevicesAlert').empty().append($('<div>').addClass('alert alert-danger').text(msT('profile.common.network_error', 'Network error')));
                });
            });

            $('#tfaRevokeAllDevicesBtn').on('click', function(){
                if (!window.confirm(msT('profile.twofa.revoke_all_confirm', 'Revoke all trusted devices? Every browser will require a code again at next sign-in.'))) return;
                $.post('pro_profile.php', { action: 'trusted_devices_revoke', all: 1 }, function(res){
                    if (res && res.success) {
                        tfaLoadTrustedDevices();
                    } else {
                        $('#tfaTrustedDevicesAlert').empty().append($('<div>').addClass('alert alert-danger').text((res && res.error) ? res.error : msT('profile.twofa.revoke_all_failed', 'Could not revoke devices')));
                    }
                }, 'json').fail(function(){
                    $('#tfaTrustedDevicesAlert').empty().append($('<div>').addClass('alert alert-danger').text(msT('profile.common.network_error', 'Network error')));
                });
            });

            tfaLoadStatus();

            // --- Stay signed in (pro_remember.php) ---
            function staySignedInAlert(kind, text) {
                $('#staySignedInAlert').empty().append($('<div>').addClass('alert alert-' + kind).text(text));
            }

            function staySignedInPeriod(days) {
                return days === 1 ? msT('profile.hold.day_one', '{count} day', { count: days }) : msT('profile.hold.day_other', '{count} days', { count: days });
            }

            function staySignedInRender(res) {
                if (!res.available) {
                    $('#staySignedInUnavailable').removeClass('d-none');
                    $('#staySignedInControls').addClass('d-none');
                    return;
                }
                $('#staySignedInControls').removeClass('d-none');
                $('#staySignedInSelect').val(String(res.current_days || 0));
                var devices = res.devices || [];
                var $list = $('#staySignedInList').empty();
                $('#staySignedInEmpty').toggleClass('d-none', devices.length > 0);
                var others = devices.filter(function(d){ return !d.is_current; }).length;
                $('#staySignedInRevokeOthersBtn').toggleClass('d-none', others === 0);
                devices.forEach(function(dev){
                    var $li = $('<li>').addClass('list-group-item d-flex justify-content-between align-items-center flex-wrap');
                    var $info = $('<div>');
                    var $name = $('<div>').text(dev.label || msT('profile.security.unknown_device', 'Unknown device'));
                    if (dev.is_current) {
                        $name.append(' ').append($('<span>').addClass('badge bg-secondary').text(msT('profile.security.stay_this_device', 'This device')));
                    }
                    $info.append($name);
                    $info.append(
                        $('<div>').addClass('text-muted small').text(
                            msT('profile.security.stay_meta', '{period} — last used {used} — until {until}', {
                                period: staySignedInPeriod(dev.days),
                                used: tfaFormatDate(dev.last_used_at),
                                until: tfaFormatDate(dev.expires_at)
                            })
                        )
                    );
                    var $btn = $('<button>').attr('type', 'button').addClass('btn btn-sm btn-outline-danger').text(msT('profile.security.remove', 'Remove')).data('id', dev.id);
                    $li.append($info).append($btn);
                    $list.append($li);
                });
            }

            function staySignedInLoad() {
                $.post('pro_profile.php', { action: 'stay_signed_in_list' }, function(res){
                    if (res && res.success) {
                        staySignedInRender(res);
                    }
                }, 'json');
            }

            $('#staySignedInSaveBtn').on('click', function(){
                var days = $('#staySignedInSelect').val();
                $.post('pro_profile.php', { action: 'stay_signed_in_set', days: days }, function(res){
                    if (res && res.success) {
                        staySignedInAlert('success', days === '0' ? msT('profile.security.stay_saved_session', 'This device signs out when the browser is closed.') : msT('profile.security.stay_saved_days', 'This device stays signed in for {period}.', { period: staySignedInPeriod(parseInt(days, 10)) }));
                        staySignedInLoad();
                    } else {
                        staySignedInAlert('danger', (res && res.error) ? res.error : msT('profile.security.stay_save_failed', 'Could not save the setting'));
                    }
                }, 'json').fail(function(){ staySignedInAlert('danger', msT('profile.common.network_error', 'Network error')); });
            });

            $('#staySignedInList').on('click', 'button', function(){
                var id = $(this).data('id');
                if (!window.confirm(msT('profile.security.stay_confirm_remove', 'Remove this device? It will have to sign in again the next time its browser is closed.'))) return;
                $.post('pro_profile.php', { action: 'stay_signed_in_revoke', id: id }, function(res){
                    if (res && res.success) {
                        staySignedInLoad();
                    } else {
                        staySignedInAlert('danger', (res && res.error) ? res.error : msT('profile.security.stay_remove_failed', 'Could not remove device'));
                    }
                }, 'json').fail(function(){ staySignedInAlert('danger', msT('profile.common.network_error', 'Network error')); });
            });

            $('#staySignedInRevokeOthersBtn').on('click', function(){
                if (!window.confirm(msT('profile.security.stay_confirm_remove_others', 'Remove all other devices? They will have to sign in again the next time their browser is closed.'))) return;
                $.post('pro_profile.php', { action: 'stay_signed_in_revoke', others: 1 }, function(res){
                    if (res && res.success) {
                        staySignedInLoad();
                    } else {
                        staySignedInAlert('danger', (res && res.error) ? res.error : msT('profile.security.stay_remove_all_failed', 'Could not remove devices'));
                    }
                }, 'json').fail(function(){ staySignedInAlert('danger', msT('profile.common.network_error', 'Network error')); });
            });

            staySignedInLoad();

            // --- Connected apps: access tokens (mcp_tokens.php) ---
            function connectedAppsAlert(kind, text) {
                $('#connectedAppsAlert').empty().append($('<div>').addClass('alert alert-' + kind).text(text));
            }

            function connectedAppsScopeLabel(scopes) {
                return scopes === 'read,write' ? msT('profile.apps.scope_write', 'Read and change') : msT('profile.apps.scope_read', 'Read only');
            }

            function connectedAppsRender(res) {
                // available:false never reaches here — the page rendered the
                // unavailable line server-side and there is no list to fill.
                var tokens = res.tokens || [];
                var grants = tokens.filter(function(t){ return !!t.is_oauth; });
                var manual = tokens.filter(function(t){ return !t.is_oauth; });

                // Connected apps: approved on the consent page. The app named
                // itself, so every value here is inserted with .text() — never
                // as markup.
                var $grantList = $('#connectedAppsGrantList').empty();
                $('#connectedAppsGrantsEmpty').toggleClass('d-none', grants.length > 0);
                grants.forEach(function(t){
                    var $li = $('<li>').addClass('list-group-item d-flex justify-content-between align-items-center flex-wrap');
                    var $info = $('<div>');
                    $info.append($('<div>').text(t.oauth_client_name || t.name || msT('profile.apps.connected_app', 'Connected app')));
                    var meta = msT('profile.apps.grant_meta', '{scope} — connected {date} — {used}', {
                        scope: connectedAppsScopeLabel(t.scopes),
                        date: tfaFormatDate(t.grant_created_at || t.created_at),
                        used: t.last_used_at ? msT('profile.apps.used_last', 'last used {date}', { date: tfaFormatDate(t.last_used_at) }) : msT('profile.apps.used_never', 'never used')
                    });
                    $info.append($('<div>').addClass('text-muted small').text(meta));
                    var $btn = $('<button>').attr('type', 'button').addClass('btn btn-sm btn-outline-danger').text(msT('profile.apps.revoke', 'Revoke')).data('id', t.id).data('grant', true);
                    $li.append($info).append($btn);
                    $grantList.append($li);
                });

                var $list = $('#connectedAppsList').empty();
                $('#connectedAppsEmpty').toggleClass('d-none', manual.length > 0);
                manual.forEach(function(t){
                    var $li = $('<li>').addClass('list-group-item d-flex justify-content-between align-items-center flex-wrap');
                    var $info = $('<div>');
                    $info.append($('<div>').text(t.name || msT('profile.apps.token_default_name', 'Access token')));
                    var expiry = msT('profile.apps.expiry_none', 'no expiry');
                    if (t.expires_at) {
                        expiry = t.expired ? msT('profile.apps.expiry_expired', 'expired {date}', { date: tfaFormatDate(t.expires_at) }) : msT('profile.apps.expiry_expires', 'expires {date}', { date: tfaFormatDate(t.expires_at) });
                    }
                    var meta = msT('profile.apps.token_meta', '{scope} — created {created} — {used} — {expiry}', {
                        scope: connectedAppsScopeLabel(t.scopes),
                        created: tfaFormatDate(t.created_at),
                        used: t.last_used_at ? msT('profile.apps.used_last', 'last used {date}', { date: tfaFormatDate(t.last_used_at) }) : msT('profile.apps.used_never', 'never used'),
                        expiry: expiry
                    });
                    $info.append($('<div>').addClass('text-muted small').text(meta));
                    // The prefix is the identifier the user sees in the list; the
                    // rest of the token exists only in the database as a hash.
                    $info.append($('<div>').addClass('text-muted small').append($('<code>').text(t.token_prefix + '…')));
                    var $btn = $('<button>').attr('type', 'button').addClass('btn btn-sm btn-outline-danger').text(msT('profile.apps.revoke', 'Revoke')).data('id', t.id);
                    $li.append($info).append($btn);
                    $list.append($li);
                });
            }

            function connectedAppsLoad() {
                $.post('pro_profile.php', { action: 'mcp_token_list' }, function(res){
                    if (res && res.success) {
                        connectedAppsRender(res);
                    }
                }, 'json');
            }

            $('#connectedAppsCreateBtn').on('click', function(){
                var name = $.trim($('#connectedAppsName').val() || '');
                if (!name) {
                    connectedAppsAlert('danger', msT('profile.apps.name_required', 'Give the access token a name.'));
                    return;
                }
                var $btn = $(this).prop('disabled', true);
                $.post('pro_profile.php', {
                    action: 'mcp_token_create',
                    name: name,
                    scopes: $('#connectedAppsScope').val(),
                    expires_days: $('#connectedAppsExpiry').val()
                }, function(res){
                    $btn.prop('disabled', false);
                    if (res && res.success) {
                        // Shown once, from this response only. Nothing on the
                        // server can produce the value again.
                        $('#connectedAppsNewTokenValue').text(res.token || '');
                        $('#connectedAppsNewToken').removeClass('d-none');
                        $('#connectedAppsName').val('');
                        connectedAppsAlert('success', msT('profile.apps.created', 'Access token created. Copy it now — it is not shown again.'));
                        connectedAppsLoad();
                    } else {
                        connectedAppsAlert('danger', (res && res.error) ? res.error : msT('profile.apps.error_create', 'Could not create the access token'));
                    }
                }, 'json').fail(function(){
                    $btn.prop('disabled', false);
                    connectedAppsAlert('danger', msT('profile.common.network_error', 'Network error'));
                });
            });

            $('#connectedAppsCopyBtn').on('click', function(){
                var value = $('#connectedAppsNewTokenValue').text();
                if (value && navigator.clipboard && navigator.clipboard.writeText) {
                    navigator.clipboard.writeText(value);
                }
            });

            // One handler for both groups: revoking a connection and revoking a
            // token are the same action — the row holds the access token and, for
            // a connection, the refresh token too, so both stop at once.
            $('#connectedAppsList, #connectedAppsGrantList').on('click', 'button', function(){
                var id = $(this).data('id');
                var isGrant = $(this).data('grant') === true;
                var question = isGrant
                    ? msT('profile.apps.revoke_confirm_grant', 'Revoke this connection? The app loses access immediately and has to be approved again.')
                    : msT('profile.apps.revoke_confirm_token', 'Revoke this access token? Any app using it stops working immediately.');
                if (!window.confirm(question)) return;
                $.post('pro_profile.php', { action: 'mcp_token_revoke', id: id }, function(res){
                    if (res && res.success) {
                        connectedAppsAlert('success', isGrant ? msT('profile.apps.revoked_grant', 'Connection revoked.') : msT('profile.apps.revoked_token', 'Access token revoked.'));
                        connectedAppsLoad();
                    } else {
                        connectedAppsAlert('danger', (res && res.error) ? res.error : msT('profile.apps.revoke_failed', 'Could not revoke it'));
                    }
                }, 'json').fail(function(){ connectedAppsAlert('danger', msT('profile.common.network_error', 'Network error')); });
            });

            // Nothing to load when the schema is missing: the card rendered its
            // unavailable line and has no list.
            if ($('#connectedAppsList').length) {
                connectedAppsLoad();
            }

            // Paddle customer portal: the URL is one-time and short-lived, so it
            // is minted on every click and never kept. Same tab, so the portal's
            // own "back" link returns here.
            $('#billingPortalBtn').on('click', function(e){
                e.preventDefault();
                var $btn = $(this).prop('disabled', true);
                profileAlert('info', msT('profile.account.billing_opening', 'Opening the billing portal...'));
                $.post('pro_profile.php', { action: 'billing_portal' }, function(res){
                    if (res && res.success && typeof res.url === 'string' && res.url.indexOf('https://') === 0) {
                        window.location.href = res.url;
                        return;
                    }
                    $btn.prop('disabled', false);
                    profileAlert('danger', res && res.error ? res.error : msT('profile.account.billing_open_failed', 'Could not open the billing portal'));
                }, 'json').fail(function(){
                    $btn.prop('disabled', false);
                    profileAlert('danger', msT('profile.common.network_error', 'Network error'));
                });
            });

            $('#rotateSigningKeysBtn').on('click', function(e){
                e.preventDefault();
                if (!window.confirm(msT('profile.agent.rotate_confirm', 'Rotate client signing keys now?'))) {
                    return;
                }
                profileAlert('info', msT('profile.agent.rotating', 'Rotating signing keys...'));
                $.post('pro_profile.php', { action: 'rotate_signing_keys' }, function(res){
                    if (res && res.success) {
                        profileAlert('success', res.message || msT('profile.agent.rotated', 'Signing keys rotated'));
                    } else {
                        profileAlert('danger', res && res.error ? res.error : msT('profile.agent.rotate_failed', 'Failed to rotate signing keys'));
                    }
                }, 'json').fail(function(){
                    profileAlert('danger', msT('profile.common.network_error', 'Network error'));
                });
            });

                $.post('pro_profile.php', { action: 'get_profile' }, function(res){
                    if (res && res.success && res.profile) {
                    $('#proEmail').val(res.profile.email || '');
                    // Show pro expiry if provided (date-only under Signed in as)
                    var expires = res.profile.pro_expires_at || null;
                    if (!res.profile.is_pro) {
                        $('#proExpiryLine').text(msT('app.common.expiry_free', 'Free')).css('color', '');
                    } else if (expires) {
                        var d = new Date(String(expires).replace(' ', 'T') + 'Z');
                        // Format date as DD/MM/YYYY (no time)
                        var dd = String(d.getUTCDate()).padStart(2, '0');
                        var mm = String(d.getUTCMonth() + 1).padStart(2, '0');
                        var yyyy = d.getUTCFullYear();
                        var dateOnly = dd + '/' + mm + '/' + yyyy;
                        var now = new Date();
                        var diffMs = d - now;
                        var days = Math.floor(diffMs / (1000*60*60*24));
                        if (diffMs <= 0) {
                            $('#proExpiryLine').text(msT('app.common.expiry_expired', 'Pro expired on {date}', { date: dateOnly })).css('color', '#ff6b6b');
                        } else {
                            $('#proExpiryLine').text(msT('app.common.expiry_expires', 'Pro expires: {date}', { date: dateOnly })).css('color', '');
                        }
                    } else {
                        $('#proExpiryLine').text(msT('app.common.expiry_lifetime', 'Pro: Lifetime')).css('color', '');
                    }
                    // We no longer require the current password to set a new one, so the current-password field is not shown.
                    applyProGating(!!res.profile.is_pro);
                    $('#proProfileAlert').html('');
                } else {
                    profileAlert('warning', msT('profile.common.load_failed', 'Could not load profile'));
                }
            }, 'json').fail(function(){
                profileAlert('danger', msT('profile.common.network_error', 'Network error'));
            });

            // Load digest settings
            $.post('pro_profile.php', { action: 'get_digest_settings' }, function(res){
                if (!res || !res.success) return;
                var enabled = res.digest_enabled == 1;
                var freq = parseInt(res.digest_frequency_days || 1, 10);
                var maxAllowed = parseInt(res.max_allowed_frequency_days || 1, 10);
                var ttlDays = parseInt(res.address_ttl_days || 1, 10);

                // Populate frequency dropdown (1..maxAllowed)
                var $sel = $('#digestFrequency');
                $sel.empty();
                for (var i = 1; i <= maxAllowed; i++) {
                    var opt = $('<option/>').attr('value', i).text(i === 1 ? msT('profile.hold.day_one', '{count} day', { count: i }) : msT('profile.hold.day_other', '{count} days', { count: i }));
                    if (i === freq) opt.attr('selected', 'selected');
                    $sel.append(opt);
                }

                // Set enabled checkbox
                $('#digestEnabled').prop('checked', enabled);
                // Populate hour select (0..23)
                var $hour = $('#digestHour');
                $hour.empty();
                for (var h=0; h<24; h++) {
                    var label = (h<10? '0'+h : h) + ':00';
                    var opt = $('<option/>').attr('value', h).text(label);
                    if (res.digest_hour !== null && parseInt(res.digest_hour,10) === h) opt.attr('selected','selected');
                    $hour.append(opt);
                }

                // Populate timezone select with a reasonable subset and default to browser tz
                var $tz = $('#digestTz');
                $tz.empty();
                var tzList = Intl && Intl.supportedValuesOf ? Intl.supportedValuesOf('timeZone') : null;
                // Fallback smallest curated list if Intl not available
                if (!tzList || !tzList.length) {
                    tzList = ['UTC','Europe/Stockholm','America/New_York','America/Los_Angeles','Asia/Tokyo','Australia/Sydney'];
                }
                var browserTz = Intl && Intl.DateTimeFormat ? Intl.DateTimeFormat().resolvedOptions().timeZone : 'UTC';
                tzList.forEach(function(tz){
                    var opt = $('<option/>').attr('value', tz).text(tz);
                    if (res.digest_tz && res.digest_tz === tz) opt.attr('selected','selected');
                    $tz.append(opt);
                });
                if (!res.digest_tz) {
                    // default to browser tz if user has none
                    $tz.val(browserTz);
                }
                if (ttlDays <= 1) {
                    // Disable controls when TTL is 1 day
                    $('#digestEnabled').prop('checked', false).prop('disabled', true);
                    $sel.prop('disabled', true);
                    $('#digestNote').text(msT('profile.digest.ttl_one_note', 'Digests are not available when address TTL is {days} day.', { days: 1 }));
                }

                // Autosave handlers
                $('#digestEnabled').on('change', function(){
                    var en = $(this).is(':checked') ? 1 : 0;
                    var fq = parseInt($('#digestFrequency').val() || '1', 10);
                    var hour = parseInt($('#digestHour').val()||'0',10);
                    var tz = $('#digestTz').val() || '';
                    $.post('pro_profile.php', { action: 'update_digest_settings', digest_enabled: en, digest_frequency_days: fq, digest_hour: hour, digest_tz: tz }, function(r){
                        if (!r || !r.success) {
                            alert(msT('profile.digest.update_settings_failed', 'Could not update digest settings: {error}', { error: (r && r.error ? r.error : msT('profile.digest.unknown', 'Unknown')) }));
                        }
                    }, 'json');
                });

                $('#digestFrequency').on('change', function(){
                    var fq = parseInt($(this).val() || '1', 10);
                    var en = $('#digestEnabled').is(':checked') ? 1 : 0;
                    var hour = parseInt($('#digestHour').val()||'0',10);
                    var tz = $('#digestTz').val() || '';
                    $.post('pro_profile.php', { action: 'update_digest_settings', digest_enabled: en, digest_frequency_days: fq, digest_hour: hour, digest_tz: tz }, function(r){
                        if (!r || !r.success) {
                            alert(msT('profile.digest.update_frequency_failed', 'Could not update digest frequency: {error}', { error: (r && r.error ? r.error : msT('profile.digest.unknown', 'Unknown')) }));
                        }
                    }, 'json');
                });

                // Save hour/timezone when changed
                $('#digestHour, #digestTz').on('change', function(){
                    var fq = parseInt($('#digestFrequency').val() || '1', 10);
                    var en = $('#digestEnabled').is(':checked') ? 1 : 0;
                    var hour = parseInt($('#digestHour').val()||'0',10);
                    var tz = $('#digestTz').val() || '';
                    $.post('pro_profile.php', { action: 'update_digest_settings', digest_enabled: en, digest_frequency_days: fq, digest_hour: hour, digest_tz: tz }, function(r){
                        if (!r || !r.success) {
                            alert(msT('profile.digest.update_schedule_failed', 'Could not update digest schedule: {error}', { error: (r && r.error ? r.error : msT('profile.digest.unknown', 'Unknown')) }));
                        }
                    }, 'json');
                });

            }, 'json');

            // Personal addresses handlers (moved from main page)
            var MAX_PERSONAL_ADDRESSES = <?php echo $stickyLimit === null ? 'Infinity' : (int) $stickyLimit; ?>;
            function renderPersonalList(items) {
                personalAddresses = items || [];
                // The hook list embeds these addresses, so it is re-rendered
                // from whatever was loaded last — including the empty case,
                // which swaps a hook's checkboxes for "No personal addresses
                // yet." the moment the last address is deleted.
                renderWebhooks(lastWebhooks);
                var $container = $('#personalList');
                if (!items || items.length === 0) {
                    $container.html('<p class="text-muted">' + escapeHtml(msT('profile.addresses.list_empty', 'No sticky addresses yet.')) + '</p>');
                    $('#personalCounterBadge').text(isFinite(MAX_PERSONAL_ADDRESSES) ? '0/' + MAX_PERSONAL_ADDRESSES : '0');
                    return;
                }
                var html = '<div class="list-group">';
                items.forEach(function(it){
                    var feedOn = !!it.feed_enabled;
                    var hooksPaused = !!it.hooks_paused;
                    // The Pause/Start control exists only when the account has a
                    // webhook at all and the routing schema is in place; which
                    // addresses its hooks fire for is decided per hook. It is
                    // hidden while no hook is linked to this address, since there
                    // is nothing to pause — see syncAddressHooksButtons().
                    var hooksButton = '';
                    if (hasAnyWebhook && hookRoutingAvailable) {
                        hooksButton = '                                            <button type="button" class="btn btn-sm btn-outline-secondary ms-address-row__hooks'+(hooksPaused ? '' : ' is-on')+(addressHasLinkedHook(it.id) ? '' : ' d-none')+'" aria-pressed="'+(hooksPaused ? 'true' : 'false')+'" title="'+escapeHtml(addressHooksTitle(hooksPaused))+'"'+(isProAccount ? '' : ' disabled')+'>\n'
                        + '                                                <i class="fas '+(hooksPaused ? 'fa-bell-slash' : 'fa-bell')+'" aria-hidden="true"></i> <span class="ms-address-row__hooks-state">'+escapeHtml(hooksPaused ? msT('profile.automation.hooks_paused', 'Hooks paused') : msT('profile.automation.hooks_on', 'Hooks on'))+'</span>\n'
                        + '                                            </button>\n';
                    }
                    // Set by the abuse guard (abuse_guard.php) while mail to
                    // the address is refused because of a flood of mail.
                    var pauseNotice = '';
                    if (it.closed) {
                        pauseNotice = '                                    <p class="ms-address-row__notice">'+escapeHtml(msT('profile.addresses.closed', 'Closed after repeated floods of mail: mail to this address is refused. Delete it and create a new one.'))+'</p>\n';
                    } else if (it.paused_until) {
                        pauseNotice = '                                    <p class="ms-address-row__notice">'+escapeHtml(msT('profile.addresses.paused', 'Paused until {until} (server time) because of an unusual amount of mail. Mail to this address is refused until then.', { until: it.paused_until }))+'</p>\n';
                    }
                    html += '\n                                <div class="list-group-item ms-address-row" data-id="'+escapeHtml(it.id)+'">\n'
                        + '                                    <div class="d-flex justify-content-between align-items-center ms-address-row__main">\n'
                        + '                                        <div class="flex-grow-1 personal-item" style="cursor:pointer;" data-address="'+escapeHtml(it.address)+'">\n'
                        + '                                            <strong>'+escapeHtml(it.full_address)+'</strong>\n'
                        + '                                        </div>\n'
                        + '                                        <div class="d-flex align-items-center ms-address-row__actions">\n'
                        + '                                            <button type="button" class="btn btn-sm btn-outline-secondary ms-address-row__feed'+(feedOn ? ' is-on' : '')+'" aria-expanded="false" aria-controls="addressFeedPanel'+escapeHtml(it.id)+'" title="'+escapeHtml(msT('profile.feeds.row_title', 'RSS feed for this address'))+'"'+(isProAccount ? '' : ' disabled')+'>\n'
                        + '                                                <i class="fas fa-rss" aria-hidden="true"></i> <span class="ms-address-row__feed-state">'+escapeHtml(feedOn ? msT('profile.feeds.row_rss_on', 'RSS on') : msT('profile.feeds.row_rss', 'RSS'))+'</span>\n'
                        + '                                            </button>\n'
                        + hooksButton
                        + '                                            <button class="btn btn-sm btn-danger personal-delete" data-id="'+escapeHtml(it.id)+'" title="'+escapeHtml(msT('profile.addresses.delete_title', 'Delete'))+'">\n'
                        + '                                                <i class="fas fa-trash"></i>\n'
                        + '                                            </button>\n'
                        + '                                        </div>\n'
                        + '                                    </div>\n'
                        + pauseNotice
                        + '                                    <div id="addressFeedPanel'+escapeHtml(it.id)+'" class="ms-address-feed d-none"></div>\n'
                        + '                                </div>';
                });
                html += '\n</div>';
                $container.html(html);
                var count = items.length || 0;
                $('#personalCounterBadge').text(isFinite(MAX_PERSONAL_ADDRESSES) ? count + '/' + MAX_PERSONAL_ADDRESSES : String(count));
                if (count >= MAX_PERSONAL_ADDRESSES) {
                    $('#createPersonalBtn').prop('disabled', true);
                    $('#personalMsg').css('color', '#ff6b6b').text(msT('profile.addresses.max_reached', 'Max {max} sticky addresses reached', { max: MAX_PERSONAL_ADDRESSES }));
                    $('#personalCounterBadge').addClass('quota-reached bg-danger').removeClass('bg-secondary');
                    $('#personalCounterLabel').addClass('text-danger');
                } else {
                    $('#createPersonalBtn').prop('disabled', !isProAccount);
                    $('#personalMsg').text('').css('color', '#9ecbff');
                    $('#personalCounterBadge').removeClass('quota-reached bg-danger').addClass('bg-secondary');
                    $('#personalCounterLabel').removeClass('text-danger');
                }
            }

            // Deleted addresses still reserved for this account (address_cooldown.php).
            function renderPersonalCooldown(items) {
                var $wrap = $('#personalCooldown');
                if (!items || items.length === 0) {
                    $wrap.addClass('d-none');
                    $('#personalCooldownList').empty();
                    return;
                }
                var html = '<div class="list-group">';
                items.forEach(function(it){
                    var until = String(it.blocked_until || '').slice(0, 10);
                    html += '\n                                <div class="list-group-item ms-address-row">\n'
                        + '                                    <div class="d-flex justify-content-between align-items-center ms-address-row__main">\n'
                        + '                                        <div class="flex-grow-1">\n'
                        + '                                            <span>'+escapeHtml(it.full_address)+'</span>\n'
                        + '                                            <div class="form-text text-muted">'+escapeHtml(msT('profile.addresses.reserved_until', 'Reserved for you until {date}', { date: until }))+'</div>\n'
                        + '                                        </div>\n'
                        + '                                        <div class="d-flex align-items-center ms-address-row__actions">\n'
                        + '                                            <button type="button" class="btn btn-sm btn-outline-secondary personal-recreate" data-address="'+escapeHtml(it.address)+'"'+(isProAccount ? '' : ' disabled')+'>'+escapeHtml(msT('profile.addresses.create_again', 'Create again'))+'</button>\n'
                        + '                                        </div>\n'
                        + '                                    </div>\n'
                        + '                                </div>';
                });
                html += '\n</div>';
                $('#personalCooldownList').html(html);
                $wrap.removeClass('d-none');
            }

            function loadPersonalList() {
                $.post('index.php', { action: 'list_personal' }, function(res){
                    if (res && res.success) {
                        renderPersonalList(res.personal || []);
                        renderPersonalCooldown(res.cooldown || []);
                    } else {
                        $('#personalList').html('<p class="text-danger">' + escapeHtml(msT('profile.addresses.list_failed', 'Failed to load sticky addresses')) + '</p>');
                    }
                }, 'json').fail(function(){ $('#personalList').html('<p class="text-danger">' + escapeHtml(msT('profile.common.request_failed', 'Request failed')) + '</p>'); });
            }

            // --- Per-address feeds (#162). The token is fetched lazily on the
            // first expand of a row, never rendered up front for all addresses. ---
            function setAddressFeedState($row, on) {
                $row.find('.ms-address-row__feed')
                    .toggleClass('is-on', !!on)
                    .find('.ms-address-row__feed-state').text(on ? msT('profile.feeds.row_rss_on', 'RSS on') : msT('profile.feeds.row_rss', 'RSS'));
            }

            function renderAddressFeedPanel($panel, addressId, token) {
                var inputId = 'addressFeedUrl' + addressId;
                $panel.html(
                    '<div class="ms-address-feed__url">'
                  +     '<label class="form-label ms-address-feed__label" for="' + escapeHtml(inputId) + '">' + escapeHtml(msT('profile.feeds.panel_label', 'Feed URL for this address')) + '</label>'
                  +     '<input type="text" id="' + escapeHtml(inputId) + '" class="form-control form-control-sm ms-address-feed__input" value="' + escapeHtml(buildFeedUrl(token)) + '" readonly>'
                  + '</div>'
                  + '<div class="ms-address-feed__actions">'
                  +     '<button type="button" class="btn btn-sm btn-outline-secondary ms-address-feed__copy">' + escapeHtml(msT('profile.feeds.copy', 'Copy')) + '</button>'
                  +     '<button type="button" class="btn btn-sm btn-outline-secondary ms-address-feed__open">' + escapeHtml(msT('profile.feeds.open', 'Open')) + '</button>'
                  +     '<button type="button" class="btn btn-sm btn-danger ms-address-feed__regen">' + escapeHtml(msT('profile.feeds.regenerate', 'Regenerate')) + '</button>'
                  +     '<button type="button" class="btn btn-sm btn-outline-danger ms-address-feed__off">' + escapeHtml(msT('profile.feeds.turn_off', 'Turn off')) + '</button>'
                  + '</div>'
                );
            }

            function collapseAddressFeedPanel($row) {
                $row.find('.ms-address-feed').addClass('d-none').empty().removeData('loaded');
                $row.find('.ms-address-row__feed').attr('aria-expanded', 'false');
            }

            $(document).on('click', '.ms-address-row__feed', function(e){
                e.stopPropagation();
                var $btn = $(this);
                if ($btn.prop('disabled')) return;
                var $row = $btn.closest('.ms-address-row');
                var $panel = $row.find('.ms-address-feed');
                if (!$panel.hasClass('d-none')) {
                    collapseAddressFeedPanel($row);
                    return;
                }
                $btn.attr('aria-expanded', 'true');
                $panel.removeClass('d-none');
                if ($panel.data('loaded')) return;
                $panel.html('<p class="form-text text-muted mb-0">' + escapeHtml(msT('profile.feeds.panel_loading', 'Loading feed URL...')) + '</p>');
                $.post('pro_profile.php', { action: 'address_feed_get_token', id: $row.data('id') }, function(res){
                    if (res && res.success) {
                        renderAddressFeedPanel($panel, $row.data('id'), res.token);
                        $panel.data('loaded', true);
                        // get_token mints a token when the address had none, so
                        // the row can now show the feed as on.
                        setAddressFeedState($row, true);
                    } else {
                        $panel.html('<p class="text-danger small mb-0">' + escapeHtml((res && res.error) ? res.error : msT('profile.feeds.panel_load_failed', 'Could not load the feed URL')) + '</p>');
                    }
                }, 'json').fail(function(){
                    $panel.html('<p class="text-danger small mb-0">' + escapeHtml(msT('profile.common.request_failed', 'Request failed')) + '</p>');
                });
            });

            $(document).on('click', '.ms-address-feed__copy', function(e){
                e.stopPropagation();
                var $panel = $(this).closest('.ms-address-feed');
                copyFeedUrl($panel.find('.ms-address-feed__input').val() || '', $panel.find('.ms-address-feed__url'));
            });

            $(document).on('click', '.ms-address-feed__open', function(e){
                e.stopPropagation();
                openFeedUrl($(this).closest('.ms-address-feed').find('.ms-address-feed__input').val() || '');
            });

            $(document).on('click', '.ms-address-feed__regen', function(e){
                e.stopPropagation();
                if (!confirm(msT('profile.feeds.address_regen_confirm', 'Regenerating this feed token will invalidate existing subscriptions. Continue?'))) return;
                var $btn = $(this).prop('disabled', true);
                var $row = $btn.closest('.ms-address-row');
                $.post('pro_profile.php', { action: 'address_feed_regenerate', id: $row.data('id') }, function(res){
                    $btn.prop('disabled', false);
                    if (res && res.success) {
                        $row.find('.ms-address-feed__input').val(buildFeedUrl(res.token));
                        setAddressFeedState($row, true);
                    } else {
                        alert((res && res.error) ? res.error : msT('profile.feeds.regen_failed', 'Failed to regenerate token'));
                    }
                }, 'json').fail(function(){ $btn.prop('disabled', false); alert(msT('profile.common.request_failed', 'Request failed')); });
            });

            $(document).on('click', '.ms-address-feed__off', function(e){
                e.stopPropagation();
                if (!confirm(msT('profile.feeds.turn_off_confirm', 'Turning off this feed will invalidate existing subscriptions. Continue?'))) return;
                var $btn = $(this).prop('disabled', true);
                var $row = $btn.closest('.ms-address-row');
                $.post('pro_profile.php', { action: 'address_feed_disable', id: $row.data('id') }, function(res){
                    $btn.prop('disabled', false);
                    if (res && res.success) {
                        // Clear the panel: the credential no longer exists, so
                        // nothing may stay in the DOM. The next expand refetches.
                        collapseAddressFeedPanel($row);
                        setAddressFeedState($row, false);
                    } else {
                        alert((res && res.error) ? res.error : msT('profile.feeds.turn_off_failed', 'Failed to turn off feed'));
                    }
                }, 'json').fail(function(){ $btn.prop('disabled', false); alert(msT('profile.common.request_failed', 'Request failed')); });
            });

            // --- Per-address hook pause (#251 step 5). One control per address,
            // shown whenever the account has any webhook at all, whatever its
            // kind: it silences every hook linked to that address without
            // touching the links themselves, so pausing and resuming is
            // reversible and loses nothing. ---

            // Follow the account's webhook count. Called after the webhook list
            // loads, so deleting the last webhook takes the address controls away
            // on this page and creating one brings them back. Nothing is written
            // to the addresses here: the rows are re-rendered from list_personal,
            // which still reports each address's stored pause, so an address
            // paused before the webhook was deleted returns as paused. Pausing a
            // webhook is not a configuration change for this purpose — the
            // webhook row still exists — so the controls stay.
            function syncAddressHooksControl(hasAny) {
                if (hasAny === hasAnyWebhook) return;
                hasAnyWebhook = hasAny;
                if ($('#personalList').length) loadPersonalList();
            }

            // Is any hook linked to this personal address? A paused hook still
            // counts: the link exists and the address' own pause still applies
            // when the hook is resumed.
            function addressHasLinkedHook(addressId) {
                var target = String(addressId);
                return lastWebhooks.some(function(w){
                    return (w.address_ids || []).some(function(id){ return String(id) === target; });
                });
            }

            // Show or hide each row's Pause/Start button from the current links,
            // without re-rendering the rows (which would collapse an open feed
            // panel). Called whenever lastWebhooks changes.
            function syncAddressHooksButtons() {
                $('#personalList .ms-address-row').each(function(){
                    var $row = $(this);
                    $row.find('.ms-address-row__hooks').toggleClass('d-none', !addressHasLinkedHook($row.data('id')));
                });
            }

            function addressHooksTitle(paused) {
                return paused
                    ? msT('profile.automation.hooks_title_paused', 'Hooks are paused for this address. Click to start them.')
                    : msT('profile.automation.hooks_title_active', 'Hooks are active for this address. Click to pause them.');
            }

            // aria-pressed tracks the *paused* state, which is what the button
            // does; `is-on` tracks the accent tint, which is what the address is.
            function setAddressHooksState($row, paused) {
                var isPaused = !!paused;
                var $btn = $row.find('.ms-address-row__hooks')
                    .toggleClass('is-on', !isPaused)
                    .attr('aria-pressed', isPaused ? 'true' : 'false')
                    .attr('title', addressHooksTitle(isPaused));
                $btn.find('.ms-address-row__hooks-state').text(isPaused ? msT('profile.automation.hooks_paused', 'Hooks paused') : msT('profile.automation.hooks_on', 'Hooks on'));
                // The icon carries the same state as the label, so it flips with
                // it — a slashed bell beside "Hooks paused", a plain one beside
                // "Hooks on".
                $btn.find('i')
                    .toggleClass('fa-bell', !isPaused)
                    .toggleClass('fa-bell-slash', isPaused);
            }

            $(document).on('click', '.ms-address-row__hooks', function(e){
                e.stopPropagation();
                var $btn = $(this);
                if ($btn.prop('disabled')) return;
                var $row = $btn.closest('.ms-address-row');
                var wasPaused = $btn.attr('aria-pressed') === 'true';
                // Flip on the click so the state reads immediately, then let the
                // response confirm it or put it back.
                setAddressHooksState($row, !wasPaused);
                $btn.prop('disabled', true);
                $.post('pro_profile.php', {
                    action: wasPaused ? 'address_hooks_resume' : 'address_hooks_pause',
                    id: $row.data('id')
                }, function(res){
                    $btn.prop('disabled', false);
                    if (res && res.success) {
                        setAddressHooksState($row, res.hooks_paused);
                        // The hook lists carry this address' "(hooks paused)"
                        // hint, so they are re-rendered from the new state.
                        var rowId = String($row.data('id'));
                        personalAddresses.forEach(function(a){
                            if (String(a.id) === rowId) a.hooks_paused = !!res.hooks_paused;
                        });
                        renderWebhooks(lastWebhooks);
                    } else {
                        setAddressHooksState($row, wasPaused);
                        alert((res && res.error) ? res.error : msT('profile.automation.hooks_update_failed', 'Could not update the hooks for this address'));
                    }
                }, 'json').fail(function(){
                    $btn.prop('disabled', false);
                    setAddressHooksState($row, wasPaused);
                    alert(msT('profile.common.request_failed', 'Request failed'));
                });
            });

            // Create personal
            $('#createPersonalBtn').on('click', function(){
                if ($('#personalList .list-group-item').length >= MAX_PERSONAL_ADDRESSES) {
                    $('#personalMsg').css('color', '#ff6b6b').text(msT('profile.addresses.already_have', 'You already have {max} sticky addresses', { max: MAX_PERSONAL_ADDRESSES }));
                    return;
                }
                var local = $('#personalLocal').val().trim();
                var llower = (local || '').toLowerCase();
                if (window.personalAddressBlacklist && window.personalAddressBlacklist.indexOf(llower) !== -1) {
                    $('#personalMsg').css('color', '#ff6b6b').text(msT('profile.addresses.not_allowed', 'This local part is not allowed'));
                    return;
                }
                var $msg = $('#personalMsg');
                $msg.css('color', '#9ecbff').text(msT('profile.addresses.creating', 'Creating...'));
                $.post('index.php', { action: 'create_personal', local: local }, function(res){
                    if (res && res.success) {
                        $msg.css('color', '#fff').text(msT('profile.addresses.created', 'Created: {address}', { address: res.full_address }));
                        setTimeout(function(){ $msg.text('').css('color', '#9ecbff'); }, 4000);
                        loadPersonalList();
                    } else {
                        $msg.css('color', '#ff6b6b').text(res && res.error ? res.error : msT('profile.addresses.create_error', 'Error creating address'));
                    }
                }, 'json').fail(function(){ $msg.css('color', '#ff6b6b').text(msT('profile.common.request_failed', 'Request failed')); });
            });

            // Take a reserved address back: same path as typing it in.
            $(document).on('click', '.personal-recreate', function(){
                var addr = $(this).data('address');
                if (!addr) return;
                $('#personalLocal').val(String(addr));
                $('#createPersonalBtn').trigger('click');
            });

            // Initial load for personal addresses
            if ($('#personalList').length) {
                loadPersonalList();
            }

            // Click to switch to a personal address
            $(document).on('click', '.personal-item', function(e){
                e.preventDefault();
                var addr = $(this).data('address');
                if (!addr) return;
                if (window.tempMailApp) {
                    window.tempMailApp.currentAddress = addr;
                    localStorage.setItem('tempmail_address', addr);
                    window.tempMailApp.fetchExpiresAt(addr).then(function(expires){
                        window.tempMailApp.expiresAt = expires;
                        window.tempMailApp.updateUI();
                        window.tempMailApp.startValidityCountdown();
                        window.tempMailApp.loadEmails();
                    });
                }
            });

            // Delete personal address handler
            $(document).on('click', '.personal-delete', function(e){
                e.stopPropagation();
                var id = $(this).data('id');
                if (!id) return;
                if (!confirm(msT('profile.addresses.delete_confirm', 'Delete this sticky address? Its mail is deleted and cannot be restored. The address stays reserved for you for {months} months, so you can create it again.', { months: <?php echo (int)($config['address_cooldown']['months'] ?? 6); ?> }))) return;
                var $btn = $(this);
                $btn.prop('disabled', true);
                $.post('index.php', { action: 'delete_personal', id: id }, function(res){
                    if (res && res.success) {
                        loadPersonalList();
                        if (window.tempMailApp && window.tempMailApp.currentAddress && res.deleted_address) {
                            if (window.tempMailApp.currentAddress === res.deleted_address) {
                                window.tempMailApp.currentAddress = '';
                                localStorage.removeItem('tempmail_address');
                                window.tempMailApp.updateUI();
                            }
                        }
                    } else {
                        alert(res && res.error ? res.error : msT('profile.addresses.delete_failed', 'Failed to delete'));
                    }
                }, 'json').fail(function(){ alert(msT('profile.common.request_failed', 'Request failed')); }).always(function(){ $btn.prop('disabled', false); });
            });

            // Load TTL (default lifetime) and populate selector. The answer
            // carries the retention-hold status (#369 step 4/5) too, so the
            // card needs no second request on load.
            var ttlStoredDays = 1;   // address_ttl_days, as the server has it
            var ttlSavedValue = '1'; // the value the select shows with nothing pending
            var ttlHold = null;      // the last retention status the server sent
            // The three feedback colours this handler has always written; the
            // #ttlMsg rule in mailshield.css gives them a dark chip to sit on.
            var TTL_MSG_COLOR = { idle: '#9ecbff', ok: '#fff', err: '#ff6b6b' };

            function ttlSay(text, kind) {
                var $msg = $('#ttlMsg').text(text).css('color', TTL_MSG_COLOR[kind || 'ok']);
                if (kind === 'ok') {
                    setTimeout(function(){ $msg.text('').css('color', TTL_MSG_COLOR.idle); }, 2000);
                }
            }

            function ttlHoldDate(iso) {
                if (!iso) return '';
                var d = new Date(iso);
                return isNaN(d.getTime()) ? '' : d.toLocaleDateString(undefined, { year: 'numeric', month: 'short', day: 'numeric' });
            }

            // Rebuild the option list: the stored 1-7 days, then the hold as one
            // option below them. The hold option exists only for a Pro account
            // on a database where the feature is available; its text and its
            // two numbers all come from the status, never from literals here.
            function renderTtlOptions(status) {
                $('#ttlHoldConfirm').addClass('d-none');
                var $sel = $('#ttlSelect').empty();
                for (var i = 1; i <= 7; i++) {
                    $sel.append($('<option/>').attr('value', i).text(i === 1 ? msT('profile.hold.day_one', '{count} day', { count: i }) : msT('profile.hold.day_other', '{count} days', { count: i })));
                }

                var $note = $('#ttlHoldNote').addClass('d-none').text('');
                var hasHoldOption = false;
                if (status && status.is_pro && status.available) {
                    var used = parseInt(status.used, 10) || 0;
                    var max = parseInt(status.max, 10) || 0;
                    var days = parseInt(status.days, 10) || 0;
                    if (days > 0 && max > 0) {
                        var n, disabled = false;
                        if (status.active) {
                            n = used;
                        } else if (used >= max) {
                            n = max;
                            disabled = true;
                        } else {
                            n = used + 1;
                        }
                        var $hold = $('<option/>').attr('value', 'hold').text(msT('profile.hold.option', '{days} days ({used}/{max})', { days: days, used: n, max: max }));
                        if (disabled) $hold.prop('disabled', true);
                        $sel.append($hold);
                        hasHoldOption = true;

                        if (status.active && status.active.ends_at) {
                            $note.text(msT('profile.hold.kept_until', 'Mail on your sticky addresses is kept until {date}.', { date: ttlHoldDate(status.active.ends_at) })).removeClass('d-none');
                        } else if (disabled) {
                            var line = msT('profile.hold.all_used', 'All {max} holds used this year.', { max: max });
                            if (status.next_available_at) line += ' ' + msT('profile.hold.next_available', 'Next one available {date}.', { date: ttlHoldDate(status.next_available_at) });
                            $note.text(line).removeClass('d-none');
                        }
                    }
                }

                var showHold = !!(status && status.active && hasHoldOption);
                $sel.val(showHold ? 'hold' : String(ttlStoredDays));
                ttlSavedValue = showHold ? 'hold' : String(ttlStoredDays);
            }

            function saveTtl(newTtl, successNote) {
                var currentAddress = '';
                try { currentAddress = window.tempMailApp ? window.tempMailApp.currentAddress : ''; } catch(e) {}
                $.post('pro_profile.php', { action: 'update_ttl', ttl: newTtl, address: currentAddress }, function(resp){
                    if (resp && resp.success) {
                        ttlStoredDays = newTtl;
                        renderTtlOptions(ttlHold);
                        ttlSay(successNote || msT('profile.common.saved', 'Saved'), 'ok');
                    } else {
                        renderTtlOptions(ttlHold);
                        ttlSay(resp && resp.error ? resp.error : msT('profile.common.error', 'Error'), 'err');
                    }
                }, 'json').fail(function(){
                    renderTtlOptions(ttlHold);
                    ttlSay(msT('profile.common.request_failed', 'Request failed'), 'err');
                });
            }

            $.post('pro_profile.php', { action: 'get_ttl' }, function(res){
                if (!res || !res.success) return;
                ttlStoredDays = parseInt(res.ttl_days || 1, 10);
                ttlHold = res.retention || null;
                renderTtlOptions(ttlHold);
            }, 'json');

            $('#ttlSelect').on('change', function(){
                var value = String($(this).val() || '');
                $('#ttlHoldConfirm').addClass('d-none');

                if (value === 'hold') {
                    // Inline confirmation, no browser dialog. The option is only
                    // offered when the status allows it, so this is a guard, not
                    // a check the user can normally trip.
                    var used = ttlHold ? (parseInt(ttlHold.used, 10) || 0) : 0;
                    var max = ttlHold ? (parseInt(ttlHold.max, 10) || 0) : 0;
                    if (!ttlHold || !ttlHold.is_pro || !ttlHold.available || (!ttlHold.active && used >= max)) {
                        $(this).val(ttlSavedValue);
                        return;
                    }
                    $('#ttlHoldConfirmText').text(msT('profile.hold.confirm', 'This uses hold {n} of {max}.', { n: ttlHold.active ? used : used + 1, max: max }));
                    $('#ttlHoldConfirm').removeClass('d-none');
                    return;
                }

                var newTtl = parseInt(value, 10);
                if (!(newTtl >= 1 && newTtl <= 7)) {
                    $(this).val(ttlSavedValue);
                    return;
                }

                if (ttlHold && ttlHold.active) {
                    ttlSay(msT('profile.hold.ending', 'Ending hold...'), 'idle');
                    $.post('pro_profile.php', { action: 'retention_hold_end' }, function(res){
                        if (!res || !res.success) {
                            ttlSay(res && res.error ? res.error : msT('profile.common.error', 'Error'), 'err');
                            $('#ttlSelect').val(ttlSavedValue);
                            return;
                        }
                        ttlHold = res.status || ttlHold;
                        saveTtl(newTtl, msT('profile.hold.ended', 'Hold ended. Mail already kept keeps its date.'));
                    }, 'json').fail(function(){
                        ttlSay(msT('profile.common.request_failed', 'Request failed'), 'err');
                        $('#ttlSelect').val(ttlSavedValue);
                    });
                    return;
                }

                saveTtl(newTtl);
            });

            $('#ttlHoldStartBtn').on('click', function(){
                $('#ttlHoldConfirm').addClass('d-none');
                var $btn = $(this).prop('disabled', true);
                ttlSay(msT('profile.hold.starting', 'Starting hold...'), 'idle');
                $.post('pro_profile.php', { action: 'retention_hold_start' }, function(res){
                    if (!res || !res.success) {
                        ttlSay(res && res.error ? res.error : msT('profile.common.error', 'Error'), 'err');
                        $('#ttlSelect').val(ttlSavedValue);
                        return;
                    }
                    ttlHold = res.status || ttlHold;
                    renderTtlOptions(ttlHold);
                    ttlSay(msT('profile.hold.started', 'Hold started'), 'ok');
                }, 'json').fail(function(){
                    ttlSay(msT('profile.common.request_failed', 'Request failed'), 'err');
                    $('#ttlSelect').val(ttlSavedValue);
                }).always(function(){ $btn.prop('disabled', false); });
            });

            $('#ttlHoldCancelBtn').on('click', function(){
                $('#ttlHoldConfirm').addClass('d-none');
                $('#ttlSelect').val(ttlSavedValue);
            });

            // Webhooks: load and manage
            function renderWebhooks(items) {
                var $c = $('#webhookList');
                if (!items || items.length === 0) {
                    $c.html('<p class="text-muted">' + escapeHtml(msT('profile.webhooks.none', 'No webhooks configured.')) + '</p>');
                    return;
                }
                var html = '<div class="list-group">';
                items.forEach(function(w){
                    var cfg = w.config ? JSON.stringify(w.config) : '';
                    var isPaused = w.filter_mode === 'paused';
                    var statusBadge = isPaused
                        ? '<span class="badge bg-warning text-dark ms-2">' + escapeHtml(msT('profile.webhooks.badge_paused', 'Paused')) + '</span>'
                        : '<span class="badge bg-success ms-2">' + escapeHtml(msT('profile.webhooks.badge_active', 'Active')) + '</span>';
                    var pauseBtn = isPaused
                        ? '<button class="btn btn-sm btn-outline-secondary wh-toggle-pause" data-id="'+escapeHtml(w.id)+'" data-mode="all" title="' + escapeHtml(msT('profile.webhooks.resume_title', 'Resume webhook')) + '" aria-label="' + escapeHtml(msT('profile.webhooks.resume_title', 'Resume webhook')) + '"><i class="fas fa-play text-success"></i></button>'
                        : '<button class="btn btn-sm btn-outline-secondary wh-toggle-pause" data-id="'+escapeHtml(w.id)+'" data-mode="paused" title="' + escapeHtml(msT('profile.webhooks.pause_title', 'Pause webhook')) + '" aria-label="' + escapeHtml(msT('profile.webhooks.pause_title', 'Pause webhook')) + '"><i class="fas fa-pause text-warning"></i></button>';
                    // The routing group is the item's third child, not a wrapper
                    // around the other two: style.css styles `.me-3` and
                    // `.btn-group` as *direct* children of `#webhookList
                    // .list-group-item` (which it makes a wrapping flex
                    // container), and an extra wrapper would drop both rules and
                    // let the hook's URL set the row's minimum width. As a third
                    // flex item it takes a line of its own — see .ms-hook-routing
                    // in mailshield.css.
                    html += '<div class="list-group-item d-flex justify-content-between align-items-start">'
                        + '<div class="me-3"><strong>' + escapeHtml(w.name || ('#'+w.id)) + '</strong>' + statusBadge + '<div class="text-muted small">' + escapeHtml(w.kind) + ' — ' + escapeHtml(w.url) + '</div>'
                        + (cfg ? '<div class="text-muted small">' + escapeHtml(msT('profile.webhooks.config_line', 'Config: {config}', { config: cfg })) + '</div>' : '')
                        + '</div>'
                        + '<div class="btn-group">'
                        + pauseBtn
                        + '<button class="btn btn-sm btn-outline-secondary wh-deliveries" data-id="'+escapeHtml(w.id)+'">' + escapeHtml(msT('profile.webhooks.deliveries_btn', 'Deliveries')) + '</button>'
                        + '<button class="btn btn-sm btn-danger wh-delete" data-id="'+escapeHtml(w.id)+'" title="' + escapeHtml(msT('profile.webhooks.delete_title', 'Delete webhook')) + '" aria-label="' + escapeHtml(msT('profile.webhooks.delete_title', 'Delete webhook')) + '"><i class="fas fa-trash"></i></button>'
                        + '</div>'
                        + (hookRoutingAvailable ? renderHookRouting(w) : '')
                        + '</div>';
                });
                html += '</div>';
                if (!hookRoutingAvailable) {
                    // One line for the whole page rather than one per hook: the
                    // migration is an account-wide fact, not a per-hook one.
                    html += '<p class="text-muted small mb-0 mt-2">' + escapeHtml(msT('profile.webhooks.routing_unavailable', 'Address routing is not available yet.')) + '</p>';
                }
                $c.html(html);
            }

            // The "Triggers for" group under one hook: every personal address as
            // a checkbox (checked = linked), plus the hook's Temporary addresses
            // switch. Empty means the hook fires for nothing, which is worth
            // saying out loud rather than leaving as an all-unchecked group.
            function renderHookRouting(w) {
                var linked = w.address_ids || [];
                // Whether any *rendered* box is checked — not whether the hook
                // has link rows. Deleting an address takes its link rows with it,
                // but the hook list in memory is not refetched, so a stale id
                // here would keep the warning hidden on a hook that now fires for
                // nothing.
                var anyLinked = false;
                var out = '<fieldset class="ms-hook-routing" data-hook="'+escapeHtml(w.id)+'">'
                    + '<legend class="ms-hook-routing__legend">' + escapeHtml(msT('profile.webhooks.triggers_for', 'Triggers for')) + '</legend>';
                if (personalAddresses.length === 0) {
                    out += '<p class="form-text text-muted mb-0">' + escapeHtml(msT('profile.addresses.list_empty', 'No sticky addresses yet.')) + '</p>';
                } else {
                    personalAddresses.forEach(function(a){
                        var boxId = 'hookAddr' + escapeHtml(w.id) + '_' + escapeHtml(a.id);
                        // Compared as numbers: the ids come back from PHP as
                        // strings in the list and as ints in the response.
                        var on = false;
                        var target = parseInt(a.id, 10);
                        for (var i = 0; i < linked.length; i++) {
                            if (parseInt(linked[i], 10) === target) { on = true; break; }
                        }
                        if (on) anyLinked = true;
                        out += '<div class="form-check">'
                            + '<input class="form-check-input ms-hook-routing__addr" type="checkbox" id="'+boxId+'" value="'+escapeHtml(a.id)+'"'+(on ? ' checked' : '')+(isProAccount ? '' : ' disabled')+'>'
                            + '<label class="form-check-label" for="'+boxId+'">'+escapeHtml(a.full_address)
                            + (a.hooks_paused ? ' <span class="ms-hook-routing__paused">' + escapeHtml(msT('profile.webhooks.hooks_paused_hint', '(hooks paused)')) + '</span>' : '')
                            + '</label>'
                            + '</div>';
                    });
                }
                var tempId = 'hookTemp' + escapeHtml(w.id);
                out += '<div class="form-check">'
                    + '<input class="form-check-input ms-hook-routing__temp" type="checkbox" id="'+tempId+'"'+(w.include_temporary ? ' checked' : '')+(isProAccount ? '' : ' disabled')+'>'
                    + '<label class="form-check-label" for="'+tempId+'">' + escapeHtml(msT('profile.webhooks.timed_addresses', 'Timed addresses')) + '</label>'
                    + '</div>'
                    + '<p class="ms-hook-routing__empty'+((anyLinked || w.include_temporary) ? ' d-none' : '')+'">' + escapeHtml(msT('profile.webhooks.not_triggered', 'This hook is not triggered for any address.')) + '</p>'
                    + '</fieldset>';
                return out;
            }

            function loadWebhooks() {
                $.getJSON('pro_profile.php?action=webhooks_list', function(res){
                    if (res && res.success) {
                        lastWebhooks = res.webhooks || [];
                        renderWebhooks(lastWebhooks);
                        syncAddressHooksButtons();
                        // Only whether any hook exists is read here — never a
                        // config, which can hold a Pushover token and user key.
                        syncAddressHooksControl(lastWebhooks.length > 0);
                    } else {
                        $('#webhookList').html('<p class="text-danger">' + escapeHtml(msT('profile.webhooks.load_failed', 'Could not load webhooks')) + '</p>');
                    }
                }).fail(function(){ $('#webhookList').html('<p class="text-danger">' + escapeHtml(msT('profile.common.request_failed', 'Request failed')) + '</p>'); });
            }

            // --- Per-hook address routing (#251 step 5). One change saves the
            // hook's *whole* set — what should be linked, not a diff — so a
            // concurrent edit on another tab cannot merge into a set nobody
            // asked for. The response is authoritative and re-renders the list.
            $(document).on('change', '.ms-hook-routing__addr, .ms-hook-routing__temp', function(){
                var $box = $(this);
                var $group = $box.closest('.ms-hook-routing');
                var hookId = $group.data('hook');
                if (!hookId && hookId !== 0) return;
                var ids = [];
                $group.find('.ms-hook-routing__addr:checked').each(function(){
                    ids.push($(this).val());
                });
                var includeTemp = $group.find('.ms-hook-routing__temp').is(':checked');
                $group.find('input').prop('disabled', true);
                $.post('pro_profile.php', {
                    action: 'webhook_set_addresses',
                    id: hookId,
                    address_ids: ids,
                    include_temporary: includeTemp ? '1' : '0'
                }, function(res){
                    if (res && res.success) {
                        var target = String(hookId);
                        lastWebhooks.forEach(function(w){
                            if (String(w.id) === target) {
                                w.address_ids = res.address_ids || [];
                                w.include_temporary = !!res.include_temporary;
                            }
                        });
                        renderWebhooks(lastWebhooks);
                        syncAddressHooksButtons();
                    } else {
                        $box.prop('checked', !$box.prop('checked'));
                        $group.find('input').prop('disabled', !isProAccount);
                        alert((res && res.error) ? res.error : msT('profile.webhooks.selection_failed', 'Could not save the address selection'));
                    }
                }, 'json').fail(function(){
                    $box.prop('checked', !$box.prop('checked'));
                    $group.find('input').prop('disabled', !isProAccount);
                    alert(msT('profile.common.request_failed', 'Request failed'));
                });
            });

            // One line in the webhook form's message area, set as text: it may be a server message.
            function whSay(cls, text) {
                $('#whMsg').empty().append($('<div></div>').addClass(cls).text(text));
            }

            $('#whCreateBtn').on('click', function(){
                var name = $('#whName').val().trim();
                var url = $('#whUrl').val().trim();
                var kind = $('#whKind').val();
                var config = $('#whConfig').val().trim();
                var secret = $('#whSecret').val().trim();
                if (!url) { whSay('text-danger', msT('profile.webhooks.error_url_required', 'URL is required')); return; }
                var post = { action: 'webhook_create', name: name, url: url, kind: kind };
                if (config) post.config = config;
                if (secret) post.secret = secret;
                $('#whCreateBtn').prop('disabled', true);
                whSay('text-info', msT('profile.addresses.creating', 'Creating...'));
                $.post('pro_profile.php', post, function(r){
                    $('#whCreateBtn').prop('disabled', false);
                    if (r && r.success) {
                        whSay('text-success', msT('profile.webhooks.created', 'Created'));
                        $('#whName,#whUrl,#whConfig,#whSecret').val('');
                        loadWebhooks();
                    } else {
                        whSay('text-danger', r && r.error ? r.error : msT('profile.webhooks.failed', 'Failed'));
                    }
                }, 'json').fail(function(xhr, status, err){
                    $('#whCreateBtn').prop('disabled', false);
                    var msg = msT('profile.common.request_failed', 'Request failed');
                    try {
                        console.error('webhook_create failed', status, err, xhr && xhr.status, xhr && xhr.responseText);
                        var resp = (xhr && xhr.responseText) ? xhr.responseText : null;
                        if (resp) {
                            // Try to parse JSON error message if present
                            try {
                                var j = JSON.parse(resp);
                                if (j && j.error) msg = j.error;
                            } catch (e) {
                                // Not JSON — include a short snippet
                                msg = msT('profile.webhooks.request_failed_detail', 'Request failed: {detail}', { detail: (resp.length > 200 ? resp.substring(0,200) + '...' : resp) });
                            }
                        }
                    } catch (e) {
                        // ignore
                    }
                    whSay('text-danger', msg);
                });
            });

            $(document).on('click', '.wh-toggle-pause', function(){
                var id = $(this).data('id');
                var mode = $(this).data('mode'); // 'all' to resume, 'paused' to pause
                if (!id || !mode) return;
                var $btn = $(this).prop('disabled', true);
                $.post('pro_profile.php', { action: 'webhook_set_filter_mode', id: id, filter_mode: mode }, function(r){
                    $btn.prop('disabled', false);
                    if (r && r.success) {
                        loadWebhooks();
                    } else {
                        alert(r && r.error ? r.error : msT('profile.webhooks.update_failed', 'Failed to update webhook'));
                    }
                }, 'json').fail(function(){ $btn.prop('disabled', false); alert(msT('profile.common.request_failed', 'Request failed')); });
            });

            $(document).on('click', '.wh-delete', function(){
                var id = $(this).data('id');
                if (!id) return;
                if (!confirm(msT('profile.webhooks.delete_confirm', 'Delete webhook?'))) return;
                var $btn = $(this).prop('disabled', true);
                $.post('pro_profile.php', { action: 'webhook_delete', id: id }, function(r){
                    $btn.prop('disabled', false);
                    if (r && r.success) {
                        loadWebhooks();
                    } else {
                        alert(r && r.error ? r.error : msT('profile.addresses.delete_failed', 'Failed to delete'));
                    }
                }, 'json').fail(function(){ $btn.prop('disabled', false); alert(msT('profile.common.request_failed', 'Request failed')); });
            });

            // The stored status word is shown in the page's language; the stored and API
            // value is never changed, and a word without a text is shown as it is.
            function deliveryStatusLabel(status) {
                var known = { pending: 'pending', succeeded: 'succeeded', success: 'success', failed: 'failed' };
                var word = String(status);
                return Object.prototype.hasOwnProperty.call(known, word) ? msT('profile.webhooks.status_' + word, word) : word;
            }

            $(document).on('click', '.wh-deliveries', function(){
                var id = $(this).data('id');
                if (!id) return;
                var $btn = $(this).prop('disabled', true);
                $.getJSON('pro_profile.php?action=webhook_deliveries&webhook_id=' + id + '&limit=30', function(r){
                    $btn.prop('disabled', false);
                    if (r && r.success) {
                        var out = '<div class="small">';
                        if (!r.deliveries || r.deliveries.length === 0) out += escapeHtml(msT('profile.webhooks.deliveries_none', 'No deliveries yet.'));
                        else {
                            r.deliveries.forEach(function(d){
                                out += '<div class="mb-2">' + escapeHtml(msT('profile.webhooks.delivery_line', '[{status}] attempts={attempts} created={created}', { status: deliveryStatusLabel(d.status), attempts: d.attempts, created: d.created_at })) + '<div class="text-muted small">' + escapeHtml(msT('profile.webhooks.delivery_error', 'error: {error}', { error: d.last_error || '' })) + '</div></div>';
                            });
                        }
                        out += '</div>';
                        // Show in modal-like alert
                        var $w = $('<div class="alert alert-secondary mt-2" id="whDeliveriesBox">'+out+'<div class="mt-2"><button class="btn btn-sm btn-secondary" id="whDeliveriesClose">' + escapeHtml(msT('profile.webhooks.close', 'Close')) + '</button></div></div>');
                        $('#webhookList').prepend($w);
                        $('#whDeliveriesClose').on('click', function(){ $w.remove(); });
                    } else {
                        alert(r && r.error ? r.error : msT('profile.webhooks.deliveries_failed', 'Failed to fetch deliveries'));
                    }
                }).fail(function(){ $btn.prop('disabled', false); alert(msT('profile.common.request_failed', 'Request failed')); });
            });

            // Initial load
            loadWebhooks();

            // Wire webhook kind -> placeholder behaviour (do not overwrite user input)
            $('#whKind').on('change', function(){
                try {
                    var k = $(this).val();
                    var curNameVal = ($('#whName').val() || '').trim();
                    if (k === 'pushover') {
                        // Set placeholder for pushover (do not set .val())
                        if (!curNameVal) {
                            $('#whName').attr('placeholder', msT('profile.webhooks.name_placeholder_pushover', 'My Pushover'));
                        }
                        $('#whUrl').val('https://api.pushover.net/1/messages.json');
                        // Pretty-print JSON config
                        var curCfg = ($('#whConfig').val() || '').trim();
                        if (!curCfg) {
                            $('#whConfig').val(JSON.stringify({ token: 'secret_token', user: 'pushover_user_key' }));
                        }
                    } else {
                        // Generic (or other) kind: set placeholder to 'My webhook' when name not filled
                        if (!curNameVal) {
                            $('#whName').attr('placeholder', msT('profile.webhooks.name_placeholder_generic', 'My webhook'));
                        }
                        // Clear kind-specific fields if they appear to be pushover defaults
                        if ($('#whUrl').val() === 'https://api.pushover.net/1/messages.json') {
                            $('#whUrl').val('');
                        }
                        var cfg = ($('#whConfig').val() || '').trim();
                        if (cfg && cfg.indexOf('pushover') !== -1) {
                            $('#whConfig').val('');
                        }
                    }
                } catch (e) {
                    console.warn('Failed applying webhook-kind presets', e);
                }
            });

            // Apply placeholder presets based on current selection on page load
            $('#whKind').trigger('change');

            // --- Feed URL helpers, shared by the account-wide feed below and the
            // per-address feeds in the Personal addresses card (#162). ---
            function buildFeedUrl(token) {
                var base = window.location.origin || (window.location.protocol + '//' + window.location.hostname);
                return base + '/pro_feed.php?token=' + encodeURIComponent(token || '');
            }

            // Flash a short-lived "Copied" note directly after $anchor.
            function flashCopied($anchor) {
                $anchor.parent().find('.feed-copied').remove();
                var $msg = $('<div class="feed-copied text-success small ms-2"></div>').text(msT('profile.account.invite_copied', 'Copied'));
                $anchor.after($msg);
                setTimeout(function(){ $msg.fadeOut(300, function(){ $(this).remove(); }); }, 1500);
            }

            function copyFeedUrl(url, $anchor) {
                if (!url) return;
                if (!navigator.clipboard) { alert(msT('profile.feeds.copy_failed', 'Could not copy to clipboard')); return; }
                navigator.clipboard.writeText(url).then(function(){
                    flashCopied($anchor);
                }).catch(function(){ alert(msT('profile.feeds.copy_failed', 'Could not copy to clipboard')); });
            }

            function openFeedUrl(url) {
                if (!url) return;
                window.open(url, '_blank');
            }

            // Every value interpolated into row HTML goes through this — the
            // address local part is validated server-side, but row markup is
            // built as a string and must not trust it.
            function escapeHtml(value) {
                return String(value)
                    .replace(/&/g, '&amp;')
                    .replace(/</g, '&lt;')
                    .replace(/>/g, '&gt;')
                    .replace(/"/g, '&quot;')
                    .replace(/'/g, '&#39;');
            }

            // Load or create feed token and wire UI (display full URL in the input)
            function loadFeedToken() {
                // POST, not GET: feed_get_token mints a token on first use,
                // so pro_profile.php treats it as a state-changing action.
                $.post('pro_profile.php', { action: 'feed_get_token' }, function(res) {
                    if (res && res.success) {
                        var feedUrl = buildFeedUrl(res.token);
                        $('#feedUrlInput').val(feedUrl);
                        $('#openFeedBtn').attr('data-feed', feedUrl);
                    } else {
                        $('#feedUrlInput').val(msT('profile.feeds.unavailable', 'Unavailable'));
                        $('#openFeedBtn').removeAttr('data-feed');
                    }
                }, 'json').fail(function(){ $('#feedUrlInput').val(msT('profile.common.request_failed', 'Request failed')); $('#openFeedBtn').removeAttr('data-feed'); });
            }

            $('#copyFeedToken').on('click', function(){
                copyFeedUrl($('#feedUrlInput').val() || '', $('#feedUrlInput'));
            });

            $('#openFeedBtn').on('click', function(){
                openFeedUrl($(this).attr('data-feed') || $('#feedUrlInput').val() || '');
            });

            $('#regenFeedToken').on('click', function(){
                if (!confirm(msT('profile.feeds.regen_confirm', 'Regenerating the feed token will invalidate existing subscriptions. Continue?'))) return;
                var $btn = $(this).prop('disabled', true);
                $.post('pro_profile.php', { action: 'feed_regenerate' }, function(r){
                    $btn.prop('disabled', false);
                    if (r && r.success) {
                        var feedUrl = buildFeedUrl(r.token);
                        $('#feedUrlInput').val(feedUrl);
                        $('#openFeedBtn').attr('data-feed', feedUrl);
                    } else {
                        alert(r && r.error ? r.error : msT('profile.feeds.regen_failed', 'Failed to regenerate token'));
                    }
                }, 'json').fail(function(){ $btn.prop('disabled', false); alert(msT('profile.common.request_failed', 'Request failed')); });
            });

            // Delete account handler
            $('#deleteAccountBtn').on('click', function(){
                if (!confirm(msT('profile.delete.confirm', 'Delete account? This will permanently remove your Pro account and cannot be undone. Continue?')<?php if ($deleteNotice !== '') : ?> + '\n\n' + <?php echo json_encode($deleteNotice, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?><?php endif; ?>)) return;
                var $btn = $(this).prop('disabled', true);
                $.post('pro_profile.php', { action: 'delete_account' }, function(r){
                    if (r && r.success) {
                        // Indicate mail sent and disable button
                        $btn.text(msT('profile.delete.mail_sent_btn', 'Mail sent')).removeClass('btn-danger').addClass('btn-success').prop('disabled', true);
                        profileAlert('success', msT('profile.delete.sent', 'A confirmation link has been sent to your email. Click the link to complete account deletion.'));
                    } else {
                        $btn.prop('disabled', false);
                        profileAlert('danger', r && r.error ? r.error : msT('profile.delete.failed', 'Failed to create deletion request'));
                    }
                }, 'json').fail(function(){ $btn.prop('disabled', false); profileAlert('danger', msT('profile.common.request_failed', 'Request failed')); });
            });

            // Load token initially
            loadFeedToken();
        });
    </script>

    <script>
    /**
     * Marks the settings group the reader is actually looking at.
     *
     * Kept out of the block above on purpose: it is read-only and independent of
     * the profile handlers, so it shares no state with them and cannot affect
     * what any of them post. Navigation itself stays anchored and script-free —
     * this only reflects scroll position, and the markup already carries the
     * marker for the first group, so a browser without IntersectionObserver or
     * without JS shows a correct, if static, rail.
     */
    (function () {
        var root = document.querySelector('.ms-settings');
        if (!root) return;

        var links = {};
        Array.prototype.forEach.call(root.querySelectorAll('.ms-settings__rail-link'), function (a) {
            var id = (a.getAttribute('href') || '').replace('#', '');
            if (id) links[id] = a;
        });

        var sections = Array.prototype.slice.call(root.querySelectorAll('.ms-settings__section'));
        if (!sections.length) return;

        // The heading of a section an anchor jumped to sits this far down the
        // viewport, so that is the line the "current" section is measured
        // against — not the very top, which the heading never reaches.
        var offset = parseFloat(getComputedStyle(sections[0]).scrollMarginTop) || 0;
        var current = '';
        var ticking = false;

        function mark(id) {
            if (id === current || !links[id]) return;
            current = id;
            Object.keys(links).forEach(function (key) {
                if (key === id) {
                    links[key].setAttribute('aria-current', 'location');
                } else {
                    links[key].removeAttribute('aria-current');
                }
            });
        }

        function update() {
            ticking = false;
            // The last section to have crossed the line is the one in view.
            var best = sections[0].id;
            for (var i = 0; i < sections.length; i++) {
                if (sections[i].getBoundingClientRect().top <= offset + 1) best = sections[i].id;
            }
            // The final group cannot be scrolled to the line, so the bottom of
            // the page counts as being in it.
            if (window.scrollY + window.innerHeight >= document.documentElement.scrollHeight - 2) {
                best = sections[sections.length - 1].id;
            }
            mark(best);
        }

        function onScroll() {
            if (ticking) return;
            ticking = true;
            window.requestAnimationFrame(update);
        }

        window.addEventListener('scroll', onScroll, { passive: true });
        window.addEventListener('resize', onScroll);
        update();
    })();
    </script>

    <script>
    /**
     * Show/hide toggles for password fields.
     *
     * Generic by design: each button names its input in `data-target`, so one
     * binding covers all three fields on this page and a further field needs
     * markup only. The profile page does not load the inbox script (it polls),
     * so the binding is repeated here rather than shared.
     *
     * The buttons carry `type="button"` in the markup. That matters more here
     * than on the auth pages: the three fields sit inside one large settings
     * form, so an untyped button would submit every setting on the page.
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
                btn.setAttribute('aria-label', masked ? msT('profile.password.hide', 'Hide password') : msT('profile.password.show', 'Show password'));
            });
        });
    })();
    </script>
</body>
</html>
