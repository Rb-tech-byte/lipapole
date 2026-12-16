<?php
namespace Core\Services;

/**
 * AuthService handles authentication, session management, and remember me functionality.
 */
class AuthService {
    /**
     * Track user session activity in the database.
     */
    public static function trackUserSession($user_id) {
        try {
            $conn = getDBConnection();
            $session_id = session_id();
            $ip = $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
            $user_agent = isset($_SERVER['HTTP_USER_AGENT']) ? substr($_SERVER['HTTP_USER_AGENT'], 0, 500) : '';

            // Update existing session row first; only insert if no row exists for this session_id
            $upd = $conn->prepare("UPDATE user_sessions SET user_id = ?, last_activity = NOW(), ip_address = ?, user_agent = ? WHERE session_id = ?");
            if ($upd) {
                $upd->bind_param("isss", $user_id, $ip, $user_agent, $session_id);
                $upd->execute();
                $affected = $upd->affected_rows;
                $upd->close();
                if ($affected > 0) {
                    return;
                }
            }

            $chk = $conn->prepare("SELECT id FROM user_sessions WHERE session_id = ? LIMIT 1");
            if ($chk) {
                $chk->bind_param("s", $session_id);
                $chk->execute();
                $exists = $chk->get_result()->num_rows > 0;
                $chk->close();
                if ($exists) {
                    return;
                }
            }

            $stmt = $conn->prepare("INSERT INTO user_sessions (user_id, session_id, ip_address, user_agent, last_activity)
                                   VALUES (?, ?, ?, ?, NOW())");
            if ($stmt) {
                $stmt->bind_param("isss", $user_id, $session_id, $ip, $user_agent);
                $stmt->execute();
                $stmt->close();
            }
        } catch (\Exception $e) {
            error_log("Session tracking error: " . $e->getMessage());
        }
    }

    /**
     * Remove current user session from the database.
     */
    public static function removeUserSession() {
        try {
            $conn = getDBConnection();
            $session_id = session_id();
            $stmt = $conn->prepare("DELETE FROM user_sessions WHERE session_id = ?");
            $stmt->bind_param("s", $session_id);
            $stmt->execute();
            $stmt->close();
        } catch (\Exception $e) {
            error_log("Remove session error: " . $e->getMessage());
        }
    }

    /**
     * Check if the current session has been forced to logout.
     */
    public static function checkForceLogout() {
        try {
            $conn = getDBConnection();
            $session_id = session_id();
            $stmt = $conn->prepare("SELECT force_logout FROM user_sessions WHERE session_id = ?");
            $stmt->bind_param("s", $session_id);
            $stmt->execute();
            $result = $stmt->get_result();

            if ($result->num_rows > 0) {
                $row = $result->fetch_assoc();
                $stmt->close();
                return $row['force_logout'] == 1;
            }
            $stmt->close();
            return false;
        } catch (\Exception $e) {
            return false;
        }
    }

    /**
     * Validate the "Remember Me" token from cookies.
     */
    public static function validateRememberToken() {
        if (!isset($_COOKIE['remember_token'])) return null;

        $token = $_COOKIE['remember_token'];
        $token_hash = hash('sha256', $token);

        try {
            $conn = getDBConnection();
            $stmt = $conn->prepare("SELECT rt.user_id, u.username, u.full_name, COALESCE(r.role_slug, u.role) AS role, u.role_id 
                                   FROM remember_tokens rt 
                                   JOIN users u ON rt.user_id = u.user_id 
                                   LEFT JOIN roles r ON r.id = u.role_id
                                   WHERE rt.token_hash = ? AND rt.expires_at > NOW() AND u.is_active = 1");
            $stmt->bind_param("s", $token_hash);
            $stmt->execute();
            $result = $stmt->get_result();

            if ($result->num_rows > 0) {
                $user = $result->fetch_assoc();
                $stmt->close();
                return $user;
            }

            $stmt->close();
            self::clearRememberToken();
            return null;
        } catch (\Exception $e) {
            return null;
        }
    }

    /**
     * Create a new "Remember Me" token for a user.
     */
    public static function createRememberToken($user_id) {
        $token = bin2hex(random_bytes(32));
        $token_hash = hash('sha256', $token);

        try {
            $conn = getDBConnection();
            $del = $conn->prepare("DELETE FROM remember_tokens WHERE user_id = ?");
            $del->bind_param("i", $user_id);
            $del->execute();
            $del->close();

            $stmt = $conn->prepare("INSERT INTO remember_tokens (user_id, token_hash, expires_at) VALUES (?, ?, DATE_ADD(NOW(), INTERVAL 30 DAY))");
            $stmt->bind_param("is", $user_id, $token_hash);
            $stmt->execute();
            $stmt->close();

            $secure = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off');
            setcookie('remember_token', $token, [
                'expires'  => time() + (86400 * 30),
                'path'     => '/',
                'domain'   => '',
                'secure'   => $secure,
                'httponly' => true,
                'samesite' => 'Lax',
            ]);

            return $token;
        } catch (\Exception $e) {
            return false;
        }
    }

    /**
     * Clear the "Remember Me" token for a user.
     */
    public static function clearRememberToken($user_id = null) {
        try {
            $conn = getDBConnection();
            if ($user_id) {
                $stmt = $conn->prepare("DELETE FROM remember_tokens WHERE user_id = ?");
                if ($stmt) {
                    $stmt->bind_param("i", $user_id);
                    $stmt->execute();
                    $stmt->close();
                }
            } elseif (!empty($_COOKIE['remember_token'])) {
                $token_hash = hash('sha256', (string)$_COOKIE['remember_token']);
                $stmt = $conn->prepare("DELETE FROM remember_tokens WHERE token_hash = ?");
                if ($stmt) {
                    $stmt->bind_param("s", $token_hash);
                    $stmt->execute();
                    $stmt->close();
                }
            }
        } catch (\Exception $e) {}

        $secure = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off');
        setcookie('remember_token', '', [
            'expires'  => time() - 3600,
            'path'     => '/',
            'domain'   => '',
            'secure'   => $secure,
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
    }

    /**
     * Clean expired sessions from the database.
     */
    public static function cleanExpiredSessions($timeout) {
        try {
            $conn = getDBConnection();
            $stmt = $conn->prepare("DELETE FROM user_sessions WHERE last_activity < DATE_SUB(NOW(), INTERVAL ? SECOND)");
            $stmt->bind_param("i", $timeout);
            $stmt->execute();
            $stmt->close();
        } catch (\Exception $e) {}
    }
}
