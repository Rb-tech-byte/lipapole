<?php
/**
 * Manual Payment Verification API
 * Allows admin to manually verify pending Selcom payments
 */

ob_start();
error_reporting(0);
ini_set('display_errors', '0');
header('Content-Type: application/json');

require_once __DIR__ . '/../core/config.php';

use Core\Middleware\AuthMiddleware;

// Require authentication & payments.verify permission (admin always allowed)
AuthMiddleware::requireAuth();
AuthMiddleware::requirePermission('payments.verify');
$user = $_SESSION;

$action = $_POST['action'] ?? $_GET['action'] ?? '';
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' || in_array($action, ['verifyPayment', 'checkStatus', 'addPayment', 'deletePayment', 'editPayment'], true)) {
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
        http_response_code(405);
        echo json_encode(['success' => false, 'message' => 'POST method required']);
        exit;
    }
    \Core\Helpers\SecurityHelper::requireValidCSRF();
}

try {
    $db = \Core\Database::getInstance();
    $conn = $db->getConnection();
    
    // Get pending and failed payments for admin review
    if ($action === 'getPending') {
        $stmt = $conn->prepare("
            SELECT p.payment_id, p.plan_id, p.amount, p.payment_method,
                   p.transaction_reference, p.selcom_order_id, p.payment_status,
                   p.created_at, p.paid_at,
                   u.full_name as member_name, u.phone,
                   pr.product_name
            FROM installment_plan_payments p
            JOIN installment_plans ip ON p.plan_id = ip.plan_id
            JOIN users u ON ip.user_id = u.user_id
            LEFT JOIN products pr ON ip.product_id = pr.product_id
            WHERE p.payment_status IN ('pending', 'failed', 'awaiting_verification')
            ORDER BY p.created_at DESC
            LIMIT 100
        ");
        $stmt->execute();
        $result = $stmt->get_result();
        $payments = [];
        
        while ($row = $result->fetch_assoc()) {
            $payments[] = [
                'id' => $row['payment_id'],
                'plan_id' => $row['plan_id'],
                'amount' => $row['amount'],
                'method' => $row['payment_method'],
                'reference' => $row['transaction_reference'],
                'transaction_id' => $row['selcom_order_id'],
                'date' => $row['created_at'],
                'status' => $row['payment_status'],
                'member' => $row['member_name'],
                'phone' => $row['phone'],
                'plan_name' => $row['product_name'] ?? ('Plan #' . $row['plan_id'])
            ];
        }
        
        echo json_encode([
            'success' => true,
            'count' => count($payments),
            'payments' => $payments
        ]);
        exit;
    }
    
    // Manually verify a payment
    if ($action === 'verifyPayment') {
        $paymentId = isset($_POST['payment_id']) ? (int)$_POST['payment_id'] : 0;
        $reference = $_POST['reference'] ?? '';
        $notes = $_POST['notes'] ?? 'Manually verified by admin';
        
        if ($paymentId <= 0) {
            echo json_encode(['success' => false, 'message' => 'Invalid payment ID']);
            exit;
        }
        
        $conn->begin_transaction();
        
        try {
            // Get payment details with row lock
            $stmt = $conn->prepare("
                SELECT p.*, u.email, u.phone, u.full_name, ip.user_id
                FROM installment_plan_payments p
                JOIN installment_plans ip ON p.plan_id = ip.plan_id
                JOIN users u ON ip.user_id = u.user_id
                WHERE p.payment_id = ? AND p.payment_status IN ('pending', 'failed', 'awaiting_verification')
                FOR UPDATE
            ");
            $stmt->bind_param('i', $paymentId);
            $stmt->execute();
            $payment = $stmt->get_result()->fetch_assoc();
            $stmt->close();
            
            if (!$payment) {
                throw new Exception('Payment not found or already paid');
            }
            
            // Update payment status to paid, preserving transaction_reference while recording supplied ref
            $stmt = $conn->prepare("
                UPDATE installment_plan_payments 
                SET payment_status = 'paid', 
                    payment_reference = COALESCE(NULLIF(?, ''), payment_reference),
                    selcom_reference = COALESCE(NULLIF(?, ''), selcom_reference),
                    verified_by = ?,
                    verified_at = NOW(),
                    paid_at = COALESCE(paid_at, NOW()),
                    verification_notes = CONCAT(IFNULL(verification_notes, ''), ' | Manual: ', ?)
                WHERE payment_id = ?
            ");
            $verifierId = (int)($user['user_id'] ?? 0);
            $cleanRef = trim((string)$reference);
            $stmt->bind_param('ssisi', $cleanRef, $cleanRef, $verifierId, $notes, $paymentId);
            $stmt->execute();
            $stmt->close();

            $selcomOrderRef = $payment['selcom_order_id'] ?: $payment['transaction_reference'];
            if (!empty($selcomOrderRef)) {
                $stUpd = $conn->prepare("
                    UPDATE selcom_transactions
                    SET payment_status = 'COMPLETED',
                        processing_status = 'processed',
                        reference = COALESCE(NULLIF(?, ''), reference),
                        processed_at = COALESCE(processed_at, NOW()),
                        updated_at = NOW()
                    WHERE order_id = ?
                ");
                if ($stUpd) {
                    $stUpd->bind_param('ss', $cleanRef, $selcomOrderRef);
                    $stUpd->execute();
                    $stUpd->close();
                }
            }

            // Recalculate plan totals & status
            $paymentService = new \Modules\Payments\PaymentService();
            $paymentService->recalculatePlanStatus((int)$payment['plan_id']);

            // Generate receipt if not already generated
            if (empty($payment['receipt_number'])) {
                $receiptService = new \Core\Services\ReceiptService();
                $receiptService->generateInstallmentReceipt($paymentId);
            }
            
            // Log activity
            if (function_exists('logActivity')) {
                logActivity($verifierId, $user['username'] ?? 'admin', 'Payment Verified', 
                    "Manually verified payment #{$paymentId} for {$payment['full_name']} - " . 
                    number_format((float)$payment['amount']) . " Tsh");
            }
            
            $conn->commit();

            // Notify customer
            if (function_exists('createNotification') && !empty($payment['user_id'])) {
                createNotification(
                    (int)$payment['user_id'],
                    'Payment Verified',
                    'Your installment payment of ' . number_format((float)$payment['amount']) . ' TZS has been verified.',
                    'success',
                    'modules/payments/list.php'
                );
            }
            
            echo json_encode([
                'success' => true,
                'message' => "Payment verified successfully for {$payment['full_name']}",
                'payment_id' => $paymentId
            ]);
            
        } catch (Exception $e) {
            $conn->rollback();
            throw $e;
        }
        exit;
    }
    
    // Check Selcom status for a payment
    if ($action === 'checkStatus') {
        $paymentId = isset($_POST['payment_id']) ? (int)$_POST['payment_id'] : 0;

        if ($paymentId <= 0) {
            echo json_encode(['success' => false, 'message' => 'Invalid payment ID']);
            exit;
        }

        // Get payment transaction reference
        $stmt = $conn->prepare("
            SELECT p.plan_id, p.amount, p.selcom_order_id, p.transaction_reference, p.receipt_number, ip.user_id
            FROM installment_plan_payments p
            JOIN installment_plans ip ON p.plan_id = ip.plan_id
            WHERE p.payment_id = ?
        ");
        $stmt->bind_param('i', $paymentId);
        $stmt->execute();
        $payment = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        $orderId = $payment['selcom_order_id'] ?? $payment['transaction_reference'] ?? '';
        if (!$payment || empty($orderId)) {
            echo json_encode(['success' => false, 'message' => 'No Selcom order reference found for this payment']);
            exit;
        }

        // Query Selcom for status
        require_once __DIR__ . '/../core/SelcomService.php';
        $selcom = new \Core\SelcomService();
        $status = $selcom->checkTransactionStatus($orderId);
        $paymentState = $status['payment_state'] ?? ['is_success' => false];

        // Auto-update only when the canonical Selcom status parser confirms success.
        if (!empty($status['success']) && !empty($paymentState['is_success'])) {
            $upd = $conn->prepare("
                UPDATE installment_plan_payments
                SET payment_status = 'paid',
                    selcom_transid = COALESCE(NULLIF(?, ''), selcom_transid),
                    selcom_reference = COALESCE(NULLIF(?, ''), selcom_reference),
                    verified_by = ?,
                    verified_at = NOW(),
                    paid_at = COALESCE(paid_at, NOW())
                WHERE payment_id = ? AND payment_status != 'paid'
            ");
            $verifierId = (int)($user['user_id'] ?? 0);
            $transId = (string)($status['transid'] ?? '');
            $selcomRef = (string)($status['reference'] ?? '');
            $upd->bind_param('ssii', $transId, $selcomRef, $verifierId, $paymentId);
            $upd->execute();
            $updated = $upd->affected_rows > 0;
            $upd->close();
            $status['auto_updated'] = $updated;

            if ($updated) {
                $stUpd = $conn->prepare("
                    UPDATE selcom_transactions
                    SET payment_status = 'COMPLETED',
                        processing_status = 'processed',
                        transid = COALESCE(NULLIF(?, ''), transid),
                        reference = COALESCE(NULLIF(?, ''), reference),
                        processed_at = COALESCE(processed_at, NOW()),
                        updated_at = NOW()
                    WHERE order_id = ?
                ");
                if ($stUpd) {
                    $stUpd->bind_param('sss', $transId, $selcomRef, $orderId);
                    $stUpd->execute();
                    $stUpd->close();
                }

                $paymentService = new \Modules\Payments\PaymentService();
                $paymentService->recalculatePlanStatus((int)$payment['plan_id']);

                if (empty($payment['receipt_number'])) {
                    $receiptService = new \Core\Services\ReceiptService();
                    $receiptService->generateInstallmentReceipt($paymentId);
                }

                if (function_exists('createNotification') && !empty($payment['user_id'])) {
                    createNotification(
                        (int)$payment['user_id'],
                        'Payment Verified',
                        'Your installment payment of ' . number_format((float)$payment['amount']) . ' TZS has been verified.',
                        'success',
                        'modules/payments/list.php'
                    );
                }
            }
        }

        echo json_encode([
            'success' => true,
            'selcom_status' => $status,
            'order_id' => $orderId
        ]);
        exit;
    }

    // CREATE: Add a manual payment record
    if ($action === 'addPayment') {
        $planId = isset($_POST['plan_id']) ? (int)$_POST['plan_id'] : 0;
        $amount = isset($_POST['amount']) ? (float)$_POST['amount'] : 0;
        $reference = $_POST['reference'] ?? '';
        $notes = $_POST['notes'] ?? 'Manual payment added by admin';
        $markAsPaid = isset($_POST['mark_as_paid']) && $_POST['mark_as_paid'] === '1';

        if ($planId <= 0 || $amount <= 0) {
            echo json_encode(['success' => false, 'message' => 'Plan ID and amount are required']);
            exit;
        }

        // Verify plan exists
        $stmt = $conn->prepare("SELECT ip.*, u.full_name, u.email FROM installment_plans ip JOIN users u ON ip.user_id = u.user_id WHERE ip.plan_id = ?");
        $stmt->bind_param('i', $planId);
        $stmt->execute();
        $plan = $stmt->get_result()->fetch_assoc();

        if (!$plan) {
            echo json_encode(['success' => false, 'message' => 'Installment plan not found']);
            exit;
        }

        $status = $markAsPaid ? 'paid' : 'awaiting_verification';
        $paidBy = (int)$plan['user_id'];
        $actorId = (int)($user['user_id'] ?? 0);
        $verifierId = $markAsPaid ? $actorId : null;
        $verifiedAt = $markAsPaid ? date('Y-m-d H:i:s') : null;
        $paidAt = $markAsPaid ? date('Y-m-d H:i:s') : null;

        $stmt = $conn->prepare("
            INSERT INTO installment_plan_payments
            (plan_id, amount, payment_method, payment_status, paid_by, transaction_reference,
             verification_notes, verified_by, verified_at, paid_at, created_at)
            VALUES (?, ?, 'Manual', ?, ?, ?, ?, ?, ?, ?, NOW())
        ");
        $stmt->bind_param('idsississ', $planId, $amount, $status, $paidBy, $reference, $notes, $verifierId, $verifiedAt, $paidAt);

        if ($stmt->execute()) {
            $paymentId = $stmt->insert_id;
            $stmt->close();

            if ($markAsPaid) {
                $paymentService = new \Modules\Payments\PaymentService();
                $paymentService->recalculatePlanStatus($planId);

                $receiptService = new \Core\Services\ReceiptService();
                $receiptService->generateInstallmentReceipt($paymentId);

                if (function_exists('createNotification')) {
                    createNotification(
                        $paidBy,
                        'Payment Verified',
                        'A payment of ' . number_format($amount) . ' TZS has been recorded and verified for your plan.',
                        'success',
                        'modules/payments/list.php'
                    );
                }
            }

            // Log activity
            if (function_exists('logActivity')) {
                logActivity($actorId, $user['username'] ?? 'admin', 'Payment Created',
                    "Added manual payment #{$paymentId} for {$plan['full_name']} - " .
                    number_format($amount) . " Tsh (Status: {$status})");
            }

            echo json_encode([
                'success' => true,
                'message' => 'Payment added successfully',
                'payment_id' => $paymentId,
                'status' => $status
            ]);
        } else {
            echo json_encode(\Core\Helpers\ErrorHelper::logAndRespond($conn->error, 'Add Manual Payment'));
        }
        exit;
    }

    // DELETE: Remove a payment record
    if ($action === 'deletePayment') {
        $paymentId = isset($_POST['payment_id']) ? (int)$_POST['payment_id'] : 0;
        $reason = $_POST['reason'] ?? 'Deleted by admin';

        if ($paymentId <= 0) {
            echo json_encode(['success' => false, 'message' => 'Invalid payment ID']);
            exit;
        }

        // Get payment details before deletion for logging
        $stmt = $conn->prepare("
            SELECT p.*, u.full_name
            FROM installment_plan_payments p
            JOIN installment_plans ip ON p.plan_id = ip.plan_id
            JOIN users u ON ip.user_id = u.user_id
            WHERE p.payment_id = ?
        ");
        $stmt->bind_param('i', $paymentId);
        $stmt->execute();
        $payment = $stmt->get_result()->fetch_assoc();

        if (!$payment) {
            echo json_encode(['success' => false, 'message' => 'Payment not found']);
            exit;
        }

        // Don't allow deletion of already paid payments without confirmation
        if ($payment['payment_status'] === 'paid' && empty($_POST['confirm_paid_delete'])) {
            echo json_encode([
                'success' => false,
                'message' => 'This payment is marked as paid. Use confirm_paid_delete=1 to force deletion.',
                'requires_confirmation' => true
            ]);
            exit;
        }

        $stmt = $conn->prepare("DELETE FROM installment_plan_payments WHERE payment_id = ?");
        $stmt->bind_param('i', $paymentId);

        if ($stmt->execute()) {
            $stmt->close();

            $paymentService = new \Modules\Payments\PaymentService();
            $paymentService->recalculatePlanStatus((int)$payment['plan_id']);

            // Log activity
            if (function_exists('logActivity')) {
                logActivity($user['user_id'] ?? 0, $user['username'] ?? 'admin', 'Payment Deleted',
                    "Deleted payment #{$paymentId} for {$payment['full_name']} - Reason: {$reason}");
            }

            echo json_encode([
                'success' => true,
                'message' => 'Payment deleted successfully'
            ]);
        } else {
            echo json_encode(['success' => false, 'message' => 'Failed to delete payment']);
        }
        exit;
    }

    // UPDATE: Edit payment details
    if ($action === 'editPayment') {
        $paymentId = isset($_POST['payment_id']) ? (int)$_POST['payment_id'] : 0;
        $amount = isset($_POST['amount']) ? (float)$_POST['amount'] : null;
        $reference = $_POST['reference'] ?? null;
        $notes = $_POST['notes'] ?? null;
        $status = $_POST['status'] ?? null;

        if ($paymentId <= 0) {
            echo json_encode(['success' => false, 'message' => 'Invalid payment ID']);
            exit;
        }

        // Fetch existing payment before updating
        $curStmt = $conn->prepare("SELECT p.plan_id, p.amount, p.payment_status, p.receipt_number, p.selcom_order_id, p.transaction_reference, ip.user_id FROM installment_plan_payments p JOIN installment_plans ip ON p.plan_id = ip.plan_id WHERE p.payment_id = ?");
        $curStmt->bind_param('i', $paymentId);
        $curStmt->execute();
        $existingPayment = $curStmt->get_result()->fetch_assoc();
        $curStmt->close();

        if (!$existingPayment) {
            echo json_encode(['success' => false, 'message' => 'Payment not found']);
            exit;
        }

        // Build update query dynamically
        $updates = [];
        $params = [];
        $types = '';

        if ($amount !== null && $amount > 0) {
            $updates[] = 'amount = ?';
            $params[] = $amount;
            $types .= 'd';
        }
        if ($reference !== null) {
            $updates[] = 'payment_reference = ?';
            $params[] = $reference;
            $types .= 's';
        }
        if ($notes !== null && $notes !== '') {
            $updates[] = "verification_notes = CONCAT(IFNULL(verification_notes, ''), ' | Edit: ', ?)";
            $params[] = $notes;
            $types .= 's';
        }
        if ($status !== null && in_array($status, ['pending', 'paid', 'failed', 'awaiting_verification'], true)) {
            $updates[] = 'payment_status = ?';
            $params[] = $status;
            $types .= 's';

            // If marking as paid, set paid_at and verified_by; otherwise clear verification fields
            if ($status === 'paid') {
                $updates[] = 'paid_at = COALESCE(paid_at, NOW())';
                $updates[] = 'verified_by = ?';
                $params[] = (int)($user['user_id'] ?? 0);
                $types .= 'i';
                $updates[] = 'verified_at = NOW()';
            } else {
                $updates[] = 'verified_by = NULL';
                $updates[] = 'verified_at = NULL';
            }
        }

        if (empty($updates)) {
            echo json_encode(['success' => false, 'message' => 'No fields to update']);
            exit;
        }

        $sql = "UPDATE installment_plan_payments SET " . implode(', ', $updates) . " WHERE payment_id = ?";
        $params[] = $paymentId;
        $types .= 'i';

        $stmt = $conn->prepare($sql);
        $stmt->bind_param($types, ...$params);

        if ($stmt->execute()) {
            $stmt->close();

            $paymentService = new \Modules\Payments\PaymentService();
            $paymentService->recalculatePlanStatus((int)$existingPayment['plan_id']);

            if ($status === 'paid') {
                if (empty($existingPayment['receipt_number'])) {
                    $receiptService = new \Core\Services\ReceiptService();
                    $receiptService->generateInstallmentReceipt($paymentId);
                }

                $selcomOrderRef = $existingPayment['selcom_order_id'] ?: $existingPayment['transaction_reference'];
                if (!empty($selcomOrderRef)) {
                    $stUpd = $conn->prepare("UPDATE selcom_transactions SET payment_status = 'COMPLETED', processing_status = 'processed', processed_at = COALESCE(processed_at, NOW()), updated_at = NOW() WHERE order_id = ?");
                    if ($stUpd) {
                        $stUpd->bind_param('s', $selcomOrderRef);
                        $stUpd->execute();
                        $stUpd->close();
                    }
                }

                if ($existingPayment['payment_status'] !== 'paid' && function_exists('createNotification') && !empty($existingPayment['user_id'])) {
                    $finalAmt = ($amount !== null && $amount > 0) ? $amount : (float)$existingPayment['amount'];
                    createNotification(
                        (int)$existingPayment['user_id'],
                        'Payment Verified',
                        'Your installment payment of ' . number_format($finalAmt) . ' TZS has been verified.',
                        'success',
                        'modules/payments/list.php'
                    );
                }
            }

            // Log activity
            if (function_exists('logActivity')) {
                logActivity($user['user_id'] ?? 0, $user['username'] ?? 'admin', 'Payment Updated',
                    "Updated payment #{$paymentId}");
            }

            echo json_encode([
                'success' => true,
                'message' => 'Payment updated successfully'
            ]);
        } else {
            echo json_encode(['success' => false, 'message' => 'Failed to update payment']);
        }
        exit;
    }

    echo json_encode(['success' => false, 'message' => 'Unknown action']);
    
} catch (Exception $e) {
    http_response_code(500);
    echo json_encode(\Core\Helpers\ErrorHelper::logAndRespond($e, 'Verify Payment API'));
}
