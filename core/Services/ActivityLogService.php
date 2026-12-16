<?php
namespace Core\Services;

/**
 * ActivityLogService handles system audit logging and activity tracking.
 */
class ActivityLogService {
    /**
     * Log a user activity in the database.
     */
    public static function logActivity($user_id, $username, $action, $details = '') {
        try {
            $conn = getDBConnection();

            $ip = $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
            $uid = (int)$user_id;
            $uname = substr((string)($username ?: 'system'), 0, 50);
            $act = substr((string)$action, 0, 100);
            $stmt = $conn->prepare("INSERT INTO activity_logs (user_id, username, action, details, ip_address) VALUES (?, ?, ?, ?, ?)");
            if (!$stmt) {
                return false;
            }
            $stmt->bind_param("issss", $uid, $uname, $act, $details, $ip);
            $stmt->execute();
            $stmt->close();

            return true;
        } catch (\Throwable $e) {
            error_log("Activity logging error: " . $e->getMessage());
            return false;
        }
    }

    /**
     * Retrieve activity logs from the database.
     */
    public static function getActivityLogs($user_id = null, $isAdmin = false, $limit = null) {
        try {
            $conn = getDBConnection();
            
            if ($isAdmin && $user_id === null) {
                $sql = "SELECT * FROM activity_logs ORDER BY timestamp DESC";
                if ($limit) $sql .= " LIMIT ?";
                $stmt = $conn->prepare($sql);
                if ($limit) $stmt->bind_param("i", $limit);
            } else {
                $sql = "SELECT * FROM activity_logs WHERE user_id = ? ORDER BY timestamp DESC";
                if ($limit) $sql .= " LIMIT ?";
                $stmt = $conn->prepare($sql);
                if ($limit) {
                    $stmt->bind_param("ii", $user_id, $limit);
                } else {
                    $stmt->bind_param("i", $user_id);
                }
            }

            $stmt->execute();
            $result = $stmt->get_result();
            $logs = [];
            while ($row = $result->fetch_assoc()) {
                $logs[] = $row;
            }
            $stmt->close();

            return $logs;
        } catch (\Exception $e) {
            error_log("Get activity logs error: " . $e->getMessage());
            return [];
        }
    }
}
