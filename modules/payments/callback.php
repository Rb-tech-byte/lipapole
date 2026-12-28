<?php
/**
 * Selcom Payment Callback Handler
 * Redirect users here after USSD payment completion
 * Immediately checks status and updates payment
 */

require_once __DIR__ . '/../../core/config.php';

use Core\Middleware\AuthMiddleware;

AuthMiddleware::requireAuth();
$user = $_SESSION;

$orderId = $_GET['order_id'] ?? $_GET['reference'] ?? '';
$planId = isset($_GET['plan_id']) ? (int)$_GET['plan_id'] : 0;

if (empty($orderId)) {
    header('Location: ' . BASE_URL . 'modules/installments/');
    exit;
}

$db = \Core\Database::getInstance();
$conn = $db->getConnection();

// Get live installment payment details.
$stmt = $conn->prepare("
    SELECT ipp.payment_id AS id,
           ipp.payment_id,
           ipp.plan_id,
           ipp.amount,
           ipp.payment_status,
           ipp.transaction_reference,
           ipp.selcom_order_id,
           ip.product_name AS plan_name,
           ip.total_amount AS total_price,
           COALESCE((
               SELECT SUM(paid.amount)
               FROM installment_plan_payments paid
               WHERE paid.plan_id = ip.plan_id
                 AND paid.payment_status = 'paid'
           ), 0) AS total_paid
    FROM installment_plan_payments ipp
    JOIN installment_plans ip ON ip.plan_id = ipp.plan_id
    WHERE (ipp.transaction_reference = ? OR ipp.selcom_order_id = ?)
      AND ip.user_id = ?
      AND (? = 0 OR ipp.plan_id = ?)
    LIMIT 1
");
$userId = (int)$user['user_id'];
$stmt->bind_param('ssiii', $orderId, $orderId, $userId, $planId, $planId);
$stmt->execute();
$payment = $stmt->get_result()->fetch_assoc();
$stmt->close();

$status = 'unknown';
$verified = false;
$wasAlreadyPaid = ($payment && $payment['payment_status'] === 'paid');
$isCancelled = strtolower((string)($_GET['status'] ?? '')) === 'cancelled';
if ($payment && $planId <= 0) {
    $planId = (int)$payment['plan_id'];
}
if ($payment) {
    $status = $payment['payment_status'] === 'paid'
        ? 'paid'
        : ($payment['payment_status'] === 'failed' ? 'failed' : 'pending');
}

// If payment exists and is pending, check with Selcom
if ($payment && $payment['payment_status'] === 'pending' && !$isCancelled) {
    require_once __DIR__ . '/../../core/SelcomService.php';
    require_once __DIR__ . '/../installments/InstallmentService.php';

    $selcom = new \Core\SelcomService();
    $result = $selcom->checkTransactionStatus($orderId);
    $paymentState = $result['payment_state'] ?? ['is_success' => false, 'is_pending' => false];
    
    if ($result['success']) {
        if ($paymentState['is_success']) {
            // Payment successful - update immediately in transaction with FOR UPDATE lock
            $conn->begin_transaction();
            try {
                $lockStmt = $conn->prepare("SELECT payment_status, payment_data FROM installment_plan_payments WHERE payment_id = ? FOR UPDATE");
                $lockStmt->bind_param('i', $payment['id']);
                $lockStmt->execute();
                $locked = $lockStmt->get_result()->fetch_assoc();
                $lockStmt->close();

                if ($locked && $locked['payment_status'] !== 'paid') {
                    $existingJson = $locked['payment_data'] ? json_decode($locked['payment_data'], true) : null;
                    $baseJson = is_array($existingJson) ? $existingJson : [];
                    $baseJson['redirect_callback'] = $result;
                    $paymentData = json_encode($baseJson, JSON_UNESCAPED_SLASHES) ?: '{}';

                    $transid = $result['transid'] ?? null;
                    $reference = $result['reference'] ?? null;
                    $ref = $transid ?? $reference ?? $orderId;

                    $stmt = $conn->prepare("
                        UPDATE installment_plan_payments 
                        SET payment_status = 'paid', 
                            verified_at = COALESCE(verified_at, NOW()),
                            selcom_transid = COALESCE(?, selcom_transid),
                            selcom_reference = COALESCE(?, selcom_reference),
                            payment_reference = COALESCE(payment_reference, ?),
                            paid_at = COALESCE(paid_at, NOW()),
                            payment_data = ?
                        WHERE payment_id = ? AND payment_status != 'paid'
                    ");
                    $stmt->bind_param('ssssi', $transid, $reference, $ref, $paymentData, $payment['id']);
                    $stmt->execute();
                    $changed = $stmt->affected_rows > 0;
                    $stmt->close();

                    if ($changed) {
                        $payService = new \Modules\Payments\PaymentService();
                        $payService->recalculatePlanStatus((int)$payment['plan_id']);

                        $txUpd = $conn->prepare("UPDATE selcom_transactions SET payment_status = 'COMPLETED', processing_status = 'processed', processed_at = COALESCE(processed_at, NOW()), transid = COALESCE(?, transid), reference = COALESCE(?, reference) WHERE order_id = ?");
                        $txUpd->bind_param('sss', $transid, $reference, $orderId);
                        $txUpd->execute();
                        $txUpd->close();
                    }
                } else {
                    $changed = false;
                }

                $conn->commit();
                if (!empty($changed)) {
                    (new \Core\Services\ReceiptService($conn))->generateInstallmentReceipt((int)$payment['id']);
                    logActivity($user['user_id'], $user['username'], 'Payment Auto-Verified', "Payment #{$payment['id']} verified via callback");
                }
                $verified = true;
                $status = 'paid';
            } catch (\Throwable $e) {
                $conn->rollback();
                $status = 'error';
            }
        } elseif (!empty($paymentState['is_failed'])) {
            $failStmt = $conn->prepare("UPDATE installment_plan_payments SET payment_status = 'failed' WHERE payment_id = ? AND payment_status != 'paid'");
            $failStmt->bind_param('i', $payment['id']);
            $failStmt->execute();
            $failStmt->close();

            $txFail = $conn->prepare("UPDATE selcom_transactions SET payment_status = 'FAILED', processing_status = 'failed', processed_at = COALESCE(processed_at, NOW()) WHERE order_id = ? AND payment_status != 'COMPLETED'");
            $txFail->bind_param('s', $orderId);
            $txFail->execute();
            $txFail->close();
            $status = 'failed';
        } else {
            $status = 'pending';
        }
    }
} elseif ($payment && $payment['payment_status'] === 'paid') {
    $verified = true;
    $status = 'paid';
} elseif ($isCancelled) {
    $status = 'failed';
}

// Calculate remaining balance
$paidSoFar = $payment ? ((float)$payment['total_paid'] + ($verified && !$wasAlreadyPaid ? (float)$payment['amount'] : 0.0)) : 0.0;
$remaining = $payment ? max(0.0, (float)$payment['total_price'] - $paidSoFar) : 0.0;

$base_url = BASE_URL;
$page_title = 'Payment Status';
$current_page = 'payments';
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <?php include CORE_PATH . 'templates/head.php'; ?>
    <script src="<?php echo BASE_URL; ?>assets/vendor/sweetalert2/sweetalert2.all.min.js"></script>
    <style>
        .status-card { max-width: 500px; margin: 50px auto; padding: 30px; border-radius: 15px; text-align: center; }
        .status-paid { background: #d1fae5; border: 2px solid #10b981; }
        .status-pending { background: #fef3c7; border: 2px solid #f59e0b; }
        .status-failed, .status-error, .status-unknown { background: #fee2e2; border: 2px solid #ef4444; }
        .status-icon { font-size: 64px; margin-bottom: 20px; }
        .text-success { color: #059669; } .text-warning { color: #d97706; } .text-danger { color: #dc2626; }
    </style>
</head>
<body class="dashboard-body">
    <?php include __DIR__ . '/../system/mobile-menu.php'; ?>
    <div class="app-container">
        <?php include __DIR__ . '/../system/sidebar.php'; ?>
        <div class="main-content">
        <div class="status-card status-<?php echo $status; ?>">
            <?php if ($verified): ?>
                <i class="fas fa-check-circle status-icon text-success"></i>
                <h2 class="text-success">Payment Successful!</h2>
                <p class="lead">Your payment has been verified and processed.</p>
                
                <?php if ($payment): ?>
                <div class="mt-4 text-start">
                    <p><strong>Plan:</strong> <?php echo htmlspecialchars($payment['plan_name']); ?></p>
                    <p><strong>Amount Paid:</strong> <?php echo number_format($payment['amount']); ?> Tsh</p>
                    <p><strong>Total Paid:</strong> <?php echo number_format($paidSoFar); ?> Tsh</p>
                    <p><strong>Remaining:</strong> <?php echo number_format(max(0, $remaining)); ?> Tsh</p>
                    <p><strong>Reference:</strong> <code><?php echo htmlspecialchars($orderId); ?></code></p>
                </div>
                <?php endif; ?>
                
                <div class="mt-4">
                    <a href="<?php echo $base_url; ?>modules/installments/" class="btn btn-success btn-lg">
                        <i class="fas fa-list"></i> View My Plans
                    </a>
                </div>
                
            <?php elseif ($status === 'pending'): ?>
                <i class="fas fa-clock status-icon text-warning"></i>
                <h2 class="text-warning">Payment Pending</h2>
                <p class="lead">Your payment is being processed.</p>
                <p>If you completed the payment on your phone, please wait 1-2 minutes.</p>
                
                <div class="mt-4">
                    <button class="btn btn-primary" onclick="checkStatus()">
                        <i class="fas fa-sync"></i> Check Again
                    </button>
                    <a href="<?php echo $base_url; ?>modules/installments/" class="btn btn-outline-secondary">
                        Back to Plans
                    </a>
                </div>
                
            <?php else: ?>
                <i class="fas fa-times-circle status-icon text-danger"></i>
                <h2 class="text-danger">Payment Failed</h2>
                <p class="lead">We couldn't verify your payment.</p>
                <p>Please try again or contact support.</p>
                
                <div class="mt-4">
                    <a href="<?php echo $base_url; ?>modules/payments/make_payment.php?plan_id=<?php echo $planId; ?>" class="btn btn-warning btn-lg">
                        <i class="fas fa-redo"></i> Try Again
                    </a>
                    <a href="<?php echo $base_url; ?>modules/installments/" class="btn btn-outline-secondary">
                        Back to Plans
                    </a>
                </div>
            <?php endif; ?>
        </div>
    </div>
    </div>
    
    <script>
    function checkStatus() {
        Swal.fire({
            title: 'Checking...',
            allowOutsideClick: false,
            didOpen: () => {
                Swal.showLoading();
                window.location.reload();
            }
        });
    }
    
    // Auto-refresh if pending
    <?php if ($status === 'pending'): ?>
    setTimeout(function() {
        window.location.reload();
    }, 30000); // Refresh after 30 seconds
    <?php endif; ?>
    </script>
</body>
</html>
