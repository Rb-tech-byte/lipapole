<?php
/**
 * Application Entry Point
 * Redirects to login, maintenance, or role-based dashboard.
 */

require_once 'core/config.php';

use Core\Permissions;
use Core\Services\DashboardRouter;

// Check maintenance mode
if (isMaintenanceMode()) {
    // Allow logged-in admins through
    if (isset($_SESSION['user_id']) && isset($_SESSION['role']) && $_SESSION['role'] === Permissions::ROLE_ADMIN) {
        DashboardRouter::route();
        exit();
    }
    header("Location: " . BASE_URL . "modules/system/maintenance.php");
    exit();
}

if (isset($_SESSION['user_id'])) {
    DashboardRouter::route();
} else {
    header("Location: " . BASE_URL . "modules/auth/login.php");
}
exit();
