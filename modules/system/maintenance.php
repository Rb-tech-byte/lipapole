<?php
/**
 * Developed by Renatus Bernard
 * Website: https://wolinet.com
 *
 * Maintenance Mode Page
 */

require_once '../../core/config.php';

// If maintenance mode is OFF, redirect to index
if (!isMaintenanceMode()) {
    header("Location: " . BASE_URL);
    exit();
}

// If user is logged in as Admin, redirect to dashboard
if (isset($_SESSION['user_id']) && isset($_SESSION['role']) && $_SESSION['role'] === 'admin') {
    header("Location: " . BASE_URL . "modules/dashboard/");
    exit();
}

http_response_code(503);
header('Retry-After: 3600');

// Get site branding
$branding = getSiteBranding();
$logoUrl = $branding['site_logo'] ?? '';
if ($logoUrl !== '' && !preg_match('#^(https?:)?//#i', $logoUrl) && strpos($logoUrl, BASE_URL) !== 0) {
    $logoUrl = BASE_URL . ltrim($logoUrl, '/');
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0, user-scalable=no">
    <meta name="apple-mobile-web-app-capable" content="yes">
    <meta name="mobile-web-app-capable" content="yes">
    <title>Under Maintenance - <?php echo htmlspecialchars($branding['site_name']); ?></title>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css">
    <link rel="stylesheet" href="<?php echo BASE_URL; ?>assets/css/main.css?v=7.0">
</head>
<body>
    <div class="maintenance-container">
        <!-- Admin Login Icon (Top Right) -->
        <a href="../auth/login.php?maintenance=1" class="maintenance-admin-link" title="Admin Login">
            <i class="fas fa-user-shield"></i>
        </a>

        <div class="maintenance-content">
            <div class="maintenance-icon">
                <i class="fas fa-tools"></i>
            </div>
            <h1 class="maintenance-title">Under Maintenance</h1>
            <p class="maintenance-desc">
                We are currently performing scheduled maintenance. We'll be back shortly.
            </p>
            <div class="maintenance-info">
                <i class="fas fa-info-circle"></i>
                <span>Thank you for your patience. Please check back soon.</span>
            </div>
            <div class="maintenance-brand">
                <img src="<?php echo htmlspecialchars($logoUrl, ENT_QUOTES, 'UTF-8'); ?>" alt="Logo" class="maintenance-logo" onerror="this.style.display='none'">
                <p><?php echo htmlspecialchars($branding['copyright_text'], ENT_QUOTES, 'UTF-8'); ?></p>
            </div>
        </div>
    </div>

    <!-- Theme Toggle Button -->
    <button class="login-theme-toggle" onclick="toggleTheme()" title="Toggle Theme">
        <i class="fas fa-moon" id="themeIcon"></i>
    </button>

    <script>
    function initTheme() {
        const savedTheme = localStorage.getItem('theme');
        const prefersDark = window.matchMedia('(prefers-color-scheme: dark)').matches;
        if (savedTheme === 'dark' || (!savedTheme && prefersDark)) {
            document.body.classList.add('dark-mode');
            updateThemeIcon(true);
        }
    }

    function toggleTheme() {
        const isDark = document.body.classList.toggle('dark-mode');
        localStorage.setItem('theme', isDark ? 'dark' : 'light');
        updateThemeIcon(isDark);
    }

    function updateThemeIcon(isDark) {
        const icon = document.getElementById('themeIcon');
        if (icon) icon.className = isDark ? 'fas fa-sun' : 'fas fa-moon';
    }

    initTheme();
    </script>
</body>
</html>
