<?php
/**
 * UserService — Lightweight helper for other modules that need user data.
 * All CUD operations are handled directly in modules/users/index.php AJAX router.
 */

namespace Modules\Users;

use Core\Database;

class UserService {

    /**
     * Get all users with stats summary.
     * Used by dashboard and other reporting modules.
     */
    public function getUsers(): array {
        $db   = Database::getInstance();
        $conn = $db->getConnection();

        $sql = "SELECT u.user_id, u.user_id AS id, u.username, u.full_name, u.email,
                       u.phone, u.role, u.role_id, u.department, u.is_active, u.created_at,
                       r.role_name
                FROM users u
                LEFT JOIN roles r ON u.role_id = r.id
                ORDER BY u.user_id DESC";

        $res   = $conn->query($sql);
        $users = [];
        $total = $active = $admins = 0;

        while ($row = $res->fetch_assoc()) {
            $users[] = $row;
            $total++;
            if ($row['is_active'])       $active++;
            if ($row['role'] === 'admin') $admins++;
        }

        return [
            'users' => $users,
            'stats' => [
                'total'  => $total,
                'active' => $active,
                'admins' => $admins,
            ],
        ];
    }

    /**
     * Find a user by ID (excluding sensitive password hash).
     */
    public function findById(int $userId): ?array {
        $db   = Database::getInstance();
        $conn = $db->getConnection();
        $stmt = $conn->prepare("SELECT user_id, username, full_name, email, phone, role, role_id, department, profile_image, is_active, email_verified, last_login, created_at FROM users WHERE user_id = ? LIMIT 1");
        $stmt->bind_param("i", $userId);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        return $row ?: null;
    }

    /**
     * Toggle a user's active status (protects self, primary admin, and last active admin).
     */
    public function setActive(int $userId, int $status): bool {
        if ($userId <= 0 || $userId === (int)($_SESSION['user_id'] ?? 0)) {
            return false;
        }
        $status = $status ? 1 : 0;
        $db   = Database::getInstance();
        $conn = $db->getConnection();

        $cur = $conn->prepare("SELECT username, role, is_active FROM users WHERE user_id = ? LIMIT 1");
        $cur->bind_param("i", $userId);
        $cur->execute();
        $target = $cur->get_result()->fetch_assoc();
        $cur->close();
        if (!$target || $target['username'] === 'admin') {
            return false;
        }

        if ($status === 0 && $target['role'] === 'admin' && (int)$target['is_active'] === 1) {
            $adm = $conn->query("SELECT COUNT(*) AS c FROM users WHERE role = 'admin' AND is_active = 1");
            if ((int)($adm->fetch_assoc()['c'] ?? 0) <= 1) {
                return false;
            }
        }

        $stmt = $conn->prepare("UPDATE users SET is_active = ? WHERE user_id = ? AND username != 'admin'");
        $stmt->bind_param("ii", $status, $userId);
        $ok = $stmt->execute();
        $stmt->close();

        if ($ok && $status === 0) {
            if ($s1 = $conn->prepare("DELETE FROM user_sessions WHERE user_id = ?")) {
                $s1->bind_param("i", $userId);
                $s1->execute();
                $s1->close();
            }
            if ($s2 = $conn->prepare("DELETE FROM remember_tokens WHERE user_id = ?")) {
                $s2->bind_param("i", $userId);
                $s2->execute();
                $s2->close();
            }
        }
        return $ok;
    }
}
