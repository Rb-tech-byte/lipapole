<?php
/**
 * Refactored Mobile Bottom Navigation
 */
use Core\Services\RBACService;

$mobile_current = $current_page ?? '';
$role = $_SESSION['role'] ?? 'customer';
$isStaff = \Core\Middleware\AuthMiddleware::isElevated();
?>
<nav class="mobile-bottom-nav" id="mobileBottomNav">
    <a href="<?php echo BASE_URL; ?>modules/dashboard/" class="mobile-nav-item <?php echo $mobile_current === 'dashboard' ? 'active' : ''; ?>">
        <i class="fas fa-chart-line"></i><span>Home</span>
    </a>

    <?php if (RBACService::hasPermission('installments.view.own') || RBACService::hasPermission('installments.view')): ?>
    <a href="<?php echo BASE_URL; ?>modules/installments/" class="mobile-nav-item <?php echo $mobile_current === 'installments' ? 'active' : ''; ?>">
        <i class="fas fa-file-contract"></i><span>Plans</span>
    </a>
    <?php endif; ?>

    <?php if ($isStaff && RBACService::hasPermission('manage_users')): ?>
    <a href="<?php echo BASE_URL; ?>modules/users/" class="mobile-nav-item <?php echo $mobile_current === 'users' ? 'active' : ''; ?>">
        <i class="fas fa-users"></i><span>Users</span>
    </a>
    <?php endif; ?>

    <a href="<?php echo BASE_URL; ?>modules/operations/account.php" class="mobile-nav-item <?php echo $mobile_current === 'account' ? 'active' : ''; ?>">
        <i class="fas fa-user-circle"></i><span>Profile</span>
    </a>

    <button class="mobile-nav-item mobile-nav-more" onclick="MobileMenu.toggle()">
        <i class="fas fa-bars"></i><span>More</span>
    </button>
</nav>

<div class="sidebar-overlay" id="sidebarOverlay" onclick="MobileMenu.close()"></div>

<script src="<?php echo ASSET_URL; ?>js/mobile.js"></script>
