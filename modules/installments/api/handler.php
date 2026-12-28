<?php
/**
 * Installments Module API Handler
 */

if (!defined('ROOT_PATH')) {
    http_response_code(403);
    exit('Direct access denied');
}

use Core\RBAC;
use Core\Middleware\OwnershipValidator;
use Core\Services\ActivityLogService;
use Core\Services\ReceiptService;
use Modules\Installments\InstallmentService;
use Modules\Payments\PaymentService;
use Core\Database;

$service = new InstallmentService();
$paymentService = new PaymentService();
$db = Database::getInstance();
$conn = $db->getConnection();

$appendEventJson = static function (?string $existing, string $key, array $event): string {
    $decoded = $existing ? json_decode($existing, true) : null;
    $base = is_array($decoded) ? $decoded : ($existing ? ['legacy_note' => substr($existing, 0, 1000)] : []);
    $base[$key] = $event;
    $json = json_encode($base, JSON_UNESCAPED_SLASHES);
    if ($json !== false && strlen($json) <= 60000) {
        return $json;
    }
    return json_encode([$key => $event], JSON_UNESCAPED_SLASHES) ?: '{}';
};

try {

switch ($action) {
    case 'list':
        $hasDiscountCols = $service->ensureDiscountColumns();
        $userId = (int)$_SESSION['user_id'];
        $sql = "SELECT p.*, COALESCE(NULLIF(p.product_name, ''), pr.product_name) AS resolved_product_name, pr.selling_price as product_price, u.full_name as customer_name, u.full_name as created_by_name 
                FROM installment_plans p 
                LEFT JOIN products pr ON p.product_id = pr.product_id
                LEFT JOIN users u ON p.user_id = u.user_id";
        
        if (!OwnershipValidator::isElevated() && !RBAC::hasPermission('view_installments')) {
            $sql .= " WHERE p.user_id = $userId";
        }
        $sql .= " ORDER BY p.plan_id DESC";
        
        $res = $conn->query($sql);
        $plans = [];
        while ($row = $res->fetch_assoc()) {
            $row['product_name'] = $row['resolved_product_name'] ?? $row['product_name'];
            unset($row['resolved_product_name']);

            // Calculate paid amount
            $stmt_pay = $conn->prepare("SELECT COALESCE(SUM(amount - COALESCE(refunded_amount, 0)), 0) FROM installment_plan_payments WHERE plan_id = ? AND payment_status = 'paid'");
            $stmt_pay->bind_param("i", $row['plan_id']);
            $stmt_pay->execute();
            $stmt_pay->bind_result($paid);
            $stmt_pay->fetch();
            $stmt_pay->close();
            
            $row['paid_total'] = round((float)($paid ?? 0), 2);
            $totalAmt = (float)$row['total_amount'];
            $row['original_amount'] = (isset($row['original_amount']) && $row['original_amount'] !== null) ? round((float)$row['original_amount'], 2) : round($totalAmt, 2);
            $row['discount_amount'] = round((float)($row['discount_amount'] ?? 0), 2);
            $row['plan_discount_amount'] = round((float)($row['plan_discount_amount'] ?? 0), 2);
            $row['discount_reason'] = $row['discount_reason'] ?? null;
            $row['remaining_amount'] = max(0.0, round($totalAmt - $row['paid_total'], 2));
            $row['progress_percent'] = $totalAmt > 0 ? min(100, max(0, (int)round(($row['paid_total'] / $totalAmt) * 100))) : 0;
            
            // Separate manual awaiting_verification from unconfirmed mobile 'pending' pushes
            $stmt_verif = $conn->prepare("SELECT COUNT(*) FROM installment_plan_payments WHERE plan_id = ? AND payment_status = 'awaiting_verification'");
            $stmt_verif->bind_param("i", $row['plan_id']);
            $stmt_verif->execute();
            $stmt_verif->bind_result($awaiting_verif_count);
            $stmt_verif->fetch();
            $stmt_verif->close();

            $stmt_mob = $conn->prepare("SELECT COUNT(*), COALESCE(SUM(amount), 0) FROM installment_plan_payments WHERE plan_id = ? AND payment_status = 'pending'");
            $stmt_mob->bind_param("i", $row['plan_id']);
            $stmt_mob->execute();
            $stmt_mob->bind_result($unconfirmed_mob_count, $unconfirmed_mob_amount);
            $stmt_mob->fetch();
            $stmt_mob->close();

            $latest_pending_order_id = null;
            if ((int)$unconfirmed_mob_count > 0) {
                $stmt_ref = $conn->prepare("SELECT COALESCE(selcom_order_id, transaction_reference) FROM installment_plan_payments WHERE plan_id = ? AND payment_status = 'pending' ORDER BY payment_id DESC LIMIT 1");
                $stmt_ref->bind_param("i", $row['plan_id']);
                $stmt_ref->execute();
                $stmt_ref->bind_result($latest_pending_order_id);
                $stmt_ref->fetch();
                $stmt_ref->close();
            }

            $row['awaiting_verification_count'] = (int)$awaiting_verif_count;
            $row['pending_payment_count'] = (int)$awaiting_verif_count;
            $row['unconfirmed_mobile_count'] = (int)$unconfirmed_mob_count;
            $row['unconfirmed_mobile_amount'] = round((float)($unconfirmed_mob_amount ?? 0), 2);
            $row['latest_pending_order_id'] = $latest_pending_order_id ?: null;

            // Get all products for this plan
            $ppSelect = $hasDiscountCols
                ? "pp.product_id, pr.product_name, pr.selling_price, pp.quantity, pp.unit_price, pp.discount_amount, pp.final_price"
                : "pp.product_id, pr.product_name, pr.selling_price, pp.quantity";
            $stmt_products = $conn->prepare("SELECT {$ppSelect}
                                            FROM installment_plan_products pp 
                                            JOIN products pr ON pr.product_id = pp.product_id 
                                            WHERE pp.plan_id = ?");
            $stmt_products->bind_param("i", $row['plan_id']);
            $stmt_products->execute();
            $products_result = $stmt_products->get_result();
            $products = [];
            while ($prod = $products_result->fetch_assoc()) {
                $products[] = $prod;
            }
            $stmt_products->close();
            
            $row['products'] = $products;
            if (empty($products) && $row['product_id']) {
                $row['products'] = [[
                    'product_id' => $row['product_id'],
                    'product_name' => $row['product_name'],
                    'selling_price' => $row['product_price'],
                    'quantity' => 1
                ]];
            }

            // Build schedule using actual initial_deposit_percent
            $depPct = (float)($row['initial_deposit_percent'] ?? 30);
            $depPctLabel = rtrim(rtrim(number_format($depPct, 2, '.', ''), '0'), '.');
            $isFullyPaid = $totalAmt > 0 && $row['paid_total'] >= ($totalAmt - 0.01);
            $row['schedule'] = [
                ['title' => "Initial Deposit ({$depPctLabel}%)", 'amount' => (float)$row['initial_deposit_amount'], 'due_date' => $row['start_date'], 'status' => $row['paid_total'] >= (float)$row['initial_deposit_amount'] - 0.01 ? 'Paid' : 'Unpaid'],
                ['title' => 'Final Clearance', 'amount' => max(0.0, round($totalAmt - (float)$row['initial_deposit_amount'], 2)), 'due_date' => $row['end_date'], 'status' => $isFullyPaid ? 'Paid' : 'Unpaid']
            ];
            $plans[] = $row;
        }
        echo json_encode(['success' => true, 'data' => $plans, 'currency' => getCurrency()]);
        break;

    case 'create':
        RBAC::requirePermission('apply_installments');
        
        $productIds = [];
        if (isset($_POST['product_ids']) && is_array($_POST['product_ids'])) {
            $productIds = array_map('intval', $_POST['product_ids']);
        } elseif (isset($_POST['product_id'])) {
            $productIds = [(int)$_POST['product_id']];
        }
        
        if (empty($productIds)) {
            echo json_encode(['success' => false, 'message' => 'Please select at least one product']);
            exit;
        }
        
        if (OwnershipValidator::isElevated() && isset($_POST['user_id']) && trim((string)$_POST['user_id']) !== '') {
            $rawUserId = trim((string)$_POST['user_id']);
            if (!ctype_digit($rawUserId) || (int)$rawUserId <= 0) {
                echo json_encode(['success' => false, 'message' => 'Please select a valid user account']);
                exit;
            }
            $targetUserId = (int)$rawUserId;
        } else {
            $targetUserId = (int)$_SESSION['user_id'];
        }
        
        $data = [
            'user_id' => $targetUserId,
            'product_ids' => $productIds,
            'method' => $_POST['deposit_method'] ?? 'Offline Cash',
            'created_by' => (int)$_SESSION['user_id'],
            'deposit_phone' => $_POST['deposit_phone'] ?? ''
        ];

        $canApplyDiscount = OwnershipValidator::isAdmin() || RBAC::hasPermission('view_dashboard_admin');
        if ($canApplyDiscount) {
            $rawPlanDiscount = trim((string)($_POST['plan_discount'] ?? ''));
            if ($rawPlanDiscount !== '') {
                if (!is_numeric($rawPlanDiscount)) {
                    echo json_encode(['success' => false, 'message' => 'Plan discount must be a valid number']);
                    exit;
                }
                $data['plan_discount'] = (float)$rawPlanDiscount;
            }

            if (isset($_POST['product_discounts']) && is_array($_POST['product_discounts'])) {
                $cleanProductDiscounts = [];
                foreach ($_POST['product_discounts'] as $pidKey => $rawVal) {
                    $pidInt = (int)$pidKey;
                    $valStr = trim((string)$rawVal);
                    if ($pidInt <= 0 || $valStr === '') {
                        continue;
                    }
                    if (!is_numeric($valStr)) {
                        echo json_encode(['success' => false, 'message' => 'Product discount must be a valid number']);
                        exit;
                    }
                    $cleanProductDiscounts[$pidInt] = (float)$valStr;
                }
                $data['product_discounts'] = $cleanProductDiscounts;
            }

            $data['discount_reason'] = trim((string)($_POST['discount_reason'] ?? ''));
        }
        
        if (!OwnershipValidator::isElevated() && $data['user_id'] !== (int)$_SESSION['user_id']) {
            echo json_encode(['success' => false, 'message' => 'Unauthorized data access']);
            exit;
        }

        if (!$service->isEligible($data['user_id']) && !OwnershipValidator::isElevated()) {
            echo json_encode([
                'success' => false,
                'message' => 'You have reached the maximum limit of ' . InstallmentService::MAX_ACTIVE_PLANS . ' active installment plans. Please complete or settle one before starting a new plan.'
            ]);
            exit;
        }

        $result = $service->createPlan($data);
        echo json_encode($result);
        break;

    case 'cancel':
        $planId = (int)($_POST['plan_id'] ?? 0);
        OwnershipValidator::ownsPlanOrFail($planId);
        $reason = $_POST['reason'] ?? '';
        $cancelledBy = (int)$_SESSION['user_id'];
        $result = $service->cancelPlan($planId, $reason, $cancelledBy);
        echo json_encode($result);
        break;

    case 'delete':
        RBAC::requirePermission('view_dashboard_admin');
        $planId = (int)($_POST['plan_id'] ?? 0);
        if ($planId <= 0) {
            echo json_encode(['success' => false, 'message' => 'Invalid plan ID']);
            break;
        }
        $conn->begin_transaction();
        try {
            $chk = $conn->prepare("SELECT COUNT(*) AS paid_cnt FROM installment_plan_payments WHERE plan_id = ? AND payment_status = 'paid'");
            $chk->bind_param("i", $planId);
            $chk->execute();
            $paidCnt = (int)($chk->get_result()->fetch_assoc()['paid_cnt'] ?? 0);
            $chk->close();
            if ($paidCnt > 0) {
                $conn->rollback();
                echo json_encode(['success' => false, 'message' => 'Cannot delete a plan that has verified payments. Cancel the plan instead.']);
                break;
            }

            $delProd = $conn->prepare("DELETE FROM installment_plan_products WHERE plan_id = ?");
            $delProd->bind_param("i", $planId);
            $delProd->execute();
            $delProd->close();

            $delPay = $conn->prepare("DELETE FROM installment_plan_payments WHERE plan_id = ?");
            $delPay->bind_param("i", $planId);
            $delPay->execute();
            $delPay->close();

            $delPlan = $conn->prepare("DELETE FROM installment_plans WHERE plan_id = ?");
            $delPlan->bind_param("i", $planId);
            $success = $delPlan->execute();
            $delPlan->close();

            $conn->commit();
            ActivityLogService::logActivity((int)$_SESSION['user_id'], $_SESSION['username'] ?? 'admin', 'Installment Deleted', "Deleted plan #$planId");
            echo json_encode(['success' => $success]);
        } catch (\Throwable $e) {
            $conn->rollback();
            error_log('Delete plan error: ' . $e->getMessage());
            echo json_encode(['success' => false, 'message' => 'Failed to delete plan']);
        }
        break;

    case 'updateStatus':
        RBAC::requirePermission('view_dashboard_admin');
        $planId = (int)($_POST['plan_id'] ?? 0);
        $status = $_POST['plan_status'] ?? '';
        $validStatuses = ['pending', 'active', 'near_expiry', 'expired', 'completed', 'canceled'];
        if ($planId <= 0 || !in_array($status, $validStatuses, true)) {
            echo json_encode(['success' => false, 'message' => 'Invalid status value or plan ID']);
            break;
        }
        $stmt = $conn->prepare("UPDATE installment_plans SET plan_status = ?, updated_at = NOW() WHERE plan_id = ?");
        $stmt->bind_param("si", $status, $planId);
        $success = $stmt->execute();
        $error = $stmt->error;
        $stmt->close();
        
        if ($success && $status === 'active') {
            $ts = $conn->prepare("UPDATE installment_plans SET activated_at = COALESCE(activated_at, NOW()) WHERE plan_id = ?");
            $ts->bind_param("i", $planId);
            $ts->execute();
            $ts->close();
        } elseif ($success && $status === 'completed') {
            $ts = $conn->prepare("UPDATE installment_plans SET completed_at = COALESCE(completed_at, NOW()) WHERE plan_id = ?");
            $ts->bind_param("i", $planId);
            $ts->execute();
            $ts->close();
        } elseif ($success && $status === 'canceled') {
            $ts = $conn->prepare("UPDATE installment_plans SET cancelled_at = COALESCE(cancelled_at, NOW()) WHERE plan_id = ?");
            $ts->bind_param("i", $planId);
            $ts->execute();
            $ts->close();
        } elseif ($success && $status === 'expired') {
            $ts = $conn->prepare("UPDATE installment_plans SET expired_at = COALESCE(expired_at, NOW()) WHERE plan_id = ?");
            $ts->bind_param("i", $planId);
            $ts->execute();
            $ts->close();
        }
        
        echo json_encode(['success' => $success, 'message' => $success ? "Status updated to {$status}" : "Update failed"]);
        break;

    case 'updateDetails':
        RBAC::requirePermission('view_dashboard_admin');
        $planId = (int)($_POST['plan_id'] ?? 0);
        $result = $service->updatePlanDetails($planId, $_POST);
        echo json_encode($result);
        break;

    case 'updateAllStatuses':
        RBAC::requirePermission('view_dashboard_admin');
        $result = $service->updateStatuses();
        echo json_encode(['success' => true, 'data' => $result]);
        break;

    case 'makePayment':
        $planId = (int)($_POST['plan_id'] ?? 0);
        $amount = round((float)($_POST['amount'] ?? 0), 2);
        if ($planId <= 0 || $amount <= 0) {
            echo json_encode(['success' => false, 'message' => 'Valid plan ID and positive payment amount are required']);
            break;
        }
        OwnershipValidator::ownsPlanOrFail($planId);

        $conn->begin_transaction();
        try {
            $plan_stmt = $conn->prepare("
                SELECT p.total_amount, p.initial_deposit_amount, p.plan_status,
                       (SELECT COALESCE(SUM(pay.amount - COALESCE(pay.refunded_amount, 0)), 0) FROM installment_plan_payments pay WHERE pay.plan_id = ? AND pay.payment_status = 'paid') as paid_amount
                FROM installment_plans p
                WHERE p.plan_id = ? FOR UPDATE
            ");
            $plan_stmt->bind_param("ii", $planId, $planId);
            $plan_stmt->execute();
            $plan_res = $plan_stmt->get_result()->fetch_assoc();
            $plan_stmt->close();

            if (!$plan_res) {
                $conn->rollback();
                echo json_encode(['success' => false, 'message' => 'Installment plan not found']);
                break;
            }
            if (in_array($plan_res['plan_status'], ['canceled', 'completed'], true)) {
                $conn->rollback();
                echo json_encode(['success' => false, 'message' => 'Cannot accept payments for a ' . $plan_res['plan_status'] . ' plan']);
                break;
            }

            $total_amount = (float)$plan_res['total_amount'];
            $paid_amount = (float)$plan_res['paid_amount'];
            $plan_remaining = max(0.0, round($total_amount - $paid_amount, 2));

            if ($plan_remaining <= 0) {
                $conn->rollback();
                echo json_encode(['success' => false, 'message' => 'This installment plan is already 100% paid! No more payments are allowed.']);
                break;
            }

            if ($amount > $plan_remaining + 0.01) {
                $conn->rollback();
                echo json_encode([
                    'success' => false,
                    'message' => 'The payment amount exceeds the remaining plan balance. The maximum allowed payment is ' . number_format($plan_remaining, 0) . ' TSH.'
                ]);
                break;
            }

            $depositShortfall = max(0.0, round((float)$plan_res['initial_deposit_amount'] - $paid_amount, 2));
            if ($plan_res['plan_status'] === 'pending' && $depositShortfall > 0 && !OwnershipValidator::isElevated() && $amount < ($depositShortfall - 0.01)) {
                $conn->rollback();
                echo json_encode([
                    'success' => false,
                    'message' => 'Minimum initial deposit payment required is ' . number_format($depositShortfall, 0) . ' TSH.'
                ]);
                break;
            }

            $isDeposit = ($plan_res['plan_status'] === 'pending' && $depositShortfall > 0) ? 1 : 0;
            $method = trim((string)($_POST['payment_method'] ?? 'Offline Cash'));
            $userId = (int)$_SESSION['user_id'];
            $phone = $_POST['phone'] ?? '';
            $isSelcom = ($method === 'Selcom');
            
            if (!$isSelcom) {
                $stmt = $conn->prepare("INSERT INTO installment_plan_payments (plan_id, amount, payment_method, payment_status, paid_by, is_deposit) VALUES (?, ?, ?, 'awaiting_verification', ?, ?)");
                $stmt->bind_param("idsii", $planId, $amount, $method, $userId, $isDeposit);
                $success = $stmt->execute();
                $paymentId = $conn->insert_id;
                $stmt->close();
                $conn->commit();
                echo json_encode(['success' => $success, 'message' => $success ? 'Payment recorded and awaiting admin verification.' : 'Failed to record payment.', 'payment_id' => $paymentId]);
                break;
            }

            $selcom = new \Core\SelcomService();
            if (!$selcom->isConfigured()) {
                $conn->rollback();
                $missing = implode(', ', $selcom->getMissingConfigFields());
                echo json_encode(['success' => false, 'message' => 'Mobile money payment is not configured. Missing: ' . $missing . '. Please use Cash payment method or contact support.']);
                break;
            }
            
            $userStmt = $conn->prepare("SELECT user_id, email, full_name, phone FROM users WHERE user_id = ?");
            $userStmt->bind_param("i", $userId);
            $userStmt->execute();
            $user = $userStmt->get_result()->fetch_assoc();
            $userStmt->close();
            
            if (!$user) {
                $conn->rollback();
                echo json_encode(['success' => false, 'message' => 'User not found']);
                break;
            }
            
            $paymentPhone = !empty($phone) ? $phone : ($user['phone'] ?? '');
            $normalizedPhone = $selcom->normalizePhone($paymentPhone);
            
            if (empty($normalizedPhone) || !preg_match('/^255[67]\d{8}$/', $normalizedPhone)) {
                $conn->rollback();
                echo json_encode(['success' => false, 'message' => 'Invalid mobile number. Use 07XXXXXXXX or 2557XXXXXXXX format.']);
                break;
            }
            
            $stmt = $conn->prepare("INSERT INTO installment_plan_payments (plan_id, amount, payment_method, payment_status, paid_by, is_deposit) VALUES (?, ?, ?, 'pending', ?, ?)");
            $stmt->bind_param("idsii", $planId, $amount, $method, $userId, $isDeposit);
            $stmt->execute();
            $paymentId = $conn->insert_id;
            $stmt->close();
            $conn->commit();
        } catch (\Throwable $e) {
            $conn->rollback();
            throw $e;
        }
        
        // Create Selcom order outside DB row lock
        $orderRef = 'INST-PAY-' . $planId . '-' . $paymentId . '-' . time();
        $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
        $host = $_SERVER['HTTP_HOST'] ?? 'localhost';
        $absoluteBase = rtrim($scheme . '://' . $host . BASE_URL, '/') . '/';
        $redirectUrl = $absoluteBase . 'modules/payments/callback.php?order_id=' . urlencode($orderRef) . '&plan_id=' . $planId;
        $webhookUrl = $absoluteBase . 'webhook/selcom.php';
        $cancelUrl = $absoluteBase . 'modules/payments/callback.php?order_id=' . urlencode($orderRef) . '&plan_id=' . $planId . '&status=cancelled';
        
        $create = $selcom->createOrderMinimal([
            'vendor' => $selcom->getVendor(),
            'order_id' => $orderRef,
            'buyer_email' => $user['email'] ?? 'customer@example.com',
            'buyer_name' => $user['full_name'] ?? 'Customer',
            'buyer_phone' => $normalizedPhone,
            'amount' => number_format($amount, 2, '.', ''),
            'currency' => 'TZS',
            'no_of_items' => 1,
            'redirect_url' => $redirectUrl,
            'cancel_url' => $cancelUrl,
            'webhook' => $webhookUrl
        ]);
        
        if (!$create['success']) {
            $fStmt = $conn->prepare("UPDATE installment_plan_payments SET payment_status = 'failed' WHERE payment_id = ?");
            $fStmt->bind_param("i", $paymentId);
            $fStmt->execute();
            $fStmt->close();
            
            $msg = (string)($create['message'] ?? 'Mobile Pay order creation failed');
            if (stripos($msg, 'request failed') !== false && isset($create['http'])) {
                $msg .= ' (HTTP ' . (int)$create['http'] . ')';
            }
            if (stripos($msg, 'request failed') !== false && isset($create['raw'])) {
                if (is_array($create['raw'])) {
                    $rawHint = $create['raw']['message'] ?? ($create['raw']['detail'] ?? ($create['raw']['result'] ?? ''));
                    if ($rawHint !== '') {
                        $msg .= ': ' . $rawHint;
                    }
                } else {
                    $msg .= ': ' . (string)$create['raw'];
                }
            }
            $msg = str_ireplace('Selcom', 'Mobile Pay', $msg);
            echo json_encode(['success' => false, 'message' => $msg]);
            break;
        }
        
        $wallet = $selcom->walletPayment([
            'transid' => $orderRef,
            'order_id' => $orderRef,
            'msisdn' => $normalizedPhone
        ]);
        
        if (!$wallet['success']) {
            $failData = json_encode(['create' => $create['data'] ?? null, 'wallet_error' => $wallet]);
            $failStmt = $conn->prepare("UPDATE installment_plan_payments SET payment_status = 'failed', transaction_reference = ?, selcom_order_id = ?, payment_data = ? WHERE payment_id = ?");
            $failStmt->bind_param("sssi", $orderRef, $orderRef, $failData, $paymentId);
            $failStmt->execute();
            $failStmt->close();

            $msg = (string)($wallet['message'] ?? 'Mobile Pay wallet push failed');
            $msg = str_ireplace('Selcom', 'Mobile Pay', $msg);
            echo json_encode(['success' => false, 'message' => $msg, 'payment_id' => $paymentId, 'order_id' => $orderRef]);
            break;
        }
        
        $walletData = is_array($wallet['data'] ?? null) ? $wallet['data'] : [];
        $statusInfo = $selcom->parseGatewayStatus($walletData, 'wallet_push');
        $paymentData = json_encode(['create' => $create['data'], 'wallet' => $walletData, 'status' => $statusInfo]);

        if ($statusInfo['is_failed'] || !$statusInfo['is_pending']) {
            $upd = $conn->prepare("UPDATE installment_plan_payments SET payment_status = 'failed', transaction_reference = ?, selcom_order_id = ?, payment_data = ? WHERE payment_id = ?");
            $upd->bind_param("sssi", $orderRef, $orderRef, $paymentData, $paymentId);
            $upd->execute();
            $upd->close();

            $gatewayMessage = trim((string)($walletData['message'] ?? ''));
            if ($gatewayMessage === '') {
                $gatewayMessage = 'Mobile Pay wallet push failed. Please try again.';
            } else {
                $gatewayMessage = str_ireplace('Selcom', 'Mobile Pay', $gatewayMessage);
            }

            echo json_encode([
                'success' => false,
                'message' => $gatewayMessage,
                'payment_id' => $paymentId,
                'order_id' => $orderRef,
                'payment_state' => $statusInfo
            ]);
            break;
        }

        $upd = $conn->prepare("UPDATE installment_plan_payments SET transaction_reference = ?, selcom_order_id = ?, payment_data = ? WHERE payment_id = ?");
        $upd->bind_param("sssi", $orderRef, $orderRef, $paymentData, $paymentId);
        $upd->execute();
        $upd->close();

        $txStmt = $conn->prepare(
            "INSERT INTO selcom_transactions
             (order_id, flow_type, amount, payment_status, processing_status, phone, related_plan_id, created_at)
             VALUES (?, 'installment', ?, 'PENDING', 'received', ?, ?, NOW())
             ON DUPLICATE KEY UPDATE
                 payment_status = IF(payment_status = 'COMPLETED', payment_status, 'PENDING'),
                 phone = COALESCE(VALUES(phone), phone),
                 updated_at = NOW()"
        );
        $txStmt->bind_param("sdsi", $orderRef, $amount, $normalizedPhone, $planId);
        $txStmt->execute();
        $txStmt->close();
        
        echo json_encode([
            'success' => true,
            'message' => 'Payment initiated. Please check your phone for the PIN prompt.',
            'payment_id' => $paymentId,
            'order_id' => $orderRef,
            'is_selcom' => true,
            'payment_state' => $statusInfo,
            'create' => $create['data'],
            'wallet' => $walletData
        ]);
        break;

    case 'getPayments':
        $planId = (int)($_GET['plan_id'] ?? 0);
        OwnershipValidator::ownsPlanOrFail($planId);
        $rows = [];
        $pStmt = $conn->prepare("SELECT p.*, u.full_name as paid_by_name FROM installment_plan_payments p LEFT JOIN users u ON p.paid_by = u.user_id WHERE p.plan_id = ? ORDER BY p.created_at DESC");
        $pStmt->bind_param("i", $planId);
        $pStmt->execute();
        $res = $pStmt->get_result();
        while ($r = $res->fetch_assoc()) { $rows[] = $r; }
        $pStmt->close();
        echo json_encode(['success' => true, 'data' => $rows]);
        break;

    case 'verifyPayment':
        RBAC::requirePermission('view_dashboard_admin');
        $paymentId = (int)($_POST['payment_id'] ?? 0);
        $statusInput = trim((string)($_POST['status'] ?? ''));
        
        $statusMap = ['completed' => 'paid', 'rejected' => 'failed', 'paid' => 'paid', 'failed' => 'failed'];
        if (!isset($statusMap[$statusInput])) {
            echo json_encode(['success' => false, 'message' => 'Invalid verification status']);
            break;
        }
        $dbStatus = $statusMap[$statusInput];
        
        $conn->begin_transaction();
        try {
            $checkStmt = $conn->prepare("SELECT ipp.payment_status, ipp.plan_id, ip.plan_status FROM installment_plan_payments ipp JOIN installment_plans ip ON ip.plan_id = ipp.plan_id WHERE ipp.payment_id = ? FOR UPDATE");
            $checkStmt->bind_param("i", $paymentId);
            $checkStmt->execute();
            $payment = $checkStmt->get_result()->fetch_assoc();
            $checkStmt->close();
            
            if (!$payment) {
                $conn->rollback();
                echo json_encode(['success' => false, 'message' => 'Payment not found']);
                break;
            }
            if ($payment['plan_status'] === 'canceled' && $dbStatus === 'paid') {
                $conn->rollback();
                echo json_encode(['success' => false, 'message' => 'Cannot verify payment for a canceled plan']);
                break;
            }
            
            $verifiableStatuses = ['pending', 'awaiting_verification', ''];
            if (!in_array($payment['payment_status'], $verifiableStatuses, true)) {
                $conn->rollback();
                echo json_encode(['success' => false, 'message' => 'Payment already ' . $payment['payment_status']]);
                break;
            }
            
            $verifierId = (int)$_SESSION['user_id'];
            $stmt = $conn->prepare("UPDATE installment_plan_payments SET payment_status = ?, verified_at = NOW(), verified_by = ? WHERE payment_id = ?");
            $stmt->bind_param("sii", $dbStatus, $verifierId, $paymentId);
            $success = $stmt->execute();
            $stmt->close();
            
            $planId = (int)$payment['plan_id'];
            if ($success && $dbStatus === 'paid') {
                $paymentService->recalculatePlanStatus($planId);
            }
            $conn->commit();
        } catch (\Throwable $e) {
            $conn->rollback();
            throw $e;
        }

        if ($dbStatus === 'paid') {
            (new ReceiptService($conn))->generateInstallmentReceipt($paymentId);
        }
        ActivityLogService::logActivity(
            (int)$_SESSION['user_id'],
            $_SESSION['username'] ?? 'admin',
            $dbStatus === 'paid' ? 'Payment Verified' : 'Payment Rejected',
            "Payment #$paymentId for plan #$planId marked as $dbStatus"
        );
        
        echo json_encode(['success' => true, 'message' => 'Payment ' . $statusInput . ' successfully']);
        break;

    case 'deletePayment':
        RBAC::requirePermission('view_dashboard_admin');
        $paymentId = (int)($_POST['payment_id'] ?? 0);
        
        $checkStmt = $conn->prepare("SELECT plan_id, amount, payment_status FROM installment_plan_payments WHERE payment_id = ?");
        $checkStmt->bind_param("i", $paymentId);
        $checkStmt->execute();
        $payment = $checkStmt->get_result()->fetch_assoc();
        $checkStmt->close();
        
        if (!$payment) {
            echo json_encode(['success' => false, 'message' => 'Payment not found']);
            break;
        }
        
        if ($payment['payment_status'] === 'paid') {
            echo json_encode(['success' => false, 'message' => 'Cannot delete verified payments. Use refund process instead.']);
            break;
        }
        
        $stmt = $conn->prepare("DELETE FROM installment_plan_payments WHERE payment_id = ?");
        $stmt->bind_param("i", $paymentId);
        $success = $stmt->execute();
        $stmt->close();
        
        if ($success) {
            ActivityLogService::logActivity(
                (int)$_SESSION['user_id'],
                $_SESSION['username'] ?? 'admin',
                'Payment Deleted',
                "Deleted payment #$paymentId (Plan #{$payment['plan_id']}, Amount: {$payment['amount']})"
            );
        }
        
        echo json_encode(['success' => $success, 'message' => $success ? 'Payment deleted' : 'Failed to delete']);
        break;

    case 'listUsers':
        RBAC::requirePermission('view_dashboard_admin');
        $rows = [];
        $res = $conn->query("SELECT user_id, full_name, username FROM users WHERE is_active = 1 ORDER BY full_name ASC");
        while ($r = $res->fetch_assoc()) { $rows[] = $r; }
        echo json_encode(['success' => true, 'data' => $rows]);
        break;

    case 'recheckPayment':
        $orderId = trim((string)($_POST['order_id'] ?? ''));
        if ($orderId === '') {
            echo json_encode(['success' => false, 'message' => 'Invalid recheck request']);
            break;
        }

        // Look up the authoritative payment and plan from DB first (never trust client-supplied plan_id)
        $paymentStmt = $conn->prepare(
            "SELECT ipp.payment_id, ipp.plan_id, ipp.payment_status, ipp.payment_data, ip.user_id, ip.plan_status
             FROM installment_plan_payments ipp
             JOIN installment_plans ip ON ip.plan_id = ipp.plan_id
             WHERE ipp.transaction_reference = ? OR ipp.selcom_order_id = ?
             LIMIT 1"
        );
        $paymentStmt->bind_param("ss", $orderId, $orderId);
        $paymentStmt->execute();
        $payment = $paymentStmt->get_result()->fetch_assoc();
        $paymentStmt->close();

        if (!$payment) {
            echo json_encode(['success' => false, 'message' => 'Payment record not found']);
            break;
        }
        if (!OwnershipValidator::isElevated() && (int)$payment['user_id'] !== (int)$_SESSION['user_id']) {
            echo json_encode(['success' => false, 'message' => 'Forbidden']);
            break;
        }
        $planId = (int)$payment['plan_id'];

        if ($payment['payment_status'] === 'paid') {
            echo json_encode([
                'success' => true,
                'already_paid' => true,
                'local_status' => 'paid',
                'payment_state' => [
                    'is_success' => true,
                    'is_pending' => false,
                    'is_failed' => false,
                    'payment_status' => 'COMPLETED'
                ]
            ]);
            break;
        }
        
        $selcom = new \Core\SelcomService();
        if (!$selcom->isConfigured()) {
            echo json_encode(['success' => false, 'message' => 'Selcom not configured']);
            break;
        }
        
        $status = $selcom->checkTransactionStatus($orderId);
        if (!$status['success']) {
            echo json_encode(['success' => false, 'message' => 'Could not check payment status']);
            break;
        }
        
        $statusData = is_array($status['data'] ?? null) ? $status['data'] : [];
        $statusInfo = $status['payment_state'] ?? $selcom->parseGatewayStatus($statusData, 'order_status');
        $localStatus = $payment['payment_status'];
        
        if ($statusInfo['is_success']) {
            $paymentId = (int)$payment['payment_id'];
            $transid = $status['transid'] ?? null;
            $reference = $status['reference'] ?? null;
            $updatedJson = $appendEventJson($payment['payment_data'] ?? null, 'order_status', $statusData);

            $conn->begin_transaction();
            try {
                $updPay = $conn->prepare(
                    "UPDATE installment_plan_payments
                     SET payment_status = 'paid',
                         verified_at = COALESCE(verified_at, NOW()),
                         selcom_transid = COALESCE(?, selcom_transid),
                         selcom_reference = COALESCE(?, selcom_reference),
                         payment_data = ?
                     WHERE payment_id = ? AND payment_status != 'paid'"
                );
                $updPay->bind_param("sssi", $transid, $reference, $updatedJson, $paymentId);
                $updPay->execute();
                $changed = $updPay->affected_rows > 0;
                $updPay->close();

                if ($changed) {
                    $paymentService->recalculatePlanStatus($planId);
                }

                $txUpd = $conn->prepare("UPDATE selcom_transactions SET payment_status = 'COMPLETED', processing_status = 'processed', processed_at = COALESCE(processed_at, NOW()), transid = COALESCE(?, transid), reference = COALESCE(?, reference) WHERE order_id = ?");
                $txUpd->bind_param("sss", $transid, $reference, $orderId);
                $txUpd->execute();
                $txUpd->close();
                $conn->commit();
                $localStatus = 'paid';

                if ($changed) {
                    (new ReceiptService($conn))->generateInstallmentReceipt($paymentId);
                }
            } catch (\Throwable $e) {
                $conn->rollback();
                throw $e;
            }
        } elseif ($statusInfo['is_failed']) {
            $updatedJson = $appendEventJson($payment['payment_data'] ?? null, 'order_status_failed', $statusData);
            $updFail = $conn->prepare(
                "UPDATE installment_plan_payments
                 SET payment_status = 'failed',
                     payment_data = ?
                 WHERE payment_id = ? AND payment_status != 'paid'"
            );
            $updFail->bind_param("si", $updatedJson, $payment['payment_id']);
            $updFail->execute();
            $updFail->close();

            $txFail = $conn->prepare("UPDATE selcom_transactions SET payment_status = 'FAILED', processing_status = 'failed', processed_at = COALESCE(processed_at, NOW()) WHERE order_id = ? AND payment_status != 'COMPLETED'");
            $txFail->bind_param("s", $orderId);
            $txFail->execute();
            $txFail->close();
            $localStatus = 'failed';
        }
        
        echo json_encode([
            'success' => true,
            'local_status' => $localStatus,
            'payment_state' => $statusInfo,
            'status_data' => $statusData
        ]);
        break;

    case 'cancelPendingPayment':
        $orderId = trim((string)($_POST['order_id'] ?? ''));
        if ($orderId === '') {
            echo json_encode(['success' => false, 'message' => 'Missing payment order reference']);
            break;
        }

        $paymentStmt = $conn->prepare(
            "SELECT ipp.payment_id, ipp.plan_id, ipp.payment_status, ipp.payment_data, ip.user_id
             FROM installment_plan_payments ipp
             JOIN installment_plans ip ON ip.plan_id = ipp.plan_id
             WHERE ipp.transaction_reference = ? OR ipp.selcom_order_id = ?
             LIMIT 1"
        );
        $paymentStmt->bind_param("ss", $orderId, $orderId);
        $paymentStmt->execute();
        $payment = $paymentStmt->get_result()->fetch_assoc();
        $paymentStmt->close();

        if (!$payment) {
            echo json_encode(['success' => false, 'message' => 'Payment record not found']);
            break;
        }
        if (!OwnershipValidator::isElevated() && (int)$payment['user_id'] !== (int)$_SESSION['user_id']) {
            echo json_encode(['success' => false, 'message' => 'Forbidden']);
            break;
        }

        if ($payment['payment_status'] === 'paid') {
            echo json_encode(['success' => true, 'already_paid' => true, 'message' => 'This payment was already confirmed as paid.']);
            break;
        }

        $planId = (int)$payment['plan_id'];
        $paymentId = (int)$payment['payment_id'];
        $selcom = new \Core\SelcomService();

        // Check Selcom before cancelling so confirmed payments are never discarded
        if ($payment['payment_status'] === 'pending' && $selcom->isConfigured()) {
            $status = $selcom->checkTransactionStatus($orderId);
            if (!empty($status['success'])) {
                $statusData = is_array($status['data'] ?? null) ? $status['data'] : [];
                $statusInfo = $status['payment_state'] ?? $selcom->parseGatewayStatus($statusData, 'order_status');
                if (!empty($statusInfo['is_success'])) {
                    $transid = $status['transid'] ?? null;
                    $reference = $status['reference'] ?? null;
                    $updatedJson = $appendEventJson($payment['payment_data'] ?? null, 'order_status_before_cancel', $statusData);
                    $conn->begin_transaction();
                    try {
                        $updPay = $conn->prepare(
                            "UPDATE installment_plan_payments
                             SET payment_status = 'paid',
                                 verified_at = COALESCE(verified_at, NOW()),
                                 selcom_transid = COALESCE(?, selcom_transid),
                                 selcom_reference = COALESCE(?, selcom_reference),
                                 payment_data = ?
                             WHERE payment_id = ? AND payment_status != 'paid'"
                        );
                        $updPay->bind_param("sssi", $transid, $reference, $updatedJson, $paymentId);
                        $updPay->execute();
                        $changed = $updPay->affected_rows > 0;
                        $updPay->close();
                        if ($changed) {
                            $paymentService->recalculatePlanStatus($planId);
                        }
                        $txUpd = $conn->prepare("UPDATE selcom_transactions SET payment_status = 'COMPLETED', processing_status = 'processed', processed_at = COALESCE(processed_at, NOW()), transid = COALESCE(?, transid), reference = COALESCE(?, reference) WHERE order_id = ?");
                        $txUpd->bind_param("sss", $transid, $reference, $orderId);
                        $txUpd->execute();
                        $txUpd->close();
                        $conn->commit();
                        if ($changed) {
                            (new ReceiptService($conn))->generateInstallmentReceipt($paymentId);
                        }
                    } catch (\Throwable $e) {
                        $conn->rollback();
                        throw $e;
                    }
                    echo json_encode([
                        'success' => true,
                        'already_paid' => true,
                        'payment_state' => $statusInfo,
                        'message' => 'Payment was actually confirmed by the network and has been applied.'
                    ]);
                    break;
                }
            }
        }

        $cancelNote = 'Cancelled / not completed on mobile';
        $updatedJson = $appendEventJson($payment['payment_data'] ?? null, 'manual_cancel', ['cancelled_at' => date('c'), 'by_user_id' => (int)$_SESSION['user_id']]);
        $updFail = $conn->prepare(
            "UPDATE installment_plan_payments
             SET payment_status = 'failed',
                 notes = COALESCE(NULLIF(notes, ''), ?),
                 payment_data = ?
             WHERE payment_id = ? AND payment_status = 'pending'"
        );
        $updFail->bind_param("ssi", $cancelNote, $updatedJson, $paymentId);
        $updFail->execute();
        $updFail->close();

        $txFail = $conn->prepare("UPDATE selcom_transactions SET payment_status = 'CANCELLED', processing_status = 'failed', processed_at = COALESCE(processed_at, NOW()) WHERE order_id = ? AND payment_status != 'COMPLETED'");
        $txFail->bind_param("s", $orderId);
        $txFail->execute();
        $txFail->close();

        if ($selcom->isConfigured()) {
            try {
                $selcom->cancelOrder(['order_id' => $orderId]);
            } catch (\Throwable $ignored) {
            }
        }

        echo json_encode([
            'success' => true,
            'cancelled' => true,
            'message' => 'Unpaid payment attempt cancelled. No amount was added to your balance.'
        ]);
        break;
    
    case 'selcomCallback':
        // Authenticated manual sync / callback endpoint: ALWAYS verifies server-side with Selcom API before either paid or failed
        $orderRef = trim((string)($_POST['order_id'] ?? $_POST['transid'] ?? ''));
        if ($orderRef === '') {
            echo json_encode(['success' => false, 'message' => 'Missing order reference']);
            break;
        }
        
        $findStmt = $conn->prepare(
            "SELECT ipp.payment_id, ipp.plan_id, ipp.payment_status, ipp.payment_data, ip.user_id
             FROM installment_plan_payments ipp
             JOIN installment_plans ip ON ip.plan_id = ipp.plan_id
             WHERE ipp.transaction_reference = ? OR ipp.selcom_order_id = ?
             LIMIT 1"
        );
        $findStmt->bind_param("ss", $orderRef, $orderRef);
        $findStmt->execute();
        $payment = $findStmt->get_result()->fetch_assoc();
        $findStmt->close();
        
        if (!$payment) {
            echo json_encode(['success' => false, 'message' => 'Payment not found for reference']);
            break;
        }
        if (!OwnershipValidator::isElevated() && (int)$payment['user_id'] !== (int)$_SESSION['user_id']) {
            echo json_encode(['success' => false, 'message' => 'Forbidden']);
            break;
        }
        if ($payment['payment_status'] === 'paid') {
            echo json_encode(['success' => true, 'message' => 'Payment already verified']);
            break;
        }
        
        $paymentId = (int)$payment['payment_id'];
        $planId = (int)$payment['plan_id'];
        
        $selcom = new \Core\SelcomService();
        if (!$selcom->isConfigured()) {
            echo json_encode(['success' => true, 'message' => 'Payment verification pending']);
            break;
        }

        // Verify strictly with Selcom /order-status regardless of client-supplied status
        $verifyRes = $selcom->checkTransactionStatus($orderRef);
        if (!$verifyRes['success']) {
            echo json_encode(['success' => true, 'message' => 'Payment verification pending']);
            break;
        }
        $verifyStatus = $verifyRes['payment_state'] ?? ['is_success' => false, 'is_failed' => false];
        $updatedJson = $appendEventJson($payment['payment_data'] ?? null, 'callback_verify', $verifyRes['data'] ?? []);
        
        if (!empty($verifyStatus['is_success'])) {
            $conn->begin_transaction();
            try {
                $updateStmt = $conn->prepare("UPDATE installment_plan_payments SET payment_status = 'paid', verified_at = COALESCE(verified_at, NOW()), payment_data = ? WHERE payment_id = ? AND payment_status != 'paid'");
                $updateStmt->bind_param("si", $updatedJson, $paymentId);
                $updateStmt->execute();
                $changed = $updateStmt->affected_rows > 0;
                $updateStmt->close();
                if ($changed) {
                    $paymentService->recalculatePlanStatus($planId);
                }
                $conn->commit();
                if ($changed) {
                    (new ReceiptService($conn))->generateInstallmentReceipt($paymentId);
                    $notifyStmt = $conn->prepare("
                        INSERT INTO user_notifications (user_id, notification_type, title, message, related_plan_id, related_payment_id) 
                        SELECT ip.user_id, 'payment_verified', 'Payment Verified', 
                               CONCAT('Your payment of Tsh ', p.amount, ' for plan #', p.plan_id, ' has been confirmed.'),
                               p.plan_id, p.payment_id
                        FROM installment_plan_payments p
                        JOIN installment_plans ip ON p.plan_id = ip.plan_id
                        WHERE p.payment_id = ?
                    ");
                    $notifyStmt->bind_param("i", $paymentId);
                    $notifyStmt->execute();
                    $notifyStmt->close();
                }
                echo json_encode(['success' => true, 'message' => 'Payment verified']);
            } catch (\Throwable $e) {
                $conn->rollback();
                throw $e;
            }
        } elseif (!empty($verifyStatus['is_failed'])) {
            $updateStmt = $conn->prepare("UPDATE installment_plan_payments SET payment_status = 'failed', payment_data = ? WHERE payment_id = ? AND payment_status != 'paid'");
            $updateStmt->bind_param("si", $updatedJson, $paymentId);
            $updateStmt->execute();
            $updateStmt->close();
            echo json_encode(['success' => true, 'message' => 'Payment marked as failed']);
        } else {
            echo json_encode(['success' => true, 'message' => 'Payment verification pending']);
        }
        break;
        
    case 'checkPaymentStatus':
        $paymentId = (int)($_POST['payment_id'] ?? 0);
        if ($paymentId <= 0) {
            echo json_encode(['success' => false, 'message' => 'Payment ID required']);
            break;
        }
        
        $payStmt = $conn->prepare(
            "SELECT ipp.transaction_reference, ipp.selcom_order_id, ipp.payment_status, ipp.plan_id, ipp.payment_data, ip.user_id
             FROM installment_plan_payments ipp
             JOIN installment_plans ip ON ip.plan_id = ipp.plan_id
             WHERE ipp.payment_id = ? LIMIT 1"
        );
        $payStmt->bind_param("i", $paymentId);
        $payStmt->execute();
        $payment = $payStmt->get_result()->fetch_assoc();
        $payStmt->close();
        
        if (!$payment) {
            echo json_encode(['success' => false, 'message' => 'Payment not found']);
            break;
        }
        if (!OwnershipValidator::isElevated() && (int)$payment['user_id'] !== (int)$_SESSION['user_id']) {
            echo json_encode(['success' => false, 'message' => 'Forbidden']);
            break;
        }
        if ($payment['payment_status'] === 'paid') {
            echo json_encode(['success' => true, 'message' => 'Payment already confirmed', 'status' => 'paid']);
            break;
        }
        
        $orderRef = $payment['selcom_order_id'] ?? $payment['transaction_reference'];
        if (empty($orderRef)) {
            echo json_encode(['success' => false, 'message' => 'No Selcom order reference found']);
            break;
        }
        
        $selcom = new \Core\SelcomService();
        if (!$selcom->isConfigured()) {
            echo json_encode(['success' => false, 'message' => 'Selcom not configured']);
            break;
        }
        
        $statusRes = $selcom->checkTransactionStatus($orderRef);
        if (!$statusRes['success']) {
            echo json_encode(['success' => false, 'message' => 'Could not check payment status']);
            break;
        }
        
        $parsed = $statusRes['payment_state'] ?? $selcom->parseGatewayStatus($statusRes['data'] ?? [], 'order_status');
        $planId = (int)$payment['plan_id'];
        
        if (!empty($parsed['is_success'])) {
            $updatedJson = $appendEventJson($payment['payment_data'] ?? null, 'check_status', $statusRes['data'] ?? []);
            $conn->begin_transaction();
            try {
                $updStmt = $conn->prepare("UPDATE installment_plan_payments SET payment_status = 'paid', verified_at = COALESCE(verified_at, NOW()), payment_data = ? WHERE payment_id = ? AND payment_status != 'paid'");
                $updStmt->bind_param("si", $updatedJson, $paymentId);
                $updStmt->execute();
                $changed = $updStmt->affected_rows > 0;
                $updStmt->close();
                if ($changed) {
                    $paymentService->recalculatePlanStatus($planId);
                }
                $conn->commit();
                if ($changed) {
                    (new ReceiptService($conn))->generateInstallmentReceipt($paymentId);
                }
            } catch (\Throwable $e) {
                $conn->rollback();
                throw $e;
            }
            
            echo json_encode(['success' => true, 'message' => 'Payment confirmed via Selcom', 'status' => 'paid']);
        } elseif (!empty($parsed['is_pending'])) {
            echo json_encode(['success' => true, 'message' => 'Payment still pending', 'status' => 'pending']);
        } else {
            $failStmt = $conn->prepare("UPDATE installment_plan_payments SET payment_status = 'failed' WHERE payment_id = ? AND payment_status != 'paid'");
            $failStmt->bind_param("i", $paymentId);
            $failStmt->execute();
            $failStmt->close();

            echo json_encode(['success' => true, 'message' => 'Payment failed or cancelled', 'status' => 'failed']);
        }
        break;

    default:
        echo json_encode(['success' => false, 'message' => 'Action not supported in Installments module']);
        break;
}

} catch (\Throwable $e) {
    error_log("Installments API error: " . $e->getMessage() . " in " . $e->getFile() . ":" . $e->getLine());
    echo json_encode(['success' => false, 'message' => 'An unexpected error occurred while processing the request.']);
}
