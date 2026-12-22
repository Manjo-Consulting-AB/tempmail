<?php
/**
 * The page a link from one of our mails opens: a sentence on what the button
 * does, the button, or the result. It posts the token in the body, works
 * without JavaScript and loads nothing from another site.
 */

require_once __DIR__ . '/brand.php';

if (!function_exists('ms_link_headers')) {
    /** For every answer to a URL that carries a token. */
    function ms_link_headers(): void
    {
        if (headers_sent()) {
            return;
        }
        header('Cache-Control: no-store');
        // Not no-referrer: some browsers then send "Origin: null" with the form
        // POST, which requireSameOriginRequest() refuses.
        header('Referrer-Policy: same-origin');
        header('X-Frame-Options: DENY');
        header("Content-Security-Policy: frame-ancestors 'none'");
        header('X-Robots-Tag: noindex, nofollow');
    }
}

if (!function_exists('ms_link_page')) {
    /**
     * @param array{title:string,lead?:string,error?:string,form?:array{action:string,fields:array<string,string|int>,submit:string}} $page
     *        All values are plain text and escaped here.
     */
    function ms_link_page(array $page): void
    {
        ms_link_headers();
        $esc = static fn($v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
        // Root-relative under /sv/ and the other prefixes, as on pro_login.php.
        $assets = i18nLocale() === i18nDefaultLocale() ? '' : '/';
        $css = static function (string $file) use ($assets): string {
            return $assets . 'assets/css/' . $file . '?v=' . (@filemtime(dirname(__DIR__) . '/assets/css/' . $file) ?: 1);
        };
        ?>
<!DOCTYPE html>
<html lang="<?php echo $esc(i18nLocale()); ?>">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="theme-color" content="#FAFAF9">
    <meta name="robots" content="noindex, nofollow">
    <title><?php echo $esc($page['title']); ?> · Mail Shield</title>
<?php require __DIR__ . '/favicons.php'; ?>
    <link href="<?php echo $esc($css('mailshield-fonts.css')); ?>" rel="stylesheet">
    <link href="<?php echo $esc($css('mailshield.css')); ?>" rel="stylesheet">
</head>
<body>
    <div class="ms-auth">
        <header class="ms-auth__bar">
            <div class="ms-auth__bar-inner"><?php echo ms_logo(['href' => i18nUrl('/')]); ?></div>
        </header>

        <main class="ms-auth__main">
            <div class="ms-card ms-auth__card ms-auth__card--link">
                <h1 class="ms-auth__title"><?php echo $esc($page['title']); ?></h1>
<?php if (($page['error'] ?? '') !== ''): ?>
                <p class="ms-auth__error" role="alert"><?php echo $esc($page['error']); ?></p>
<?php endif; ?>
<?php if (($page['lead'] ?? '') !== ''): ?>
                <p class="ms-auth__sub"><?php echo $esc($page['lead']); ?></p>
<?php endif; ?>
<?php if (isset($page['form'])): ?>
                <form method="post" action="<?php echo $esc($page['form']['action']); ?>">
<?php foreach ($page['form']['fields'] as $name => $value): ?>
                    <input type="hidden" name="<?php echo $esc($name); ?>" value="<?php echo $esc($value); ?>">
<?php endforeach; ?>
                    <button type="submit" class="ms-btn ms-btn--primary ms-auth__action"><?php echo $esc($page['form']['submit']); ?></button>
                </form>
<?php endif; ?>
            </div>
        </main>

        <footer class="ms-auth__foot">
            <p><a href="<?php echo $esc(i18nUrl('/')); ?>"><?php echo te('auth.login.back'); ?></a><span class="ms-auth__foot-sep" aria-hidden="true">&middot;</span><span>&copy; <?php echo date('Y'); ?> Manjo Consulting AB</span></p>
        </footer>
    </div>
</body>
</html>
<?php
    }
}
