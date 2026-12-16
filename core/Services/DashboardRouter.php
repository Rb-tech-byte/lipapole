<?php
/**
 * DashboardRouter
 * Routes authenticated users to the correct dashboard based on role.
 */

namespace Core\Services;

use Core\Permissions;
use Core\Http\Response;

class DashboardRouter {

    /**
     * Route the current user to their role-appropriate dashboard.
     */
    public static function route(): void {
        if (empty($_SESSION['user_id']) || empty($_SESSION['role'])) {
            Response::redirect(BASE_URL . 'modules/auth/login.php');
        }

        $role = $_SESSION['role'];

        switch ($role) {
            case Permissions::ROLE_ADMIN:
            case Permissions::ROLE_STAFF:
                Response::redirect(BASE_URL . 'modules/dashboard/admin-dashboard.php');
                break;
            case Permissions::ROLE_CUSTOMER:
            case Permissions::ROLE_USER:
                Response::redirect(BASE_URL . 'modules/dashboard/user-dashboard.php');
                break;
            default:
                // Custom DB role slug: route via RBAC dashboard permissions instead of locking out valid users
                if (RBACService::hasPermission(Permissions::VIEW_DASHBOARD_ADMIN) || RBACService::hasPermission(Permissions::VIEW_DASHBOARD_STAFF)) {
                    Response::redirect(BASE_URL . 'modules/dashboard/admin-dashboard.php');
                } elseif (RBACService::hasPermission(Permissions::VIEW_DASHBOARD_CUSTOMER) || !empty($_SESSION['role_id'])) {
                    Response::redirect(BASE_URL . 'modules/dashboard/user-dashboard.php');
                } else {
                    session_unset();
                    session_destroy();
                    Response::redirect(BASE_URL . 'modules/auth/login.php?error=invalid_role');
                }
        }
    }

    /**
     * Get the dashboard URL for a given role (without redirecting).
     */
    public static function getDashboardUrl(string $role): string {
        switch ($role) {
            case Permissions::ROLE_ADMIN:
            case Permissions::ROLE_STAFF:
                return BASE_URL . 'modules/dashboard/admin-dashboard.php';
            case Permissions::ROLE_CUSTOMER:
            case Permissions::ROLE_USER:
                return BASE_URL . 'modules/dashboard/user-dashboard.php';
            default:
                if (RBACService::hasPermission(Permissions::VIEW_DASHBOARD_ADMIN) || RBACService::hasPermission(Permissions::VIEW_DASHBOARD_STAFF)) {
                    return BASE_URL . 'modules/dashboard/admin-dashboard.php';
                }
                return BASE_URL . 'modules/dashboard/user-dashboard.php';
        }
    }

    /**
     * Get the dashboard URL for the current user.
     */
    public static function getCurrentUserDashboardUrl(): string {
        if (empty($_SESSION['role'])) {
            return BASE_URL . 'modules/auth/login.php';
        }
        return self::getDashboardUrl($_SESSION['role']);
    }
}
