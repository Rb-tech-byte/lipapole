<?php
/**
 * Notification Service
 */

namespace Core;

use Core\Database;
use Core\Services\TranslationService;

class NotificationService {
    /**
     * Create a business notification for a user (logged in user_notifications table)
     */
    public static function createBusiness($userId, $type, $title, $message, $related = []) {
        $db = Database::getInstance();

        // Auto-translation logic
        if (getSetting('auto_translate_enabled', '0') === '1') {
            $userQuery = $db->query("SELECT preferred_language FROM users WHERE user_id = ?", [$userId], "i");
            $user = $userQuery->fetch_assoc();
            $targetLang = $user['preferred_language'] ?? 'en';

            if ($targetLang !== 'en') {
                $title = TranslationService::translate($title, $targetLang, 'en');
                $message = TranslationService::translate($message, $targetLang, 'en');
            }
        }

        $sql = "INSERT INTO user_notifications (user_id, notification_type, title, message, related_order_id, related_plan_id, related_payment_id) 
                VALUES (?, ?, ?, ?, ?, ?, ?)";
        
        $orderId = !empty($related['order_id']) ? (int)$related['order_id'] : null;
        $planId = !empty($related['plan_id']) ? (int)$related['plan_id'] : null;
        $paymentId = !empty($related['payment_id']) ? (int)$related['payment_id'] : null;

        return $db->query($sql, [$userId, $type, $title, $message, $orderId, $planId, $paymentId], "isssiii");
    }

    /**
     * Log an email notification in notification_logs table.
     */
    public static function logEmailNotification(
        $installmentSl,
        string $recipientEmail,
        string $recipientType,
        string $recipientName,
        string $notificationType,
        $daysBeforeExpiry,
        string $subject,
        string $bodyPreview,
        string $status = 'Sent',
        $errorMessage = null,
        string $triggeredBy = 'system',
        $triggeredByUser = null
    ) {
        try {
            $conn = getDBConnection();
            $allowedRecipientTypes = ['admin', 'user', 'salesperson', 'supplier'];
            $rtype = in_array($recipientType, $allowedRecipientTypes, true) ? $recipientType : 'user';

            $allowedNotifTypes = ['expiry_reminder', 'expired_alert', 'payment_reminder', 'renewal_notice', 'manual_reminder', 'welcome', 'custom'];
            $ntype = in_array($notificationType, $allowedNotifTypes, true) ? $notificationType : 'custom';

            $allowedStatuses = ['Sent', 'Failed', 'Pending', 'Bounced'];
            $st = in_array($status, $allowedStatuses, true) ? $status : 'Pending';

            $trigBy = ($triggeredBy === 'manual') ? 'manual' : 'system';
            $sl = (int)$installmentSl;
            $days = ($daysBeforeExpiry !== null) ? (int)$daysBeforeExpiry : null;
            $trigUser = (!empty($triggeredByUser) && (int)$triggeredByUser > 0) ? (int)$triggeredByUser : null;

            // notification_logs has fk_nl_subscription -> installments(sl); use legacy row check or skip cleanly if only V2 plan_id
            $chk = $conn->prepare("SELECT sl FROM installments WHERE sl = ? LIMIT 1");
            if (!$chk) return false;
            $chk->bind_param("i", $sl);
            $chk->execute();
            $hasLegacy = $chk->get_result()->num_rows > 0;
            $chk->close();
            if (!$hasLegacy) {
                return false;
            }

            $stmt = $conn->prepare(
                "INSERT INTO notification_logs
                 (installment_sl, recipient_email, recipient_type, recipient_name, notification_type, days_before_expiry, subject, body_preview, status, error_message, triggered_by, triggered_by_user)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
            );
            if (!$stmt) return false;
            $rname = substr($recipientName, 0, 100);
            $subj = substr($subject, 0, 255);
            $err = $errorMessage !== null ? substr((string)$errorMessage, 0, 500) : null;
            $stmt->bind_param("issssisssssi", $sl, $recipientEmail, $rtype, $rname, $ntype, $days, $subj, $bodyPreview, $st, $err, $trigBy, $trigUser);
            $ok = $stmt->execute();
            $stmt->close();
            return $ok;
        } catch (\Throwable $e) {
            error_log("logEmailNotification error: " . $e->getMessage());
            return false;
        }
    }

    /**
     * Create a notification for a user (System alert in notifications table)
     */
    public static function create($userId, $title, $message, $type = 'info', $link = null) {
        $db = Database::getInstance();
        $allowedTypes = ['info', 'success', 'warning', 'danger'];
        $safeType = in_array($type, $allowedTypes, true) ? $type : 'info';
        $sql = "INSERT INTO notifications (user_id, title, message, type, link) VALUES (?, ?, ?, ?, ?)";
        return $db->query($sql, [(int)$userId, $title, $message, $safeType, $link], "issss");
    }

    /**
     * Create a notification for all admins
     */
    public static function createForAdmins($title, $message, $type = 'info', $link = null) {
        $db = Database::getInstance();
        $res = $db->query(
            "SELECT u.user_id FROM users u
             LEFT JOIN roles r ON r.id = u.role_id
             WHERE u.is_active = 1 AND (u.role = ? OR r.role_slug = ?)",
            [\Core\Permissions::ROLE_ADMIN, \Core\Permissions::ROLE_ADMIN],
            "ss"
        );
        if (!$res) return false;
        while ($row = $res->fetch_assoc()) {
            self::create($row['user_id'], $title, $message, $type, $link);
        }
        return true;
    }

    /**
     * Get count of unread notifications for a user (combines both tables)
     */
    public static function getUnreadCount($userId) {
        $db = Database::getInstance();
        $res1 = $db->query("SELECT COUNT(*) as count FROM notifications WHERE user_id = ? AND is_read = 0", [$userId], "i");
        $res2 = $db->query("SELECT COUNT(*) as count FROM user_notifications WHERE user_id = ? AND is_read = 0", [$userId], "i");
        
        $count1 = $res1->fetch_assoc()['count'] ?? 0;
        $count2 = $res2->fetch_assoc()['count'] ?? 0;
        
        return $count1 + $count2;
    }

    /**
     * Get notifications for a user (combines both tables)
     */
    public static function getNotifications($userId, $limit = 10) {
        $db = Database::getInstance();
        
        // Use a UNION to get from both tables, unified for UI with explicit CONVERT to avoid illegal mix of collations
        $sql = "(SELECT CAST(id AS UNSIGNED) as id, 
                        CONVERT(title USING utf8mb4) as title, 
                        CONVERT(message USING utf8mb4) as message, 
                        CONVERT(type USING utf8mb4) as alert_type, 
                        CONVERT('system' USING utf8mb4) as entry_type, 
                        CONVERT(link USING utf8mb4) as link, 
                        CAST(is_read AS UNSIGNED) as is_read, 
                        created_at, 
                        NULL as notification_type 
                 FROM notifications WHERE user_id = ?)
                UNION ALL
                (SELECT CAST(id AS UNSIGNED) as id, 
                        CONVERT(title USING utf8mb4) as title, 
                        CONVERT(message USING utf8mb4) as message, 
                        CONVERT('info' USING utf8mb4) as alert_type, 
                        CONVERT('business' USING utf8mb4) as entry_type, 
                        NULL as link, 
                        CAST(is_read AS UNSIGNED) as is_read, 
                        created_at, 
                        CONVERT(notification_type USING utf8mb4) as notification_type 
                 FROM user_notifications WHERE user_id = ?)
                ORDER BY created_at DESC LIMIT ?";
        
        $res = $db->query($sql, [$userId, $userId, $limit], "iii");
        $notifications = [];
        while ($row = $res->fetch_assoc()) $notifications[] = $row;
        return $notifications;
    }

    /**
     * Mark a notification as read
     */
    public static function markRead($id, $userId, $type = 'system') {
        $db = Database::getInstance();
        $table = ($type === 'business') ? 'user_notifications' : 'notifications';
        return $db->query("UPDATE $table SET is_read = 1 WHERE id = ? AND user_id = ?", [$id, $userId], "ii");
    }

    /**
     * Mark all notifications for a user as read
     */
    public static function markAllRead($userId) {
        $db = Database::getInstance();
        $db->query("UPDATE notifications SET is_read = 1 WHERE user_id = ?", [$userId], "i");
        $db->query("UPDATE user_notifications SET is_read = 1 WHERE user_id = ?", [$userId], "i");
        return true;
    }
}
