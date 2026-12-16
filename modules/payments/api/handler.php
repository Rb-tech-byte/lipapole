<?php
/**
 * Payments Module API Handler
 */

if (!defined('ROOT_PATH')) {
    http_response_code(403);
    exit('Direct access denied');
}

use Core\Permissions;
use Core\RBAC;
use Modules\Payments\PaymentService;

$service = new PaymentService();

switch ($action) {
    case 'list':
        $filters = [
            'status' => $_GET['status'] ?? ''
        ];
        $payments = $service->getPayments($filters);
        echo json_encode(['success' => true, 'data' => $payments]);
        break;

    case 'add':
        RBAC::requirePermission(Permissions::PAYMENTS_MAKE);
        
        $data = [
            'plan_id'   => (int)($_POST['plan_id'] ?? 0),
            'amount'    => (float)($_POST['amount'] ?? 0),
            'method'    => $_POST['payment_method'] ?? 'Manual',
            'reference' => $_POST['reference_no'] ?? '',
            'notes'     => $_POST['notes'] ?? '',
            'user_id'   => (int)$_SESSION['user_id'],
            'date'      => $_POST['payment_date'] ?? date('Y-m-d H:i:s'),
            'status'    => (($_POST['payment_method'] ?? '') === 'Selcom') ? 'pending' : 'awaiting_verification'
        ];
        
        $result = $service->addPayment($data);
        echo json_encode($result);
        break;

    case 'verify':
        RBAC::requirePermission('view_dashboard_admin');
        $paymentId = (int)($_POST['payment_id'] ?? 0);
        $result = $service->verifyPayment($paymentId);
        echo json_encode($result);
        break;

    case 'processFull':
        RBAC::requirePermission(Permissions::PAYMENTS_MAKE);
        $data = [
            'product_id' => (int)($_POST['product_id'] ?? 0),
            'method'     => $_POST['method'] ?? 'Offline Cash',
            'phone'      => $_POST['phone'] ?? '',
            'user_id'    => (int)$_SESSION['user_id']
        ];
        $result = $service->processFullPayment($data);
        echo json_encode($result);
        break;

    case 'delete':
        RBAC::requirePermission('view_dashboard_admin');
        $paymentId = (int)($_POST['payment_id'] ?? 0);
        $result = $service->deletePayment($paymentId);
        echo json_encode($result);
        break;

    case 'update':
        RBAC::requirePermission('view_dashboard_admin');
        $paymentId = (int)($_POST['payment_id'] ?? 0);
        $data = [
            'amount'    => (float)($_POST['amount'] ?? 0),
            'method'    => $_POST['payment_method'] ?? 'Manual',
            'date'      => $_POST['payment_date'] ?? date('Y-m-d H:i:s'),
            'reference' => $_POST['reference_no'] ?? '',
            'notes'     => $_POST['notes'] ?? ''
        ];
        $result = $service->updatePayment($paymentId, $data);
        echo json_encode($result);
        break;

    default:
        echo json_encode(['success' => false, 'message' => 'Action not supported in Payments module']);
        break;
}
