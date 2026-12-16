<?php
namespace Core\Helpers;

/**
 * SecurityHelper provides common security functions like CSRF protection and input validation.
 */
class SecurityHelper {
    /**
     * Generate or retrieve the CSRF token for the current session.
     */
    public static function generateCSRFToken() {
        if (!isset($_SESSION['csrf_token'])) {
            $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
        }
        return $_SESSION['csrf_token'];
    }

    /**
     * Validate a provided token against the session CSRF token.
     */
    public static function validateCSRFToken($token) {
        return isset($_SESSION['csrf_token']) && is_string($token) && $token !== '' && hash_equals($_SESSION['csrf_token'], $token);
    }

    /**
     * Require a valid CSRF token on state-changing requests (header or POST param).
     */
    public static function requireValidCSRF(): void {
        $token = $_POST['csrf_token'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
        if (!self::validateCSRFToken($token)) {
            if (!headers_sent()) {
                http_response_code(403);
                header('Content-Type: application/json; charset=utf-8');
            }
            echo json_encode(['success' => false, 'message' => 'Invalid or expired security token. Please refresh the page.']);
            exit;
        }
    }

    /**
     * Basic username validation.
     */
    public static function validateUsername($username) {
        $username = trim($username);
        if (strlen($username) < 3 || strlen($username) > 50) return false;
        if (!preg_match('/^[a-zA-Z0-9_]+$/', $username)) return false;
        return $username;
    }

    /**
     * Basic password length validation.
     */
    public static function validatePassword($password) {
        if (strlen($password) < 6 || strlen($password) > 255) return false;
        return $password;
    }

    /**
     * Check if a username has exceeded maximum login attempts.
     */
    public static function checkLoginAttempts($username) {
        $conn = getDBConnection();
        $lockout_time = defined('LOGIN_LOCKOUT_TIME') ? LOGIN_LOCKOUT_TIME : 900;
        $max_attempts = defined('MAX_LOGIN_ATTEMPTS') ? MAX_LOGIN_ATTEMPTS : 5;
        $ip = $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';

        // Scope per (username + IP) so attackers cannot lock out admins from remote IPs,
        // while still throttling broad IP spraying across usernames.
        $stmt = $conn->prepare(
            "SELECT
                SUM(CASE WHEN username = ? AND ip_address = ? THEN 1 ELSE 0 END) AS pair_attempts,
                SUM(CASE WHEN ip_address = ? THEN 1 ELSE 0 END) AS ip_attempts
             FROM login_attempts
             WHERE attempt_time > DATE_SUB(NOW(), INTERVAL ? SECOND)"
        );
        if (!$stmt) return false;
        $stmt->bind_param("sssi", $username, $ip, $ip, $lockout_time);
        $stmt->execute();
        $res = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        return ((int)($res['pair_attempts'] ?? 0) >= $max_attempts)
            || ((int)($res['ip_attempts'] ?? 0) >= ($max_attempts * 3));
    }

    /**
     * Record a failed login attempt.
     */
    public static function recordLoginAttempt($username) {
        $conn = getDBConnection();
        $ip = $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
        $stmt = $conn->prepare("INSERT INTO login_attempts (username, ip_address) VALUES (?, ?)");
        if (!$stmt) return;
        $stmt->bind_param("ss", $username, $ip);
        $stmt->execute();
        $stmt->close();
    }

    /**
     * Clear failed login attempts for a username on the current IP.
     */
    public static function clearLoginAttempts($username) {
        $conn = getDBConnection();
        $ip = $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
        $stmt = $conn->prepare("DELETE FROM login_attempts WHERE username = ? AND ip_address = ?");
        if (!$stmt) return;
        $stmt->bind_param("ss", $username, $ip);
        $stmt->execute();
        $stmt->close();
    }
}
