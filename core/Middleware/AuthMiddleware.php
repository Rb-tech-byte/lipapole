<?php
/**
 * AuthMiddleware
 * Unified authentication, authorization, and ownership validation
 * for both web (HTML) and API (JSON) contexts.
 */

namespace Core\Middleware;

use Core\Permissions;
use Core\Services\RBACService;
use Core\Http\Response;

class AuthMiddleware {

    /**
     * Require authenticated user. Redirects web, aborts JSON.
     */
    public static function requireAuth(): void {
        if (!isset($_SESSION['user_id'])) {
            if (self::isApi()) {
                Response::unauthorized('Authentication required.');
            }
            Response::redirect(BASE_URL . 'modules/auth/login.php');
        }

        // Session timeout check
        if (isset($_SESSION['LAST_ACTIVITY']) && (time() - $_SESSION['LAST_ACTIVITY'] > SESSION_TIMEOUT)) {
            \Core\Services\AuthService::removeUserSession();
            session_unset();
            session_destroy();
            if (self::isApi()) {
                Response::unauthorized('Session expired.');
            }
            Response::redirect(BASE_URL . 'modules/auth/login.php?timeout=1');
        }
        $_SESSION['LAST_ACTIVITY'] = time();

        // Force-logout check
        if (\Core\Services\AuthService::checkForceLogout()) {
            \Core\Services\AuthService::removeUserSession();
            session_unset();
            session_destroy();
            if (self::isApi()) {
                Response::unauthorized('Session terminated by administrator.');
            }
            Response::redirect(BASE_URL . 'modules/auth/login.php?forced=1');
        }

        // Check active user status in DB
        $uid = (int)$_SESSION['user_id'];
        $conn = getDBConnection();
        $actStmt = $conn->prepare("SELECT is_active FROM users WHERE user_id = ? LIMIT 1");
        if ($actStmt) {
            $actStmt->bind_param("i", $uid);
            $actStmt->execute();
            $actRow = $actStmt->get_result()->fetch_assoc();
            $actStmt->close();
            if (!$actRow || (int)$actRow['is_active'] !== 1) {
                \Core\Services\AuthService::removeUserSession();
                session_unset();
                session_destroy();
                if (self::isApi()) {
                    Response::unauthorized('Account is inactive.');
                }
                Response::redirect(BASE_URL . 'modules/auth/login.php?error=inactive');
            }
        }

        // Track activity
        \Core\Services\AuthService::trackUserSession($_SESSION['user_id']);
    }

    /**
     * Require a specific role. Admin always passes.
     */
    public static function requireRole(string $role): void {
        self::requireAuth();
        if (self::isAdmin()) {
            return;
        }
        if (empty($_SESSION['role']) || $_SESSION['role'] !== $role) {
            self::deny('Role "' . $role . '" required.');
        }
    }

    /**
     * Require one of the allowed roles.
     */
    public static function requireRoles(array $roles): void {
        self::requireAuth();
        if (self::isAdmin()) {
            return;
        }
        if (empty($_SESSION['role']) || !in_array($_SESSION['role'], $roles, true)) {
            self::deny('Insufficient privileges.');
        }
    }

    /**
     * Require a specific permission slug. Admin always passes.
     */
    public static function requirePermission(string $permSlug): void {
        self::requireAuth();
        if (self::isAdmin()) {
            return;
        }
        if (!RBACService::hasPermission($permSlug)) {
            self::deny('Permission denied: ' . $permSlug);
        }
    }

    /**
     * Require ANY of the listed permissions.
     */
    public static function requireAnyPermission(array $permSlugs): void {
        self::requireAuth();
        if (self::isAdmin()) {
            return;
        }
        foreach ($permSlugs as $slug) {
            if (RBACService::hasPermission($slug)) {
                return;
            }
        }
        self::deny('Permission denied.');
    }

    /**
     * Require ALL of the listed permissions.
     */
    public static function requireAllPermissions(array $permSlugs): void {
        self::requireAuth();
        if (self::isAdmin()) {
            return;
        }
        foreach ($permSlugs as $slug) {
            if (!RBACService::hasPermission($slug)) {
                self::deny('Permission denied: ' . $slug);
            }
        }
    }

    /**
     * Require ownership OR elevated access (staff/admin).
     * For APIs that expose a single resource by ID.
     */
    public static function requireOwnership(string $table, string $idColumn, int $resourceId, string $ownerColumn = 'user_id'): void {
        self::requireAuth();
        if (OwnershipValidator::isElevated()) {
            return;
        }
        if (!OwnershipValidator::owns($table, $idColumn, $resourceId, $ownerColumn)) {
            self::deny('You do not own this resource.');
        }
    }

    /**
     * Combined: require permission AND ownership.
     * Elevated users only need permission; customers need both.
     */
    public static function requirePermissionAndOwnership(string $permSlug, string $table, string $idColumn, int $resourceId, string $ownerColumn = 'user_id'): void {
        self::requireAuth();
        if (self::isAdmin()) {
            return;
        }
        if (!RBACService::hasPermission($permSlug)) {
            self::deny('Permission denied: ' . $permSlug);
        }
        if (OwnershipValidator::isElevated()) {
            return;
        }
        if (!OwnershipValidator::owns($table, $idColumn, $resourceId, $ownerColumn)) {
            self::deny('You do not own this resource.');
        }
    }

    /**
     * Assert the current user is a customer (for customer-only routes).
     */
    public static function requireCustomer(): void {
        self::requireRole(Permissions::ROLE_CUSTOMER);
    }

    /**
     * Assert the current user is staff.
     */
    public static function requireStaff(): void {
        self::requireRole(Permissions::ROLE_STAFF);
    }

    /**
     * Assert the current user is admin.
     */
    public static function requireAdmin(): void {
        self::requireRole(Permissions::ROLE_ADMIN);
    }

    /**
     * Assert the current user is staff OR admin.
     */
    public static function requireElevated(): void {
        self::requireRoles([Permissions::ROLE_STAFF, Permissions::ROLE_ADMIN]);
    }

    // ============================================================
    // Convenience booleans (after auth check)
    // ============================================================

    public static function isAdmin(): bool {
        return !empty($_SESSION['role']) && $_SESSION['role'] === Permissions::ROLE_ADMIN;
    }

    public static function isStaff(): bool {
        return !empty($_SESSION['role']) && $_SESSION['role'] === Permissions::ROLE_STAFF;
    }

    public static function isCustomer(): bool {
        return !empty($_SESSION['role']) && $_SESSION['role'] === Permissions::ROLE_CUSTOMER;
    }

    public static function isElevated(): bool {
        return self::isAdmin() || self::isStaff();
    }

    // ============================================================
    // Internals
    // ============================================================

    /**
     * Detect if the current request is an API/AJAX call.
     */
    public static function isApi(): bool {
        $isAjax = !empty($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest';
        $hasJsonAccept = !empty($_SERVER['HTTP_ACCEPT']) && strpos($_SERVER['HTTP_ACCEPT'], 'application/json') !== false;
        $script = $_SERVER['SCRIPT_NAME'] ?? '';
        $isApiPath = (strpos($script, '/apis/') !== false || strpos($script, '/api/') !== false);
        return $isAjax || $hasJsonAccept || $isApiPath || !empty($_GET['action']) || !empty($_POST['action']);
    }

    /**
     * Deny access with appropriate response type.
     */
    private static function deny(string $message): void {
        if (self::isApi()) {
            Response::forbidden($message);
        }
        // Web fallback
        if (headers_sent()) {
            die('<h1>403 Forbidden</h1><p>' . htmlspecialchars($message) . '</p>');
        }
        http_response_code(403);
        Response::redirect(BASE_URL . 'modules/dashboard/?error=unauthorized');
    }
}
