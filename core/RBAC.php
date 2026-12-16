<?php
/**
 * Role-Based Access Control Service
 */

namespace Core;

class RBAC {
    /**
     * Legacy slug aliases for backward compatibility.
     * Old hardcoded slugs map to new canonical slugs from Permissions.
     */
    private static array $slugAliases = [
        'access_dashboard'        => 'dashboard.customer',
        'view_dashboard_admin'    => 'dashboard.admin',
        'view_dashboard_user'     => 'dashboard.customer',
        'view_dashboard_staff'    => 'dashboard.staff',
        'apply_installments'      => 'installments.create',
        'view_installments'       => 'installments.view.all',
        'view_installment'        => 'installments.view.own',
        'manage_installments'     => 'installments.manage',
        'view_payments'           => 'payments.view.all',
        'view_payment'            => 'payments.view.own',
        'manage_payments'         => 'payments.verify',
        'manage_users'            => 'users.view',
        'manage_staff'            => 'users.manage.staff',
        'manage_settings'         => 'settings.edit',
        'manage_roles'            => 'roles.manage',
        'view_reports'            => 'reports.view',
        'manage_reports'          => 'reports.export',
        'system_backup'           => 'system.backup',
        'view_audit_logs'         => 'audit.logs.view',
    ];

    /**
     * Check if the current session user has a specific permission
     */
    public static function hasPermission($perm_slug) {
        return \Core\Services\RBACService::hasPermission($perm_slug);
    }

    /**
     * Load permissions for a user into the session
     */
    public static function loadUserPermissions($user_id) {
        return \Core\Services\RBACService::loadUserPermissions($user_id);
    }

    /**
     * Enforcement helper: Require a permission or exit with error
     */
    public static function requirePermission($perm_slug) {
        if (!self::hasPermission($perm_slug)) {
            $isAjax = !empty($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest';
            $hasJsonAccept = !empty($_SERVER['HTTP_ACCEPT']) && strpos($_SERVER['HTTP_ACCEPT'], 'application/json') !== false;
            if ($isAjax || $hasJsonAccept || isset($_GET['action']) || isset($_POST['action'])) {
                if (!headers_sent()) {
                    http_response_code(403);
                    header('Content-Type: application/json; charset=utf-8');
                }
                echo json_encode(['success' => false, 'message' => 'Permission denied: ' . $perm_slug]);
                exit;
            } else {
                header("Location: " . BASE_URL . "modules/dashboard/?error=unauthorized");
                exit;
            }
        }
    }
}
