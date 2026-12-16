<?php
/**
 * Enterprise Permissions Registry
 * Central source of truth for all RBAC permission slugs.
 *
 * Roles:
 *   - customer : self-registered, owns only their data
 *   - staff    : created by admin, limited RBAC permissions
 *   - admin    : full system access
 */

namespace Core;

class Permissions {
    // ============================================================
    // ROLE SLUGS
    // ============================================================
    public const ROLE_CUSTOMER = 'customer';
    public const ROLE_USER     = 'user';
    public const ROLE_STAFF    = 'staff';
    public const ROLE_ADMIN    = 'admin';

    public static function getRoles(): array {
        return [
            self::ROLE_CUSTOMER => 'Customer',
            self::ROLE_STAFF    => 'Staff',
            self::ROLE_ADMIN    => 'Administrator',
        ];
    }

    // ============================================================
    // PERMISSION SLUGS
    // ============================================================

    // --- Dashboard ---
    public const VIEW_DASHBOARD_CUSTOMER = 'dashboard.customer';
    public const VIEW_DASHBOARD_STAFF    = 'dashboard.staff';
    public const VIEW_DASHBOARD_ADMIN    = 'dashboard.admin';

    // --- Products ---
    public const PRODUCTS_VIEW   = 'products.view';
    public const PRODUCTS_CREATE = 'products.create';
    public const PRODUCTS_EDIT   = 'products.edit';
    public const PRODUCTS_DELETE = 'products.delete';

    // --- Installments ---
    public const INSTALLMENTS_VIEW_OWN    = 'installments.view.own';     // customer
    public const INSTALLMENTS_VIEW_ALL    = 'installments.view.all';     // staff/admin
    public const INSTALLMENTS_CREATE        = 'installments.create';       // customer
    public const INSTALLMENTS_MANAGE        = 'installments.manage';       // staff/admin
    public const INSTALLMENTS_CANCEL_OWN    = 'installments.cancel.own';  // customer
    public const INSTALLMENTS_CANCEL_ANY    = 'installments.cancel.any';  // admin

    // --- Payments ---
    public const PAYMENTS_VIEW_OWN  = 'payments.view.own';
    public const PAYMENTS_VIEW_ALL  = 'payments.view.all';
    public const PAYMENTS_MAKE      = 'payments.make';          // customer pays
    public const PAYMENTS_VERIFY    = 'payments.verify';        // staff/admin
    public const PAYMENTS_REFUND    = 'payments.refund';        // admin

    // --- Users & RBAC ---
    public const USERS_VIEW       = 'users.view';
    public const USERS_CREATE     = 'users.create';
    public const USERS_EDIT       = 'users.edit';
    public const USERS_DELETE     = 'users.delete';
    public const USERS_MANAGE_STAFF = 'users.manage.staff';   // create/edit staff
    public const ROLES_MANAGE     = 'roles.manage';             // admin only
    public const PERMS_MANAGE     = 'permissions.manage';       // admin only

    // --- Reports & Analytics ---
    public const REPORTS_VIEW     = 'reports.view';
    public const REPORTS_EXPORT   = 'reports.export';
    public const ANALYTICS_VIEW   = 'analytics.view';

    // --- System & Settings ---
    public const SETTINGS_VIEW    = 'settings.view';
    public const SETTINGS_EDIT    = 'settings.edit';
    public const SYSTEM_BACKUP  = 'system.backup';
    public const SYSTEM_MAINTENANCE = 'system.maintenance';
    public const AUDIT_LOGS_VIEW  = 'audit.logs.view';

    // --- Notifications ---
    public const NOTIFICATIONS_SEND   = 'notifications.send';
    public const NOTIFICATIONS_MANAGE = 'notifications.manage';

    // --- AI / Support ---
    public const AI_CHAT_USE      = 'ai.chat.use';
    public const SUPPORT_MANAGE   = 'support.manage';

    // ============================================================
    // GROUPED PERMISSIONS (for UI / assignment)
    // ============================================================
    public static function getPermissionGroups(): array {
        return [
            'Dashboard' => [
                self::VIEW_DASHBOARD_CUSTOMER => 'Customer Dashboard',
                self::VIEW_DASHBOARD_STAFF    => 'Staff Dashboard',
                self::VIEW_DASHBOARD_ADMIN    => 'Admin Dashboard',
            ],
            'Products' => [
                self::PRODUCTS_VIEW   => 'View Products',
                self::PRODUCTS_CREATE => 'Create Products',
                self::PRODUCTS_EDIT   => 'Edit Products',
                self::PRODUCTS_DELETE => 'Delete Products',
            ],
            'Installments' => [
                self::INSTALLMENTS_VIEW_OWN => 'View Own Installments',
                self::INSTALLMENTS_VIEW_ALL => 'View All Installments',
                self::INSTALLMENTS_CREATE   => 'Create Installments',
                self::INSTALLMENTS_MANAGE   => 'Manage Installments',
                self::INSTALLMENTS_CANCEL_OWN => 'Cancel Own Installment',
                self::INSTALLMENTS_CANCEL_ANY => 'Cancel Any Installment',
            ],
            'Payments' => [
                self::PAYMENTS_VIEW_OWN => 'View Own Payments',
                self::PAYMENTS_VIEW_ALL => 'View All Payments',
                self::PAYMENTS_MAKE     => 'Make Payments',
                self::PAYMENTS_VERIFY   => 'Verify Payments',
                self::PAYMENTS_REFUND   => 'Process Refunds',
            ],
            'Users & RBAC' => [
                self::USERS_VIEW        => 'View Users',
                self::USERS_CREATE      => 'Create Users',
                self::USERS_EDIT        => 'Edit Users',
                self::USERS_DELETE      => 'Delete Users',
                self::USERS_MANAGE_STAFF => 'Manage Staff Accounts',
                self::ROLES_MANAGE      => 'Manage Roles',
                self::PERMS_MANAGE      => 'Manage Permissions',
            ],
            'Reports' => [
                self::REPORTS_VIEW   => 'View Reports',
                self::REPORTS_EXPORT => 'Export Reports',
                self::ANALYTICS_VIEW => 'View Analytics',
            ],
            'System' => [
                self::SETTINGS_VIEW       => 'View Settings',
                self::SETTINGS_EDIT       => 'Edit Settings',
                self::SYSTEM_BACKUP       => 'System Backup',
                self::SYSTEM_MAINTENANCE  => 'Maintenance Mode',
                self::AUDIT_LOGS_VIEW     => 'View Audit Logs',
            ],
            'Notifications' => [
                self::NOTIFICATIONS_SEND   => 'Send Notifications',
                self::NOTIFICATIONS_MANAGE => 'Manage Notifications',
            ],
            'Support' => [
                self::AI_CHAT_USE     => 'AI Chat Access',
                self::SUPPORT_MANAGE  => 'Manage Support Tickets',
            ],
        ];
    }

    /**
     * Default permissions granted automatically to each role on creation.
     */
    public static function getDefaultPermissionsForRole(string $role): array {
        switch ($role) {
            case self::ROLE_CUSTOMER:
                return [
                    self::PRODUCTS_VIEW,
                    self::INSTALLMENTS_VIEW_OWN,
                    self::INSTALLMENTS_CREATE,
                    self::INSTALLMENTS_CANCEL_OWN,
                    self::PAYMENTS_VIEW_OWN,
                    self::PAYMENTS_MAKE,
                    self::VIEW_DASHBOARD_CUSTOMER,
                    self::AI_CHAT_USE,
                ];
            case self::ROLE_STAFF:
                return [
                    self::PRODUCTS_VIEW,
                    self::INSTALLMENTS_VIEW_ALL,
                    self::INSTALLMENTS_MANAGE,
                    self::PAYMENTS_VIEW_ALL,
                    self::PAYMENTS_VERIFY,
                    self::USERS_VIEW,
                    self::VIEW_DASHBOARD_STAFF,
                    self::REPORTS_VIEW,
                    self::SETTINGS_VIEW,
                    self::AUDIT_LOGS_VIEW,
                    self::NOTIFICATIONS_SEND,
                    self::AI_CHAT_USE,
                    self::SUPPORT_MANAGE,
                ];
            case self::ROLE_ADMIN:
                // Admin implicitly has ALL permissions; this list is for DB seeding only.
                $all = [];
                foreach (self::getPermissionGroups() as $group) {
                    $all = array_merge($all, array_keys($group));
                }
                return array_unique($all);
            default:
                return [];
        }
    }
}
