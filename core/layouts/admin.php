<?php
/**
 * Admin Dashboard Layout
 */
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <?php include CORE_PATH . 'templates/head.php'; ?>
</head>
<body class="dashboard-body <?php echo ($_SESSION['theme_mode'] ?? 'light') === 'dark' ? 'dark-mode' : ''; ?>">
    
    <?php include MODULES_PATH . 'system/mobile-menu.php'; ?>

    <div class="app-container">
        <?php include MODULES_PATH . 'system/sidebar.php'; ?>

        <div class="main-content">
            <!-- Breadcrumbs -->
            <?php if (isset($breadcrumbs)): ?>
            <div class="breadcrumb">
                <a href="<?php echo BASE_URL; ?>modules/dashboard/"><i class="fas fa-home"></i> Dashboard</a>
                <?php foreach ($breadcrumbs as $label => $link): ?>
                    <span class="breadcrumb-sep">/</span>
                    <?php if ($link): ?>
                        <a href="<?php echo htmlspecialchars((string)$link, ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars((string)$label, ENT_QUOTES, 'UTF-8'); ?></a>
                    <?php else: ?>
                        <span><?php echo htmlspecialchars((string)$label, ENT_QUOTES, 'UTF-8'); ?></span>
                    <?php endif; ?>
                <?php endforeach; ?>
            </div>
            <?php endif; ?>

            <!-- Page Header -->
            <div class="header">
                <div>
                    <h1><?php echo htmlspecialchars((string)($page_title ?? 'Dashboard'), ENT_QUOTES, 'UTF-8'); ?></h1>
                </div>
                <div style="display:flex; gap:12px; align-items:center;">
                    <?php if (isset($header_actions)) echo $header_actions; ?>
                    <?php include MODULES_PATH . 'system/notifications_bell.php'; ?>
                </div>
            </div>

            <!-- Main Content Area -->
            <div class="content-body">
                <?php echo $content; ?>
            </div>
        </div>
    </div>

    <?php include CORE_PATH . 'templates/footer_scripts.php'; ?>
</body>
</html>
