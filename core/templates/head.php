<?php
/**
 * Common HTML Head Template - Optimized
 */
$branding = \Core\Services\SettingService::getSiteBranding();
$site_name = htmlspecialchars($branding['site_name'], ENT_QUOTES, 'UTF-8');
$rawLogo = (string)($branding['site_logo'] ?? 'assets/img/favicon.png');
$resolvedLogo = preg_match('#^https?://#i', $rawLogo) ? $rawLogo : BASE_URL . ltrim($rawLogo, '/');
$safeLogo = htmlspecialchars($resolvedLogo, ENT_QUOTES, 'UTF-8');
$csrf_meta_token = htmlspecialchars(generateCSRFToken(), ENT_QUOTES, 'UTF-8');
$user_id = $_SESSION['user_id'] ?? null;
?>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<meta name="csrf-token" content="<?php echo $csrf_meta_token; ?>">
<title><?php echo isset($page_title) ? htmlspecialchars((string)$page_title, ENT_QUOTES, 'UTF-8') . ' | ' . $site_name : $site_name; ?></title>

<!-- System Config for JS -->
<script>
    window.LipaConfig = {
        baseUrl: '<?php echo BASE_URL; ?>',
        assetUrl: '<?php echo ASSET_URL; ?>',
        csrfToken: '<?php echo $csrf_meta_token; ?>'
    };
</script>

<!-- jQuery (load first before other scripts) -->
<script src="https://code.jquery.com/jquery-3.7.1.min.js"></script>
<script>
    if (window.jQuery) {
        $.ajaxSetup({
            headers: { 'X-CSRF-Token': '<?php echo $csrf_meta_token; ?>' }
        });
    }
</script>

<!-- Favicon -->
<link rel="icon" type="image/png" href="<?php echo ASSET_URL; ?>img/favicon.png">

<!-- PWA Manifest -->
<link rel="manifest" href="<?php echo BASE_URL; ?>modules/system/manifest.php">

<!-- Mobile Settings -->
<meta name="apple-mobile-web-app-capable" content="yes">
<meta name="apple-mobile-web-app-status-bar-style" content="black-translucent">
<meta name="apple-mobile-web-app-title" content="<?php echo $site_name; ?>">
<link rel="apple-touch-icon" href="<?php echo $safeLogo; ?>">
<meta name="theme-color" content="#FC5B00">
<meta name="mobile-web-app-capable" content="yes">

<!-- Windows Tile -->
<meta name="msapplication-TileImage" content="<?php echo $safeLogo; ?>">
<meta name="msapplication-TileColor" content="#FC5B00">

<!-- Fonts - Optimized: Single font, fewer weights -->
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css">
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">

<!-- Core CSS -->
<link rel="stylesheet" href="<?php echo ASSET_URL; ?>css/global.css?v=<?php echo SYSTEM_VERSION; ?>">
<link rel="stylesheet" href="<?php echo ASSET_URL; ?>css/components.css?v=<?php echo SYSTEM_VERSION; ?>">
<link rel="stylesheet" href="<?php echo ASSET_URL; ?>css/main.css?v=<?php echo SYSTEM_VERSION; ?>">

<?php // Removed DataTables dependencies ?>

<?php if (isset($extra_css)): foreach ($extra_css as $css): ?>
<link rel="stylesheet" href="<?php echo htmlspecialchars((string)$css, ENT_QUOTES, 'UTF-8'); ?>">
<?php endforeach; endif; ?>

<!-- Dynamic User Theme -->
<?php if ($user_id): ?>
<?php echo \Core\Services\ThemeService::generateUserThemeCSS($user_id); ?>
<?php endif; ?>
