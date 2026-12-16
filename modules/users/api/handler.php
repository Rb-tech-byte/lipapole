<?php
/**
 * Users Module — Legacy API Handler
 * All primary CUD actions are handled in modules/users/index.php.
 * This handler proxies list/status calls for backward compatibility.
 */

if (basename($_SERVER['SCRIPT_FILENAME'] ?? '') === basename(__FILE__)) {
    http_response_code(403);
    exit(json_encode(['success' => false, 'message' => 'Direct access forbidden']));
}

use Core\Middleware\AuthMiddleware;
use Core\Middleware\OwnershipValidator;
use Core\Helpers\SecurityHelper;
use Modules\Users\UserService;

$service = new UserService();
$action = $action ?? ($_GET['action'] ?? '');

switch ($action) {
    case 'list':
        AuthMiddleware::requirePermission('users.view');
        $result = $service->getUsers();
        echo json_encode(['success' => true, 'data' => $result['users'], 'stats' => $result['stats']]);
        break;

    case 'toggleStatus':
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
            http_response_code(405);
            echo json_encode(['success' => false, 'message' => 'POST method required']);
            break;
        }
        SecurityHelper::requireValidCSRF();
        AuthMiddleware::requirePermission('users.edit');
        $id     = (int)($_POST['user_id']   ?? 0);
        $status = (int)($_POST['is_active'] ?? 0);
        $target = $service->findById($id);
        if (!$target) {
            echo json_encode(['success' => false, 'message' => 'User not found']);
            break;
        }
        if (($target['role'] ?? '') === 'admin' && !OwnershipValidator::isAdmin()) {
            http_response_code(403);
            echo json_encode(['success' => false, 'message' => 'Admin privilege required']);
            break;
        }
        $ok = $service->setActive($id, $status);
        echo json_encode(['success' => $ok]);
        break;

    default:
        echo json_encode(['success' => false, 'message' => 'Action not supported. Use modules/users/index.php directly.']);
        break;
}
