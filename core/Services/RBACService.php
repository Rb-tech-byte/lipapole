<?php
namespace Core\Services;

/**
 * RBACService manages Roles and Permissions (RBAC).
 */
class RBACService {
    /**
     * Load user permissions into session.
     */
    public static function loadUserPermissions($user_id) {
        try {
            $conn = getDBConnection();
            $stmt = $conn->prepare("
                SELECT p.perm_slug 
                FROM permissions p
                JOIN role_permissions rp ON p.id = rp.perm_id
                JOIN users u ON rp.role_id = COALESCE(u.role_id, (SELECT id FROM roles WHERE role_slug = 'customer' LIMIT 1))
                WHERE u.user_id = ?
            ");
            if (!$stmt) {
                $_SESSION['permissions'] = [];
                self::$permCache = [];
                return false;
            }
            $stmt->bind_param("i", $user_id);
            $stmt->execute();
            $result = $stmt->get_result();
            
            $permissions = [];
            while ($row = $result->fetch_assoc()) {
                $permissions[] = $row['perm_slug'];
            }
            $stmt->close();
            
            $_SESSION['permissions'] = $permissions;
            self::$permCache = $permissions;
            return true;
        } catch (\Throwable $e) {
            error_log("Load permissions error: " . $e->getMessage());
            $_SESSION['permissions'] = [];
            self::$permCache = [];
            return false;
        }
    }

    /**
     * Legacy slug aliases for backward compatibility.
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
        'pay_installments'        => 'payments.make',
        'manage_users'            => 'users.edit',
        'manage_staff'            => 'users.manage.staff',
        'manage_settings'         => 'settings.edit',
        'manage_roles'            => 'roles.manage',
        'view_reports'            => 'reports.view',
        'manage_reports'          => 'reports.export',
        'system_backup'           => 'system.backup',
        'view_audit_logs'         => 'audit.logs.view',
    ];

    private static $permCache = null;

    /**
     * Check if current user has a specific permission with in-memory caching.
     */
    public static function hasPermission($perm_slug) {
        if (self::$permCache === null) {
            if (!isset($_SESSION['permissions'])) {
                if (isset($_SESSION['user_id'])) {
                    self::loadUserPermissions($_SESSION['user_id']);
                } else {
                    self::$permCache = [];
                    return false;
                }
            }
            self::$permCache = $_SESSION['permissions'] ?? [];
        }
        
        // Admin role always has all permissions (safety fallback)
        if (isset($_SESSION['role']) && $_SESSION['role'] === 'admin') {
            return true;
        }
        
        if (in_array($perm_slug, self::$permCache, true)) {
            return true;
        }
        
        if (isset(self::$slugAliases[$perm_slug])) {
            return in_array(self::$slugAliases[$perm_slug], self::$permCache, true);
        }
        
        return false;
    }

    /**
     * Get all available roles.
     */
    public static function getAllRoles() {
        try {
            $conn = getDBConnection();
            $result = $conn->query("SELECT * FROM roles ORDER BY role_name ASC");
            $roles = [];
            while ($row = $result->fetch_assoc()) {
                $roles[] = $row;
            }
            return $roles;
        } catch (\Exception $e) {
            return [];
        }
    }

    /**
     * Get all available permissions.
     */
    public static function getAllPermissions() {
        try {
            $conn = getDBConnection();
            $result = $conn->query("SELECT * FROM permissions ORDER BY perm_name ASC");
            $perms = [];
            while ($row = $result->fetch_assoc()) {
                $perms[] = $row;
            }
            return $perms;
        } catch (\Exception $e) {
            return [];
        }
    }
}
