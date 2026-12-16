<?php
require_once '../../core/config.php';

// Check if user is logged in
use Core\Middleware\AuthMiddleware;

AuthMiddleware::requireAuth();

// Check session timeout
header('Content-Type: application/json');
$user_id = $_SESSION['user_id'];
$action = isset($_GET['action']) ? $_GET['action'] : (isset($_POST['action']) ? $_POST['action'] : '');

try {
    switch ($action) {
        case 'getCount':
            $count = getUnreadNotificationCount($user_id);
            echo json_encode(['success' => true, 'count' => $count]);
            break;

        case 'getRecent':
            $notifications = getNotifications($user_id, 10);
            $count = getUnreadNotificationCount($user_id);
            echo json_encode(['success' => true, 'notifications' => $notifications, 'count' => $count]);
            break;

        case 'markRead':
            if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
                http_response_code(405);
                echo json_encode(['success' => false, 'message' => 'Invalid request method']);
                break;
            }
            \Core\Helpers\SecurityHelper::requireValidCSRF();
            $id = isset($_POST['id']) ? intval($_POST['id']) : 0;
            $entry_type = isset($_POST['entry_type']) ? $_POST['entry_type'] : 'system';
            if ($id > 0) {
                \Core\NotificationService::markRead($id, $user_id, $entry_type);
                echo json_encode(['success' => true]);
            } else {
                echo json_encode(['success' => false, 'message' => 'Invalid notification ID']);
            }
            break;

        case 'markAllRead':
            if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
                http_response_code(405);
                echo json_encode(['success' => false, 'message' => 'Invalid request method']);
                break;
            }
            \Core\Helpers\SecurityHelper::requireValidCSRF();
            markAllNotificationsRead($user_id);
            echo json_encode(['success' => true]);
            break;

        default:
            echo json_encode(['success' => false, 'message' => 'Invalid action']);
    }
} catch (Exception $e) {
    echo json_encode(\Core\Helpers\ErrorHelper::logAndRespond($e, 'Notifications API'));
}
exit();
?>
