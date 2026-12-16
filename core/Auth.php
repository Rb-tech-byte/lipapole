<?php
/**
 * Authentication Service
 */

namespace Core;

class Auth {
    /**
     * Authenticate a user
     */
    public static function authenticate($username, $password) {
        $db = Database::getInstance();
        $conn = $db->getConnection();
        
        $sql = "SELECT user_id, username, password, full_name, role_id, is_active FROM users WHERE username = ? OR email = ?";
        $stmt = $conn->prepare($sql);
        if (!$stmt) {
            return ['success' => false, 'message' => 'Authentication service unavailable.'];
        }
        $stmt->bind_param("ss", $username, $username);
        $stmt->execute();
        $result = $stmt->get_result();
        
        if ($user = $result->fetch_assoc()) {
            if (!$user['is_active']) {
                return ['success' => false, 'message' => 'Account is deactivated.'];
            }
            
            if (password_verify($password, $user['password'])) {
                // Success
                self::setSession($user);
                return ['success' => true, 'user' => $user];
            }
        }
        
        return ['success' => false, 'message' => 'Invalid username or password.'];
    }

    /**
     * Set user session after login
     */
    private static function setSession($user) {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_regenerate_id(true);
        }
        $_SESSION['user_id'] = $user['user_id'];
        $_SESSION['username'] = $user['username'];
        $_SESSION['full_name'] = $user['full_name'];
        $_SESSION['role_id'] = $user['role_id'];
        $_SESSION['LAST_ACTIVITY'] = time();
        
        // Fetch Role Name
        $db = Database::getInstance();
        $res = $db->query("SELECT role_slug FROM roles WHERE id = ?", [(int)$user['role_id']], "i");
        if ($res && ($role = $res->fetch_assoc())) {
            $_SESSION['role'] = $role['role_slug'];
        } else {
            $_SESSION['role'] = 'customer';
        }
        
        \Core\Services\RBACService::loadUserPermissions($user['user_id']);
    }

    /**
     * Logout current user
     */
    public static function logout() {
        session_unset();
        session_destroy();
    }
}
