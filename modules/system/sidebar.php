<?php
/**
 * Refactored Sidebar Component
 */
use Core\Services\RBACService;
use Core\Services\SettingService;
use Core\Services\ThemeService;
use Core\Services\UploadService;

$user_id = $_SESSION['user_id'] ?? 0;
$username = $_SESSION['username'] ?? 'Guest';
$current_page = $current_page ?? 'dashboard';
$role = $_SESSION['role'] ?? 'customer';
$isStaff = \Core\Middleware\AuthMiddleware::isElevated();

if (!$user_id) return;

$branding = SettingService::getSiteBranding();
$profile_image = UploadService::getProfileImage($user_id);
$resolveMediaUrl = static function ($path) {
    $path = trim((string)$path);
    if ($path === '') return '';
    if (preg_match('#^(https?:)?//#i', $path) || strpos($path, BASE_URL) === 0) {
        return $path;
    }
    return BASE_URL . ltrim($path, '/');
};
$image_src = $profile_image ? $resolveMediaUrl($profile_image) : $resolveMediaUrl($branding['site_logo'] ?? '');

$account_submenu_active = in_array($current_page, ['account', 'logs'], true);
$system_submenu_active = in_array($current_page, ['settings', 'oauth_setup', 'smtp_setup', 'sessions', 'backup', 'notification_logs', 'verify_payments', 'setup', 'currencies', 'tax', 'custom_fields', 'dropdown', 'sms'], true);

$dashboardService = new \Core\DashboardService();
$isAdmin = RBACService::hasPermission('view_dashboard_admin');
$alerts = $dashboardService->getAlertCounts($user_id, $isAdmin);
$total_alerts = $alerts['expired'] + $alerts['expiring'];
?>

<?php if (isset($_SESSION['admin_original'])): ?>
<div class="admin-view-banner">
    <i class="fas fa-user-secret"></i> Viewing as <strong><?php echo htmlspecialchars($_SESSION['full_name']); ?></strong>
    <button onclick="switchBackToAdmin()" class="btn-view-back">Switch Back</button>
</div>
<?php endif; ?>

<div class="sidebar" id="sidebar">
    <div class="sidebar-header">
        <div class="sidebar-title">
            <i class="fas fa-tachometer-alt"></i>
            <span class="sidebar-title-text">Dashboard</span>
        </div>
        <button class="sidebar-toggle-btn" onclick="toggleSidebar()">
            <i class="fas fa-chevron-left" id="sidebarToggleIcon"></i>
        </button>
    </div>
    
    <div class="sidebar-logo-section">
        <img src="<?php echo htmlspecialchars($image_src); ?>" alt="Profile" class="sidebar-logo">
    </div>

    <div class="sidebar-menu-section">
        <ul class="sidebar-menu">
            <li class="sidebar-menu-header"><span>Dashboard & Schedule</span></li>
            <?php if (RBACService::hasPermission('access_dashboard') || RBACService::hasPermission('dashboard.customer') || RBACService::hasPermission('dashboard.staff') || RBACService::hasPermission('dashboard.admin')): ?>
            <li data-tooltip="Dashboard">
                <a href="<?php echo BASE_URL; ?>modules/dashboard/" class="<?php echo $current_page === 'dashboard' ? 'active' : ''; ?>">
                    <i class="fas fa-chart-line"></i><span>Dashboard</span>
                </a>
            </li>
            <?php endif; ?>

            <?php if (RBACService::hasPermission('view_installments') || RBACService::hasPermission('installments.view.own') || RBACService::hasPermission('installments.view.all')): ?>
            <li data-tooltip="Installments">
                <a href="<?php echo BASE_URL; ?>modules/installments/" class="<?php echo $current_page === 'installments' ? 'active' : ''; ?>">
                    <i class="fas fa-file-contract"></i>
                    <span>Installments</span>
                    <?php if ($total_alerts > 0): ?>
                    <span class="sidebar-badge <?php echo $alerts['expired'] > 0 ? 'badge-danger' : 'badge-warning'; ?>"><?php echo $total_alerts; ?></span>
                    <?php endif; ?>
                </a>
            </li>
            <?php endif; ?>

            <?php if (RBACService::hasPermission('view_installments') || RBACService::hasPermission('installments.view.own') || RBACService::hasPermission('installments.view.all') || RBACService::hasPermission('dashboard.admin')): ?>
            <li data-tooltip="Products">
                <a href="<?php echo BASE_URL; ?>modules/products/catalog.php" class="<?php echo $current_page === 'products' ? 'active' : ''; ?>">
                    <i class="fas fa-box-open"></i><span>Products</span>
                </a>
            </li>
            <li data-tooltip="Payments">
                <a href="<?php echo BASE_URL; ?>modules/payments/" class="<?php echo $current_page === 'payments' ? 'active' : ''; ?>">
                    <i class="fas fa-money-bill-wave"></i><span>Payments</span>
                </a>
            </li>
            <?php endif; ?>

                        <?php if ($isStaff && RBACService::hasPermission('view_reports')): ?>
            <li class="sidebar-menu-header"><span>Analytics</span></li>
            <li data-tooltip="Reports">
                <a href="<?php echo BASE_URL; ?>modules/reports/" class="<?php echo $current_page === 'reports' ? 'active' : ''; ?>">
                    <i class="fas fa-chart-pie"></i><span>Reports</span>
                </a>
            </li>
            <?php endif; ?>
            


                        <?php if ($isStaff && RBACService::hasPermission('manage_users')): ?>
            <li class="sidebar-menu-header"><span>Staff & Users</span></li>
            <li data-tooltip="Users">
                <a href="<?php echo BASE_URL; ?>modules/users/" class="<?php echo $current_page === 'users' ? 'active' : ''; ?>">
                    <i class="fas fa-users"></i><span>Users Management</span>
                </a>
            </li>
            <?php if (RBACService::hasPermission('view_dashboard_admin')): ?>
            <li data-tooltip="Staff">
                <a href="<?php echo BASE_URL; ?>modules/staff/" class="<?php echo $current_page === 'staff' ? 'active' : ''; ?>">
                    <i class="fas fa-user-shield"></i><span>Staff Management</span>
                </a>
            </li>
            <?php endif; ?>
            <?php endif; ?>

            <li class="sidebar-menu-header"><span>Settings & Personal</span></li>
            <li class="has-submenu <?php echo $account_submenu_active ? 'open' : ''; ?>">
                <a href="#" class="submenu-toggle <?php echo $account_submenu_active ? 'active' : ''; ?>" data-submenu="account-submenu">
                    <i class="fas fa-user-circle"></i>
                    <span>My Account</span>
                    <i class="fas fa-chevron-down submenu-arrow"></i>
                </a>
                <ul class="sidebar-submenu <?php echo $account_submenu_active ? 'open' : ''; ?>" id="account-submenu">
                    <li><a href="<?php echo BASE_URL; ?>modules/operations/account.php" class="<?php echo $current_page === 'account' ? 'active' : ''; ?>"><i class="fas fa-user"></i><span>Profile</span></a></li>
                    <li><a href="<?php echo BASE_URL; ?>modules/operations/logs.php" class="<?php echo $current_page === 'logs' ? 'active' : ''; ?>"><i class="fas fa-history"></i><span>Logs</span></a></li>
                </ul>
            </li>

            <?php if ($isStaff && RBACService::hasPermission('manage_settings')): ?>
            <li class="has-submenu <?php echo $system_submenu_active ? 'open' : ''; ?>">
                <a href="#" class="submenu-toggle <?php echo $system_submenu_active ? 'active' : ''; ?>" data-submenu="system-submenu">
                    <i class="fas fa-server"></i>
                    <span>System</span>
                    <i class="fas fa-chevron-down submenu-arrow"></i>
                </a>
                <ul class="sidebar-submenu <?php echo $system_submenu_active ? 'open' : ''; ?>" id="system-submenu">
                    <li><a href="<?php echo BASE_URL; ?>modules/settings/" class="<?php echo $current_page === 'settings' ? 'active' : ''; ?>"><i class="fas fa-cog"></i><span>Settings</span></a></li>
                    <li><a href="<?php echo BASE_URL; ?>admin/verify_payments.php" class="<?php echo $current_page === 'verify_payments' ? 'active' : ''; ?>"><i class="fas fa-check-circle"></i><span>Verify Payments</span></a></li>
                    <?php if (RBACService::hasPermission('manage_roles')): ?>
                    <li><a href="<?php echo BASE_URL; ?>modules/system/setup.php" class="<?php echo $current_page === 'setup' ? 'active' : ''; ?>"><i class="fas fa-puzzle-piece"></i><span>Roles &amp; Setup</span></a></li>
                    <?php endif; ?>
                    <li><a href="<?php echo BASE_URL; ?>modules/system/notification_logs.php" class="<?php echo $current_page === 'notification_logs' ? 'active' : ''; ?>"><i class="fas fa-envelope-open-text"></i><span>Notification Logs</span></a></li>
                    <li><a href="<?php echo BASE_URL; ?>modules/system/backup.php" class="<?php echo $current_page === 'backup' ? 'active' : ''; ?>"><i class="fas fa-database"></i><span>Backup &amp; Restore</span></a></li>
                    <li><a href="<?php echo BASE_URL; ?>modules/operations/logs.php" class="<?php echo $current_page === 'logs' ? 'active' : ''; ?>"><i class="fas fa-history"></i><span>Audit Logs</span></a></li>
                    <li><a href="<?php echo BASE_URL; ?>modules/system/sessions.php" class="<?php echo $current_page === 'sessions' ? 'active' : ''; ?>"><i class="fas fa-desktop"></i><span>Sessions</span></a></li>
                </ul>
            </li>
            <?php endif; ?>
        </ul>
    </div>

    <div class="sidebar-footer">
        <div class="sidebar-pwa" id="pwaContainer" style="display:none; padding: 0 20px 10px 20px;">
            <button id="pwaBtn" style="width:100%; padding: 12px; background: linear-gradient(135deg, rgba(252,91,0,0.2) 0%, rgba(252,91,0,0.3) 100%); border: 1px solid rgba(252,91,0,0.4); color: white; cursor: pointer; border-radius: 3px; font-size: 14px; font-weight:600; display:flex; align-items:center; justify-content:center; gap:8px; transition: all 0.3s; font-family: inherit;">
                <i class="fas fa-download" style="color: #FC5B00;"></i>
                <span id="pwaText">Install App</span>
            </button>
        </div>
        
        <div class="sidebar-theme">
            <button onclick="toggleTheme()">
                <i class="fas fa-moon" id="themeIcon"></i>
                <span id="themeText">Dark Mode</span>
            </button>
        </div>
        <div class="sidebar-logout">
            <button onclick="window.location.href='<?php echo BASE_URL; ?>modules/auth/logout.php'">
                <i class="fas fa-sign-out-alt"></i>
                <span>Logout</span>
            </button>
        </div>
    </div>
</div>

<script src="<?php echo ASSET_URL; ?>js/sidebar.js"></script>
<script>
    // Local override for theme init if needed
    updateThemeButton(document.body.classList.contains('dark-mode'));

    // PWA Integration Script
    (function() {
        var pwaBtn = document.getElementById('pwaBtn');
        var pwaContainer = document.getElementById('pwaContainer');
        if (!pwaBtn || !pwaContainer) return;

        // Custom style hover override dynamically
        pwaBtn.addEventListener('mouseenter', function() {
            pwaBtn.style.background = 'linear-gradient(135deg, rgba(252,91,0,0.4) 0%, rgba(252,91,0,0.5) 100%)';
            pwaBtn.style.transform = 'translateY(-2px)';
        });
        pwaBtn.addEventListener('mouseleave', function() {
            pwaBtn.style.background = 'linear-gradient(135deg, rgba(252,91,0,0.2) 0%, rgba(252,91,0,0.3) 100%)';
            pwaBtn.style.transform = 'translateY(0)';
        });

        var deferredPrompt = null;
        var isStandalone = window.matchMedia('(display-mode: standalone)').matches || window.navigator.standalone === true;

        if (isStandalone) {
            // Already installed - show App Settings / Uninstall Option
            pwaContainer.style.display = 'block';
            var pwaText = document.getElementById('pwaText');
            var pwaIcon = pwaBtn.querySelector('i');
            if (pwaText) pwaText.textContent = 'App Settings';
            if (pwaIcon) {
                pwaIcon.className = 'fas fa-cog';
                pwaIcon.style.color = '#34c759';
            }
            
            pwaBtn.addEventListener('click', function() {
                Swal.fire({
                    title: '<span style="color:#FC5B00; font-family:\'Outfit\'">Lipa Pole App Settings</span>',
                    html: `
                        <div style="text-align: left; font-family: 'Inter', sans-serif; font-size: 14px; line-height: 1.6; color: #dddddd; padding: 10px;">
                            <p style="text-align: center; margin-bottom: 20px; font-weight: 600; color: #34c759;">
                                <i class="fas fa-check-circle"></i> Running natively as an installed application.
                            </p>
                            <strong style="color: #ffffff; display: block; margin-top: 15px; border-bottom: 1px solid rgba(255,255,255,0.1); padding-bottom: 5px;">How to Uninstall:</strong>
                            <ul style="padding-left: 20px; margin-top: 10px; list-style-type: square;">
                                <li style="margin-bottom: 8px;"><strong>Android / Chrome</strong>: Click the three dots (<i class="fas fa-ellipsis-v"></i>) in the top-right header corner of this window, then select <strong>"Uninstall Lipa Pole"</strong>.</li>
                                <li style="margin-bottom: 8px;"><strong>iOS / Safari</strong>: Go to your Home Screen, long-press the <strong>Lipa Pole</strong> icon, and tap <strong>"Delete Bookmark"</strong>.</li>
                                <li style="margin-bottom: 8px;"><strong>Windows / macOS Desktop App</strong>: Click the three dots (<i class="fas fa-ellipsis-v"></i>) at the top of the app frame, then select <strong>"Uninstall Lipa Pole..."</strong>.</li>
                            </ul>
                        </div>
                    `,
                    background: '#111215',
                    color: '#ffffff',
                    confirmButtonColor: '#FC5B00',
                    confirmButtonText: 'Got it'
                });
            });
        } else {
            // Show the button by default for discoverability
            pwaContainer.style.display = 'block';

            // Capture native beforeinstallprompt
            window.addEventListener('beforeinstallprompt', function(e) {
                e.preventDefault();
                deferredPrompt = e;
            });

            // Dynamic Device and Browser Detector
            function getDeviceDetails() {
                var ua = navigator.userAgent;
                var platform = navigator.platform || '';
                
                var os = 'Device';
                if (/iPad|iPhone|iPod/.test(ua) && !window.MSStream) {
                    os = 'iOS';
                } else if (/Android/i.test(ua)) {
                    os = 'Android';
                } else if (/CrOS/i.test(ua)) {
                    os = 'ChromeOS';
                } else if (/Macintosh|MacIntel|MacPPC/i.test(ua)) {
                    os = 'macOS';
                } else if (/Windows|Win32|Win64|WinCE/i.test(ua)) {
                    os = 'Windows';
                } else if (/Linux/i.test(platform) || /Linux/i.test(ua)) {
                    os = 'Linux';
                }

                var browser = 'Browser';
                if (/SamsungBrowser/i.test(ua)) {
                    browser = 'Samsung Internet';
                } else if (/CriOS/i.test(ua) || /Chrome/i.test(ua)) {
                    browser = 'Google Chrome';
                    if (/Edg/i.test(ua)) browser = 'Microsoft Edge';
                    else if (/OPR/i.test(ua) || /Opera/i.test(ua)) browser = 'Opera';
                    else if (/Brave/i.test(ua) || (navigator.brave && navigator.brave.isBrave)) browser = 'Brave';
                } else if (/FxiOS/i.test(ua) || /Firefox/i.test(ua)) {
                    browser = 'Mozilla Firefox';
                } else if (/Safari/i.test(ua) && !/Chrome/i.test(ua) && !/Android/i.test(ua)) {
                    browser = 'Safari';
                }

                return { os: os, browser: browser };
            }

            pwaBtn.addEventListener('click', function() {
                if (deferredPrompt) {
                    deferredPrompt.prompt();
                    deferredPrompt.userChoice.then(function(choiceResult) {
                        if (choiceResult.outcome === 'accepted') {
                            console.log('User accepted PWA installation');
                            pwaContainer.style.display = 'none';
                        }
                        deferredPrompt = null;
                    });
                    return;
                }

                var dev = getDeviceDetails();
                var titleText = 'Install Lipa Pole App';
                var htmlContent = '';

                if (dev.os === 'iOS') {
                    titleText = 'Install on iOS (iPhone/iPad)';
                    htmlContent = `
                        <div style="text-align: left; font-family: 'Inter', sans-serif; font-size: 14px; line-height: 1.6; color: #dddddd; padding: 10px;">
                            <p style="text-align: center; margin-bottom: 20px; font-weight: 500;">
                                Install Lipa Pole onto your <strong>iPhone/iPad</strong> for an immersive full-screen experience:
                            </p>
                            <ol style="padding-left: 20px;">
                                <li style="margin-bottom: 12px;">Open this site inside the <strong>Safari</strong> browser.</li>
                                <li style="margin-bottom: 12px;">Tap Safari's <strong>Share</strong> button <i class="fas fa-share-square" style="color: #007aff; font-size: 16px;"></i> in the bottom toolbar.</li>
                                <li style="margin-bottom: 12px;">Scroll down and select <strong>"Add to Home Screen"</strong> <i class="far fa-plus-square" style="font-size: 16px;"></i>.</li>
                                <li style="margin-bottom: 12px;">Tap <strong>"Add"</strong> in the top-right corner to finish.</li>
                            </ol>
                        </div>
                    `;
                } else if (dev.os === 'macOS' && dev.browser === 'Safari') {
                    titleText = 'Install on Mac Safari';
                    htmlContent = `
                        <div style="text-align: left; font-family: 'Inter', sans-serif; font-size: 14px; line-height: 1.6; color: #dddddd; padding: 10px;">
                            <p style="text-align: center; margin-bottom: 20px; font-weight: 500;">
                                Run Lipa Pole directly from your macOS Dock as a native Mac app:
                            </p>
                            <ol style="padding-left: 20px;">
                                <li style="margin-bottom: 12px;">Click the <strong>File</strong> menu in your Safari menu bar (at the top of your Mac screen).</li>
                                <li style="margin-bottom: 12px;">Select <strong>"Add to Dock..."</strong> from the dropdown list.</li>
                                <li style="margin-bottom: 12px;">Customize the name if you wish, then click the orange <strong>Add</strong> button.</li>
                            </ol>
                        </div>
                    `;
                } else if (dev.os === 'Android') {
                    titleText = 'Install on Android';
                    htmlContent = `
                        <div style="text-align: left; font-family: 'Inter', sans-serif; font-size: 14px; line-height: 1.6; color: #dddddd; padding: 10px;">
                            <p style="text-align: center; margin-bottom: 20px; font-weight: 500;">
                                Install Lipa Pole onto your <strong>Android Device</strong> using <strong>${dev.browser}</strong>:
                            </p>
                            <ol style="padding-left: 20px;">
                                <li style="margin-bottom: 12px;">Tap the browser's menu button (<i class="fas fa-ellipsis-v"></i>) in the top or bottom corner.</li>
                                <li style="margin-bottom: 12px;">Select <strong>"Install App"</strong> or <strong>"Add to Home screen"</strong>.</li>
                                <li style="margin-bottom: 12px;">Confirm the installation. Lipa Pole will now appear in your app drawer!</li>
                            </ol>
                        </div>
                    `;
                } else if (['Windows', 'macOS', 'Linux', 'ChromeOS'].includes(dev.os)) {
                    titleText = `Install on ${dev.os}`;
                    if (['Google Chrome', 'Microsoft Edge', 'Opera', 'Brave'].includes(dev.browser)) {
                        htmlContent = `
                            <div style="text-align: left; font-family: 'Inter', sans-serif; font-size: 14px; line-height: 1.6; color: #dddddd; padding: 10px;">
                                <p style="text-align: center; margin-bottom: 20px; font-weight: 500;">
                                    Install Lipa Pole onto your <strong>${dev.os}</strong> computer using <strong>${dev.browser}</strong>:
                                </p>
                                <ol style="padding-left: 20px;">
                                    <li style="margin-bottom: 12px;">Look at your browser's address bar (top right, next to the bookmark star).</li>
                                    <li style="margin-bottom: 12px;">Click the <strong>App Install icon</strong> (<i class="fas fa-download" style="color:#FC5B00;"></i> or <i class="fas fa-plus"></i>).</li>
                                    <li style="margin-bottom: 12px;">Confirm by clicking <strong>"Install"</strong> when prompted.</li>
                                </ol>
                            </div>
                        `;
                    } else {
                        htmlContent = `
                            <div style="text-align: left; font-family: 'Inter', sans-serif; font-size: 14px; line-height: 1.6; color: #dddddd; padding: 10px;">
                                <p style="text-align: center; margin-bottom: 20px; font-weight: 500;">
                                    Install Lipa Pole on your <strong>${dev.os}</strong> computer:
                                </p>
                                <p style="margin-bottom: 15px;">
                                    PWAs are best supported on Chromium-based browsers on desktops. We highly recommend opening Lipa Pole in:
                                </p>
                                <ul style="padding-left: 20px; margin-bottom: 15px;">
                                    <li style="margin-bottom: 8px;"><strong>Google Chrome</strong></li>
                                    <li style="margin-bottom: 8px;"><strong>Microsoft Edge</strong></li>
                                </ul>
                                <p>Once opened, click the <strong>Install App</strong> button in the sidebar or inside the browser address bar!</p>
                            </div>
                        `;
                    }
                } else {
                    htmlContent = `
                        <div style="text-align: left; font-family: 'Inter', sans-serif; font-size: 14px; line-height: 1.6; color: #dddddd; padding: 10px;">
                            <p>To install Lipa Pole on your current device:</p>
                            <ul style="padding-left: 20px; margin-top: 10px;">
                                <li style="margin-bottom: 12px;">Click the <strong>App Install icon</strong> (<i class="fas fa-download" style="color:#FC5B00;"></i>) directly inside your web browser's address bar (top right).</li>
                                <li style="margin-bottom: 12px;">Or open your browser menu (<i class="fas fa-ellipsis-v"></i>) and choose <strong>"Install App"</strong> or <strong>"Add to Home screen"</strong>.</li>
                            </ul>
                        </div>
                    `;
                }

                Swal.fire({
                    title: `<span style="color:#FC5B00; font-family:\'Outfit\'">${titleText}</span>`,
                    html: htmlContent,
                    background: '#111215',
                    color: '#ffffff',
                    confirmButtonColor: '#FC5B00',
                    confirmButtonText: 'Got it'
                });
            });
        }
    })();
</script>
