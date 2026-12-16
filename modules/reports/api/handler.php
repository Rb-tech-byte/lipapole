<?php
/**
 * Reports Module API Handler
 */

if (basename($_SERVER['SCRIPT_FILENAME'] ?? '') === basename(__FILE__)) {
    http_response_code(403);
    exit(json_encode(['success' => false, 'message' => 'Direct access forbidden']));
}

use Core\Middleware\AuthMiddleware;
use Core\Middleware\OwnershipValidator;
use Modules\Reports\ReportService;

$service = new ReportService();
$action  = $action ?? ($_GET['action'] ?? '');

switch ($action) {
    case 'revenue':
        AuthMiddleware::requirePermission('view_reports');
        $isElevated = OwnershipValidator::isElevated();
        $data = $service->getRevenueReport((int)($_SESSION['user_id'] ?? 0), $isElevated);
        echo json_encode(['success' => true, 'data' => $data, 'currency' => getCurrency()]);
        break;

    default:
        echo json_encode(['success' => false, 'message' => 'Action not supported in Reports module']);
        break;
}
