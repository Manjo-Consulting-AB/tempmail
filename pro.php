<?php
/**
 * Enkel dashboard för inloggade pro-användare
 */
require_once 'config.php';
session_start();
// A suspended account is signed out before anything trusts the session.
if (function_exists('proSessionEndIfSuspended')) {
    proSessionEndIfSuspended();
}
if (function_exists('i18nUseAppLocale')) {
    i18nUseAppLocale($pdo, isset($_SESSION['pro_user_id']) ? (int) $_SESSION['pro_user_id'] : null, $_SERVER, $config['i18n'] ?? []);
}

// Shared inbox links always open the public reader, never this dashboard.
// app.js used to build the share link from the current page, so links shared
// from here pointed at pro.php and sent recipients to the login. This page
// never reads ?address=, so hand any such request to inbox.php - logged in or
// not - to keep the links already sent working.
if (isset($_GET['address']) && is_string($_GET['address'])
    && preg_match('/^[a-f0-9]{8,16}$/i', $_GET['address'])) {
    header('Location: inbox.php?address=' . urlencode($_GET['address']), true, 302);
    exit;
}

if (!isset($_SESSION['pro_user_id'])) {
    header('Location: pro_login.php');
    exit;
}
$email = $_SESSION['pro_user_email'];
// Fetch current pro user TTL preference
$proTtl = 1;
try {
    $stmt = $pdo->prepare("SELECT COALESCE(address_ttl_days, 1) AS ttl_days FROM pro_users WHERE id = ? LIMIT 1");
    $stmt->execute([$_SESSION['pro_user_id']]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($row && isset($row['ttl_days'])) {
        $proTtl = (int)$row['ttl_days'];
    }
} catch (Exception $e) {
    // ignore and keep default
}

// Fetch pro_expires_at for display
$proExpires = null;
try {
    $pstmt = $pdo->prepare("SELECT pro_expires_at FROM pro_users WHERE id = ? LIMIT 1");
    $pstmt->execute([$_SESSION['pro_user_id']]);
    $pr = $pstmt->fetch(PDO::FETCH_ASSOC);
    if ($pr) $proExpires = $pr['pro_expires_at'] ?? null;
} catch (Exception $e) {
    // ignore
}
$isProAccount = proUserIsPro((int)$_SESSION['pro_user_id']);

// Fetch the most recent active temporary email for this pro user (if any)
$initialAddress = null;
$initialExpires = null;
try {
    // Prefer 'unique_address' column if present, otherwise use 'address'
    $col = 'unique_address';
    $colStmt = $pdo->query("SHOW COLUMNS FROM temp_emails LIKE 'unique_address'");
    if ($colStmt->rowCount() === 0) {
        $col = 'address';
    }
        // Detect presence of is_personal column and exclude personal addresses from the "temporary address" field
        $hasIsPersonal = false;
        try {
            $ipStmt = $pdo->query("SHOW COLUMNS FROM temp_emails LIKE 'is_personal'");
            $hasIsPersonal = ($ipStmt && $ipStmt->rowCount() > 0);
        } catch (Exception $_) {
            $hasIsPersonal = false;
        }

        $whereExtra = $hasIsPersonal ? 'AND is_personal = 0' : '';
    $ae = $pdo->prepare("SELECT $col AS local_part, expires_at FROM temp_emails WHERE pro_user_id = ? $whereExtra AND expires_at > NOW() ORDER BY created_at DESC LIMIT 1");
    $ae->execute([$_SESSION['pro_user_id']]);
    $ar = $ae->fetch(PDO::FETCH_ASSOC);
    if ($ar && !empty($ar['local_part'])) {
        $initialAddress = $ar['local_part'];
        $initialExpires = $ar['expires_at'] ?? null;
    }
} catch (Exception $e) {
    // ignore
}

// Fetch pending profile changes for the logged-in user (unconfirmed)
$pendingChanges = [];
try {
    $pstmt = $pdo->prepare("SELECT id, action, data, created_at, expires_at FROM pending_profile_changes WHERE user_id = ? AND used = 0 AND action <> 'undo_update_email' ORDER BY created_at DESC");
    $pstmt->execute([$_SESSION['pro_user_id']]);
    $pendingChanges = $pstmt->fetchAll(PDO::FETCH_ASSOC);
} catch (Exception $e) {
    // ignore
}

// The mail domain, escaped, for the rail and the empty state. The JS config
// block below prints it unescaped exactly as it always has, so it is read a
// second time here rather than changing that block's output.
$msDomain = htmlspecialchars((string)($config['email']['domain'] ?? ''), ENT_QUOTES, 'UTF-8');
?>
<!DOCTYPE html>
<html lang="<?php echo htmlspecialchars(i18nLocale(), ENT_QUOTES, 'UTF-8'); ?>">
<head>

    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="theme-color" content="#FAFAF9">
    <meta name="robots" content="noindex, nofollow">
    <title><?php echo te('app.common.title'); ?></title>
<?php require __DIR__ . '/partials/favicons.php'; ?>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css" rel="stylesheet">
    <link href="assets/css/style.css" rel="stylesheet">
    <script>
    window.tempMailConfig = {
        domain: '<?php echo $config['email']['domain']; ?>',
        refreshRate: 10000,
        maxEmailPreview: 150,
        urlAddress: <?php echo json_encode($initialAddress); ?>,
        urlExpiresAt: <?php echo json_encode($initialExpires); ?>,
        proExpiresAt: <?php echo json_encode($proExpires); ?>,
        isProAccount: <?php echo json_encode($isProAccount); ?>
    };
    // Mark this page as served for a logged-in pro user
    window.tempMailConfig.isPro = true;
    // Personal-address blacklist (local parts) - keep in sync with server
    window.personalAddressBlacklist = <?php echo json_encode(array_values(['jj', 'roland'])); ?>;
    </script>
    <link href="assets/css/mailshield-fonts.css?v=<?php echo @filemtime(__DIR__ . '/assets/css/mailshield-fonts.css') ?: 1; ?>" rel="stylesheet">
    <link href="assets/css/mailshield.css?v=<?php echo @filemtime(__DIR__ . '/assets/css/mailshield.css') ?: 1; ?>" rel="stylesheet">
    <link href="assets/css/mailshield-bootstrap.css?v=<?php echo @filemtime(__DIR__ . '/assets/css/mailshield-bootstrap.css') ?: 1; ?>" rel="stylesheet">
</head>
<body>
    <div class="main-container">
        <!-- Header. The nav (#116) carries the identity now, so the old page
             title and its lead paragraph are gone — the lead was a description
             of a setting, not a headline. #proExpiryLine comes from
             partials/nav.php, which the require below renders before the
             script that writes into it. -->
        <div class="header">
            <?php require 'partials/nav.php'; ?>
            <script>
            (function(){
                try {
                    var ex = window.tempMailConfig && window.tempMailConfig.proExpiresAt ? window.tempMailConfig.proExpiresAt : null;
                    // The four texts, in this request's language ({date} is filled in below).
                    var L = <?php echo json_encode([
                        'free' => t('app.common.expiry_free'),
                        'lifetime' => t('app.common.expiry_lifetime'),
                        'expired' => t('app.common.expiry_expired', ['date' => '{date}']),
                        'expires' => t('app.common.expiry_expires', ['date' => '{date}']),
                    ], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE); ?>;
                    if (!(window.tempMailConfig && window.tempMailConfig.isProAccount)) {
                        document.getElementById('proExpiryLine').textContent = L.free;
                        return;
                    }
                    if (!ex) {
                        document.getElementById('proExpiryLine').textContent = L.lifetime;
                        return;
                    }
                    var d = new Date(String(ex).replace(' ', 'T') + 'Z');
                    var dd = String(d.getUTCDate()).padStart(2, '0');
                    var mm = String(d.getUTCMonth() + 1).padStart(2, '0');
                    var yyyy = d.getUTCFullYear();
                    var dateOnly = dd + '/' + mm + '/' + yyyy;
                    var now = new Date();
                    var diffMs = d - now;
                    if (diffMs <= 0) {
                        document.getElementById('proExpiryLine').textContent = L.expired.replace('{date}', dateOnly);
                        document.getElementById('proExpiryLine').style.color = '#ff6b6b';
                    } else {
                        document.getElementById('proExpiryLine').textContent = L.expires.replace('{date}', dateOnly);
                    }
                } catch (e) {
                    // ignore
                }
            })();
            </script>
        </div>

        <main class="ms-dash">
            <h1 class="ms-dash__title"><?php echo te('app.pro.heading'); ?></h1>

            <div class="ms-dash__grid">
                <!-- The inbox is the page, in two boxes: the address header up
                     here and the message list below it. Kept apart so a phone
                     can put the rail's address rows — which filter the list —
                     between them instead of under every message; above 1100px
                     they are drawn as the single frame they have always been
                     and the rail sits beside them. The frame, its rows and the
                     statistics footnote are the ones #117 built for inbox.php. -->
                <div class="ms-dash__inbox">
                    <div class="ms-inbox__frame">
                        <?php if (!empty($pendingChanges)): ?>
                        <!-- Pending profile changes: an inline notice at the top of
                             the frame rather than a card of its own. The `card`,
                             `card-header`, `badge` and `list-group-item` classes are
                             kept as hooks — the inbox script reaches for all four by
                             name when a change is cancelled — and restyled by the
                             Dashboard section of assets/css/mailshield.css. -->
                        <div class="card ms-pending">
                            <div class="card-header ms-pending__head">
                                <h2 class="ms-pending__title"><?php echo te('app.pro.pending_title'); ?></h2>
                                <span class="badge bg-warning"><?php echo te('app.pro.pending_badge', ['count' => count($pendingChanges)]); ?></span>
                            </div>
                            <ul class="list-group ms-pending__list">
                                <?php foreach ($pendingChanges as $pc):
                                    $d = json_decode($pc['data'], true);
                                    $label = htmlspecialchars($pc['action']);
                                    $detail = '';
                                    if ($pc['action'] === 'update_email' && isset($d['new_email'])) {
                                        $detail = t('app.pro.pending_new_email', ['email' => (string) $d['new_email']]);
                                    } elseif ($pc['action'] === 'set_password') {
                                        $detail = t('app.pro.pending_password');
                                    }
                                ?>
                                <li id="pending-item-<?php echo $pc['id']; ?>" class="list-group-item ms-pending__item">
                                    <div class="ms-pending__body">
                                        <strong class="ms-pending__action"><?php echo $label; ?></strong>
                                        <div class="ms-pending__detail"><?php echo htmlspecialchars($detail); ?></div>
                                        <div class="ms-pending__meta"><?php echo te('app.pro.requested', ['time' => (string) $pc['created_at']]); ?></div>
                                        <div class="ms-pending__meta"><?php echo te('app.pro.expires', ['time' => (string) $pc['expires_at']]); ?></div>
                                        <a href="#" class="resend-pending-link ms-pending__resend" data-id="<?php echo $pc['id']; ?>"><?php echo te('app.pro.resend'); ?></a>
                                    </div>
                                    <button class="btn btn-sm btn-outline-danger btn-cancel-pending" data-id="<?php echo $pc['id']; ?>"><?php echo te('app.pro.cancel'); ?></button>
                                </li>
                                <?php endforeach; ?>
                            </ul>
                        </div>
                        <?php endif; ?>

                        <!-- Initial address generator (visas tills adress är skapad) -->
                        <div id="initial-generator" class="ms-inbox__empty">
                            <h2 class="ms-inbox__empty-title"><?php echo te('app.common.click_to_get'); ?></h2>
                            <button id="generateBtn" class="btn btn-primary btn-lg">
                                <i class="fas fa-magic" aria-hidden="true"></i> <?php echo te('app.common.get_address'); ?>
                            </button>
                        </div>

                        <!-- E-postadress display (visas när adress är skapad) -->
                        <div class="email-container d-none">
                            <div class="ms-inbox__head">
                                <div class="ms-inbox__id">
                                    <p class="ms-eyebrow ms-inbox__label"><?php echo te('app.common.address_label'); ?></p>
                                    <h2 class="email-address ms-inbox__addr" id="currentEmail" tabindex="0"></h2>
                                    <p class="ms-inbox__meta">
                                        <span id="privacyIndicator" class="d-none ms-inbox__privacy"><i class="fas fa-lock" aria-hidden="true"></i> <span id="privacyText"><?php echo te('app.common.privacy_private'); ?></span></span>
                                        <span class="ms-inbox__validity"><i class="fas fa-clock" aria-hidden="true"></i> <span id="validityText"><?php echo te('app.common.validity', ['hours' => 24]); ?></span></span>
                                    </p>
                                </div>

                                <div class="ms-inbox__actions">
                                    <button id="copyBtn" class="btn btn-primary">
                                        <i class="fas fa-copy" aria-hidden="true"></i> <?php echo te('app.common.copy_address'); ?>
                                    </button>
                                    <button id="refreshBtn" class="btn btn-outline-secondary">
                                        <i class="fas fa-sync-alt" aria-hidden="true"></i> <?php echo te('app.common.refresh'); ?>
                                    </button>
                                    <button id="shareBtn" class="btn btn-outline-secondary">
                                        <i class="fas fa-share-alt" aria-hidden="true"></i> <?php echo te('app.common.share_link'); ?>
                                    </button>
                                    <!-- Second way into the generator. It carries the
                                         other id the inbox script's delegated handler
                                         answers to ('#generateBtn, #newAddressBtn')
                                         instead of a second #generateBtn: duplicate ids
                                         are invalid, and getElementById only ever finds
                                         the first — the empty state above. -->
                                    <button id="newAddressBtn" class="btn btn-outline-secondary">
                                        <i class="fas fa-plus" aria-hidden="true"></i> <?php echo te('app.common.new_address'); ?>
                                    </button>
                                </div>
                            </div>
                        </div>
                    </div>

                    <!-- The message list. A box of its own rather than the
                         lower half of the frame above: the Addresses filter
                         rows belong between the two on a phone, and above
                         1100px the two boxes are drawn as the one frame they
                         have always been. The second `email-container` is not a
                         duplicate — the inbox script toggles both by class, so
                         the head above and the list here appear and disappear
                         together. -->
                    <div class="ms-dash__messages">
                        <div class="email-container d-none">
                            <div class="ms-inbox__listbar">
                                <div class="ms-inbox__count">
                                    <span id="emailCount">0</span>
                                    <span><?php echo te('app.common.messages'); ?></span>
                                    <button id="imageToggle" class="btn btn-sm btn-outline-secondary" title="<?php echo te('app.common.block_images_title'); ?>">
                                        <i class="fas fa-image" aria-hidden="true"></i>
                                    </button>
                                </div>
                                <div class="ms-inbox__freshness">
                                    <span class="status-indicator"><i class="fas fa-circle" aria-hidden="true"></i> <?php echo te('app.common.status_ready'); ?></span>
                                    <span class="ms-inbox__updated"><?php echo tHtml('app.common.last_updated', [], ['time' => '<span id="lastUpdate">' . te('app.common.never') . '</span>']); ?></span>
                                </div>
                            </div>

                            <!-- Aktivt adressfilter. Raden hålls dold tills
                                 app.js visar den; adressen skrivs in som text i
                                 #addressFilterLabel av syncAddressFilterUI(). -->
                            <div class="ms-inbox__filter" id="addressFilterBar" hidden>
                                <span class="ms-chip ms-inbox__filter-chip">
                                    <i class="fas fa-filter" aria-hidden="true"></i>
                                    <span><?php echo tHtml('app.pro.filtered_by', [], ['address' => '<strong id="addressFilterLabel"></strong>']); ?></span>
                                </span>
                                <button type="button" class="ms-address-filter-clear"><?php echo te('app.pro.clear_filter'); ?></button>
                            </div>

                            <!-- E-postlista -->
                            <div class="email-list" id="emailList">
                                <!-- E-postmeddelanden läses in här via JavaScript -->
                            </div>
                        </div>

                        <!-- Statistik: the signed-in account's own numbers (get_stats in index.php). The system-wide totals live on the landing page. -->
                        <div class="ms-inbox__stats" id="userStats">
                            <div class="ms-inbox__stat">
                                <span class="ms-inbox__stat-n" id="statsEmails">0</span>
                                <span class="ms-inbox__stat-l"><?php echo te('app.common.stat_emails'); ?></span>
                            </div>
                            <div class="ms-inbox__stat">
                                <span class="ms-inbox__stat-n" id="statsReceived24h">0</span>
                                <span class="ms-inbox__stat-l"><?php echo te('app.common.stat_received', ['hours' => 24]); ?></span>
                            </div>
                            <div class="ms-inbox__stat">
                                <span class="ms-inbox__stat-n" id="statsAddresses">0</span>
                                <span class="ms-inbox__stat-l"><?php echo te('app.common.stat_addresses'); ?></span>
                            </div>
                            <div class="ms-inbox__stat">
                                <span class="ms-inbox__stat-n" id="statsStorage">&ndash;</span>
                                <span class="ms-inbox__stat-l"><?php echo te('app.common.stat_storage'); ?></span>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- The rail. Creating and deleting addresses stays on the
                     profile page (the hint below links there); a row here
                     filters the inbox on that address instead of navigating. -->
                <div class="ms-dash__rail">
                    <section class="ms-rail__group" aria-labelledby="railAddressesTitle">
                        <h2 class="ms-eyebrow ms-rail__title" id="railAddressesTitle"><?php echo te('app.pro.addresses'); ?></h2>
                        <ul class="ms-rail__addrs" id="railAddressList" role="list"></ul>
                        <p class="ms-rail__hint">
                            <?php echo tHtml('app.pro.manage_hint', [], ['settings' => '<a href="pro_profile_page.php">', 'settings_end' => '</a>']); ?>
                        </p>
                    </section>

                    <section class="ms-rail__group" aria-labelledby="railTtlTitle">
                        <h2 class="ms-eyebrow ms-rail__title" id="railTtlTitle"><?php echo te('app.pro.default_lifetime'); ?></h2>
                        <label class="ms-visually-hidden" for="ttlSelect"><?php echo te('app.pro.default_lifetime'); ?></label>
                        <select id="ttlSelect" class="form-select ms-rail__select">
                            <?php for ($d=1;$d<=7;$d++): ?>
                                <option value="<?php echo $d; ?>" <?php echo ($d === $proTtl) ? 'selected' : ''; ?>><?php echo htmlspecialchars(tp('app.pro.ttl_days', $d), ENT_QUOTES, 'UTF-8'); ?></option>
                            <?php endfor; ?>
                        </select>
                        <div id="ttlMsg"></div>
                        <p class="ms-rail__hint"><?php echo te('app.pro.ttl_hint'); ?></p>
                    </section>
                </div>
            </div>
        </main>
    </div>

    <!-- E-post Modal -->
    <div class="modal fade" id="emailModal" tabindex="-1" aria-labelledby="emailModalLabel" aria-hidden="true">
        <div class="modal-dialog modal-main modal-fullscreen-sm-down">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title" id="emailModalLabel"><?php echo te('app.common.modal_title'); ?></h5>
                    <div class="d-flex align-items-center">
                        <button id="modalShowImagesBtn" type="button" class="btn btn-sm btn-outline-secondary me-2" title="<?php echo te('app.common.show_images_title'); ?>"><?php echo te('app.common.show_images'); ?></button>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="<?php echo te('app.common.close'); ?>"></button>
                    </div>
                </div>
                <div class="modal-body">
                    <div class="row mb-3">
                        <div class="col-sm-3"><strong><?php echo te('app.common.from'); ?></strong></div>
                        <div class="col-sm-9" id="emailFrom"></div>
                    </div>
                    <div class="row mb-3">
                        <div class="col-sm-3"><strong><?php echo te('app.common.to'); ?></strong></div>
                        <div class="col-sm-9" id="emailTo"></div>
                    </div>
                    <div class="row mb-3">
                        <div class="col-sm-3"><strong><?php echo te('app.common.date'); ?></strong></div>
                        <div class="col-sm-9" id="emailDate"></div>
                    </div>
                    <hr>
                    <div class="email-content" id="emailContent">
                        <!-- Email content loaded here -->
                    </div>
                    <div id="emailAttachments" class="mt-3" style="display:none">
                        <h6><?php echo te('app.common.attachments'); ?></h6>
                        <!-- Attachment links injected here -->
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal"><?php echo te('app.common.close'); ?></button>
                </div>
            </div>
        </div>
    </div>

    <!-- Footer -->
    <footer class="text-center mt-5 py-4">
        <div class="container">
            <p class="text-light mb-0">
                <small><?php echo te('app.common.footer', ['version' => (string) ($config['app']['version'] ?? '')]); ?></small>
            </p>
            <p class="text-light mb-0 mt-1">
                <small>&copy; <?php echo date('Y'); ?> Manjo Consulting AB</small>
            </p>
        </div>
    </footer>

    <script src="https://cdn.jsdelivr.net/npm/jquery@3.7.1/dist/jquery.min.js"></script>
    <?php require __DIR__ . '/partials/app_locale_js.php'; ?>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
    <script src="assets/js/site-controls.js"></script>
<?php
// The scripts' own strings (partials/i18n_js.php, read by msT() in assets/js/app.js and below).
$msI18nJs = ['app.'];
require __DIR__ . '/partials/i18n_js.php';
?>
    <script src="assets/js/app.js?v=<?php echo file_exists(__DIR__ . '/assets/js/app.js') ? filemtime(__DIR__ . '/assets/js/app.js') : time(); ?>"></script>
    <script>
    (function(){
        function performSaveTtl(ttl) {
            var $msg = $('#ttlMsg');
            // Indicate saving (blue)
            $msg.css('color', '#9ecbff').text(msT('app.pro.ttl_saving', 'Saving...'));
            // Include currently shown address (if any) so backend can update its expires_at
            var currentAddress = $('#currentEmail').text().trim();
            $.post('pro_profile.php', {action: 'update_ttl', ttl: ttl, address: currentAddress}, function(res){
                if (res && res.success) {
                    // Show Saved in white for 2 seconds
                    $msg.css('color', '#fff').text(msT('app.pro.ttl_saved', 'Saved'));
                    if (res.expires_at) {
                        // Parse server timestamp (YYYY-MM-DD HH:MM:SS) into JS Date
                        try {
                            var parsed = new Date(res.expires_at.replace(' ', 'T'));
                            if (window.tempMailApp) {
                                window.tempMailApp.expiresAt = parsed;
                                if (typeof window.tempMailApp.startValidityCountdown === 'function') {
                                    window.tempMailApp.startValidityCountdown();
                                } else if (typeof window.tempMailApp.updateValidityText === 'function') {
                                    window.tempMailApp.updateValidityText();
                                } else {
                                    $('#validityText').text(msT('app.pro.valid_until', 'Valid until {time}', { time: res.expires_at }));
                                }
                            } else {
                                $('#validityText').text(msT('app.pro.valid_until', 'Valid until {time}', { time: res.expires_at }));
                            }
                        } catch (e) {
                            $('#validityText').text(msT('app.pro.valid_until', 'Valid until {time}', { time: res.expires_at }));
                        }
                    }
                    setTimeout(function(){ $msg.text('').css('color', '#9ecbff'); }, 2000);
                } else {
                    // Show error externally in red
                    $msg.css('color', '#ff6b6b').text(res.error || msT('app.pro.ttl_error', 'Error'));
                }
            }, 'json').fail(function(){
                $msg.css('color', '#ff6b6b').text(msT('app.pro.ttl_request_failed', 'Request failed'));
            });
        }

        // Auto-save when dropdown changes
        $('#ttlSelect').on('change', function(){
            var ttl = parseInt($(this).val(), 10) || 1;
            performSaveTtl(ttl);
        });

        // Personal address functionality moved to profile page; removed from dashboard to avoid duplication.
    })();

    // The rail's address list. Reads the existing index.php `list_personal`
    // action — it already returns the account's personal addresses, so no new
    // endpoint is needed. Each row filters the inbox on that address (handled
    // by the delegated .ms-rail__addr-link handler in assets/js/app.js); the
    // profile page stays the only place addresses are created or deleted.
    (function(){
        var list = document.getElementById('railAddressList');
        if (!list) return;

        function esc(value) {
            return String(value == null ? '' : value).replace(/[&<>"']/g, function (ch) {
                return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[ch];
            });
        }

        $.post('index.php', { action: 'list_personal' }, function(res){
            var rows = (res && res.success && res.personal) ? res.personal : [];
            if (!rows.length) {
                list.innerHTML = '<li class="ms-rail__empty">' + esc(msT('app.pro.rail_empty', 'No sticky addresses yet')) + '</li>';
                return;
            }
            var addresses = [];
            list.innerHTML = rows.map(function(a){
                var full = a.full_address || a.address || '';
                addresses.push(full);
                return '<li class="ms-rail__addr">' +
                       '<button type="button" class="ms-rail__addr-link" data-address="' + esc(full) + '"' +
                       ' title="' + esc(msT('app.pro.rail_filter_title', 'Show only mail sent to this address')) + '">' + esc(full) + '</button>' +
                       '</li>';
            }).join('');
            // The inbox script needs the list to tell an address that belongs
            // to this account from one that does not, before it applies a
            // ?filter_address= from the URL. Passing it also applies that
            // filter, now that the rows above exist to be marked active.
            if (window.tempMailApp && typeof window.tempMailApp.setKnownPersonalAddresses === 'function') {
                window.tempMailApp.setKnownPersonalAddresses(addresses);
            }
        }, 'json').fail(function(){
            list.innerHTML = '<li class="ms-rail__empty">' + esc(msT('app.pro.rail_failed', 'Could not load addresses')) + '</li>';
        });
    })();
    </script>
</body>
</html>
