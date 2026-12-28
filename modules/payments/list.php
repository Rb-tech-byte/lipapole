<?php
/**
 * Developed by Renatus Bernard
 * Website: https://wolinet.com
 *
 * Payment Records Management Page
 */

require_once '../../core/config.php';

use Core\Middleware\AuthMiddleware;

AuthMiddleware::requireAuth();


$username  = $_SESSION['username'];
$user_id   = (int)$_SESSION['user_id'];
$full_name = isset($_SESSION['full_name']) ? $_SESSION['full_name'] : $username;
$isAdminView = \Core\Middleware\OwnershipValidator::isElevated();
$isAdminOnly = \Core\Middleware\OwnershipValidator::isAdmin();

// CSV template download (before JSON header)
if (isset($_GET['action']) && $_GET['action'] === 'downloadPaymentTemplate') {
    header('Content-Type: text/csv');
    header('Content-Disposition: attachment; filename="payments_import_template.csv"');
    $out = fopen('php://output', 'w');
    fputcsv($out, ['plan_id', 'amount', 'payment_method', 'payment_date', 'reference_no', 'notes']);
    fputcsv($out, ['#8013', 50000, 'Bank Transfer', '2026-04-01', 'TXN-100', 'First installment']);
    fputcsv($out, ['#8013', 25000, 'Offline Cash', '2026-04-02', 'TXN-101', 'Partial payment']);
    fclose($out);
    exit();
}
$current_page = 'payments';

// ============================================================
// AJAX handlers
// ============================================================
if (isset($_GET['action'])) {
    header('Content-Type: application/json');

    $mutatingActions = ['addPayment', 'editPayment', 'verifyPayment', 'deletePayment', 'refundPayment'];
    if (in_array($_GET['action'], $mutatingActions, true)) {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            echo json_encode(['success' => false, 'message' => 'POST method required']);
            exit();
        }
        \Core\Helpers\SecurityHelper::requireValidCSRF();
    }

    try {
        switch ($_GET['action']) {

            // ── 1. getPayments (V2 Transaction History) ────────────────────
            case 'getPayments':
                $conn     = getDBConnection();
                $currency = getCurrency();

                $sql = "SELECT p.payment_id, p.plan_id, p.amount, p.payment_method,
                               p.paid_at AS payment_date, p.payment_reference AS reference_no, 
                               p.notes, p.payment_status, p.paid_at AS created_at,
                               u2.full_name AS member_name, s.total_amount,
                               u.full_name AS added_by_name
                        FROM installment_plan_payments p
                        LEFT JOIN installment_plans s ON p.plan_id = s.plan_id
                        LEFT JOIN users u2 ON s.user_id = u2.user_id
                        LEFT JOIN users u ON p.paid_by = u.user_id";
                $conditions = [];
                $params     = [];
                $types      = '';

                if (!$isAdminView) {
                    $conditions[] = "(s.user_id = ? OR p.paid_by = ? OR s.created_by = ?)";
                    $params[]     = $user_id;
                    $params[]     = $user_id;
                    $params[]     = $user_id;
                    $types       .= 'iii';
                }

                if (!empty($_GET['plan_id'])) {
                    $filter_pid   = intval($_GET['plan_id']);
                    $conditions[] = "p.plan_id = ?";
                    $params[]     = $filter_pid;
                    $types       .= 'i';
                }

                if (!empty($conditions)) {
                    $sql .= " WHERE " . implode(' AND ', $conditions);
                }
                $sql .= " ORDER BY p.payment_id DESC";

                $stmt = $conn->prepare($sql);
                if (!empty($params)) {
                    $stmt->bind_param($types, ...$params);
                }
                $stmt->execute();
                $result = $stmt->get_result();
                if (!$result) {
                    error_log("payments.php getPayments result error: " . $stmt->error);
                    echo json_encode(['success' => false, 'message' => 'Query result failed.']);
                    exit();
                }

                $payments = [];
                while ($row = $result->fetch_assoc()) {
                    $payments[] = [
                        'payment_id'      => (int)$row['payment_id'],
                        'plan_id'         => (int)$row['plan_id'],
                        'invoice_no'      => '#' . $row['plan_id'],
                        'member_name'     => $row['member_name'] ?? 'Customer',
                        'total_amount'    => (float)$row['total_amount'],
                        'amount'          => (float)$row['amount'],
                        'payment_method'  => $row['payment_method'] ?? '',
                        'payment_date'    => $row['payment_date'] ? date('M d, Y', strtotime($row['payment_date'])) : '',
                        'payment_date_raw' => $row['payment_date'] ? date('Y-m-d', strtotime($row['payment_date'])) : '',
                        'reference_no'    => $row['reference_no'] ?? '',
                        'notes'           => $row['notes'] ?? '',
                        'added_by_name'   => $row['added_by_name'] ?? 'System',
                        'payment_status'  => $row['payment_status'],
                        'created_at'      => $row['created_at'] ? date('M d, Y H:i', strtotime($row['created_at'])) : ''
                    ];
                }
                $stmt->close();
                echo json_encode(['success' => true, 'data' => $payments, 'currency' => $currency]);
                exit();

            // ── 2. addPayment (V2) ─────────────────────────────────────────
            case 'addPayment':
                \Core\RBAC::requirePermission(\Core\Permissions::PAYMENTS_MAKE);
                $service = new \Modules\Payments\PaymentService();
                $data = [
                    'plan_id'   => (int)($_POST['plan_id'] ?? $_POST['installment_sl'] ?? 0),
                    'amount'    => (float)($_POST['amount'] ?? 0),
                    'method'    => $_POST['payment_method'] ?? 'Manual',
                    'date'      => $_POST['payment_date'] ?? date('Y-m-d H:i:s'),
                    'reference' => $_POST['reference_no'] ?? '',
                    'notes'     => $_POST['notes'] ?? '',
                    'user_id'   => $user_id
                ];
                $result = $service->addPayment($data);
                echo json_encode($result);
                exit();

            case 'editPayment':
                \Core\RBAC::requirePermission('view_dashboard_admin');
                $service = new \Modules\Payments\PaymentService();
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
                exit();

            // ── 3. verifyPayment (V2) ──────────────────────────────────────
            case 'verifyPayment':
                \Core\RBAC::requirePermission('view_dashboard_admin');
                $service = new \Modules\Payments\PaymentService();
                $paymentId = (int)($_POST['payment_id'] ?? 0);
                $result = $service->verifyPayment($paymentId);
                echo json_encode($result);
                exit();

            case 'deletePayment':
                \Core\RBAC::requirePermission('view_dashboard_admin');
                $service = new \Modules\Payments\PaymentService();
                $paymentId = (int)($_POST['payment_id'] ?? 0);
                $result = $service->deletePayment($paymentId);
                echo json_encode($result);
                exit();

            case 'refundPayment':
                \Core\RBAC::requirePermission('view_dashboard_admin');
                $paymentId = (int)($_POST['payment_id'] ?? 0);
                $refundAmt = round((float)($_POST['refund_amount'] ?? 0), 2);
                $reason    = trim((string)($_POST['reason'] ?? ''));

                if ($paymentId <= 0 || $refundAmt <= 0) {
                    echo json_encode(['success' => false, 'message' => 'Valid payment ID and positive refund amount are required']);
                    exit();
                }

                $conn = getDBConnection();
                $conn->begin_transaction();
                try {
                    $pStmt = $conn->prepare("SELECT plan_id, amount, refunded_amount, payment_status FROM installment_plan_payments WHERE payment_id = ? FOR UPDATE");
                    $pStmt->bind_param("i", $paymentId);
                    $pStmt->execute();
                    $payRow = $pStmt->get_result()->fetch_assoc();
                    $pStmt->close();

                    if (!$payRow) {
                        $conn->rollback();
                        echo json_encode(['success' => false, 'message' => 'Payment not found']);
                        exit();
                    }
                    if ($payRow['payment_status'] !== 'paid') {
                        $conn->rollback();
                        echo json_encode(['success' => false, 'message' => 'Only verified paid payments can be refunded']);
                        exit();
                    }
                    $maxRefundable = round((float)$payRow['amount'] - (float)($payRow['refunded_amount'] ?? 0), 2);
                    if ($refundAmt > $maxRefundable + 0.01) {
                        $conn->rollback();
                        echo json_encode(['success' => false, 'message' => 'Refund amount exceeds refundable balance (' . number_format($maxRefundable, 2) . ')']);
                        exit();
                    }

                    $newRefundedTotal = round((float)($payRow['refunded_amount'] ?? 0) + $refundAmt, 2);
                    $newPayStatus = ($newRefundedTotal >= (float)$payRow['amount'] - 0.01) ? 'refunded' : 'paid';
                    $uStmt = $conn->prepare(
                        "UPDATE installment_plan_payments
                         SET payment_status = ?,
                             refunded_amount = ?,
                             refund_reason = ?,
                             refund_processed_by = ?,
                             refund_processed_at = NOW()
                         WHERE payment_id = ?"
                    );
                    $uStmt->bind_param("sdsii", $newPayStatus, $newRefundedTotal, $reason, $user_id, $paymentId);
                    $uStmt->execute();
                    $uStmt->close();

                    (new \Modules\Payments\PaymentService())->recalculatePlanStatus((int)$payRow['plan_id']);
                    $conn->commit();

                    \Core\Services\ActivityLogService::logActivity($user_id, $username, 'Payment Refunded', "Refunded $refundAmt for payment #$paymentId (Plan #{$payRow['plan_id']}). Reason: $reason");
                    echo json_encode(['success' => true, 'message' => 'Refund processed successfully']);
                } catch (\Throwable $e) {
                    $conn->rollback();
                    error_log('refundPayment error: ' . $e->getMessage());
                    echo json_encode(['success' => false, 'message' => 'Failed to process refund']);
                }
                exit();

            case 'getPaymentMethods':
                echo json_encode([
                    'success' => true,
                    'data' => ['Cash', 'M-Pesa', 'Airtel Money', 'Selcom', 'Bank Transfer', 'Offline Cash']
                ]);
                exit();


            case 'getRefunds':
                $conn = getDBConnection();
                $currency = getCurrency();
                $sql = "SELECT p.payment_id, p.plan_id, p.amount, p.refunded_amount, p.refund_reason, p.refund_processed_at, p.paid_at,
                               u.full_name AS customer_name, u3.full_name AS refunded_by_name
                        FROM installment_plan_payments p
                        JOIN installment_plans s ON p.plan_id = s.plan_id
                        JOIN users u ON s.user_id = u.user_id
                        LEFT JOIN users u3 ON p.refund_processed_by = u3.user_id
                        WHERE (p.payment_status = 'refunded' OR COALESCE(p.refunded_amount, 0) > 0)";
                if (!$isAdminView) {
                    $sql .= " AND s.user_id = ?";
                }
                $sql .= " ORDER BY p.payment_id DESC";
                $stmt = $conn->prepare($sql);
                if (!$isAdminView) {
                    $stmt->bind_param("i", $user_id);
                }
                $stmt->execute();
                $res = $stmt->get_result();
                $refData = [];
                while($r = $res->fetch_assoc()){
                    $refAmt = (float)($r['refunded_amount'] ?: $r['amount']);
                    $refData[] = [
                        'refund_id' => (int)$r['payment_id'],
                        'invoice_no' => '#' . $r['plan_id'],
                        'member_name' => $r['customer_name'] ?? 'Customer',
                        'original_payment' => (float)$r['amount'],
                        'refund_amount' => $refAmt,
                        'reason' => $r['refund_reason'] ?: 'Refunded Payment',
                        'refunded_by_name' => $r['refunded_by_name'] ?: 'Admin',
                        'created_at' => $r['refund_processed_at'] ?: $r['paid_at']
                    ];
                }
                $stmt->close();
                echo json_encode(['success' => true, 'data' => $refData, 'currency' => $currency]);
                exit();

            case 'getInstallmentPlans':
                $conn = getDBConnection();
                $currency = getCurrency();
                $sql = "SELECT p.*, COALESCE(NULLIF(p.product_name, ''), pr.product_name) AS product_name, pr.color_code, 
                               u2.full_name AS customer_name, 
                               u.full_name AS created_by_name
                        FROM installment_plans p
                        LEFT JOIN products pr ON pr.product_id = p.product_id
                        LEFT JOIN users u2 ON u2.user_id = p.user_id
                        LEFT JOIN users u ON u.user_id = p.created_by";

                if (!$isAdminView) {
                    $sql .= " WHERE p.user_id = ? ORDER BY p.plan_id DESC";
                    $stmt = $conn->prepare($sql);
                    $stmt->bind_param("i", $user_id);
                } else {
                    $stmt = $conn->prepare($sql . " ORDER BY p.plan_id DESC");
                }

                $stmt->execute();
                $result = $stmt->get_result();
                if (!$result) {
                    error_log("payments.php getInstallmentPlans result error: " . $stmt->error);
                    echo json_encode(['success' => false, 'message' => 'Failed to load installment plans']);
                    exit();
                }
                $plans = [];
                while ($row = $result->fetch_assoc()) {
                    $pid = (int)$row['plan_id'];
                    $payStmt = $conn->prepare("SELECT COALESCE(SUM(CASE WHEN payment_status = 'paid' THEN amount - COALESCE(refunded_amount, 0) ELSE 0 END),0) paid_total FROM installment_plan_payments WHERE plan_id = ?");
                    $payStmt->bind_param("i", $pid); $payStmt->execute();
                    $pAgg = $payStmt->get_result()->fetch_assoc(); $payStmt->close();
                    
                    $total = (float)$row['total_amount'];
                    $paid = (float)($pAgg['paid_total'] ?? 0);
                    $deposit = (float)$row['initial_deposit_amount'];
                    $remaining = max(0, round($total - $paid, 2));
                    
                    $plans[] = [
                        'plan_id' => $pid,
                        'member_name' => $row['customer_name'] ?? 'Customer',
                        'product_name' => $row['product_name'] ?? 'Product',
                        'plan_status' => $row['plan_status'],
                        'total_amount' => $total,
                        'paid_total' => $paid,
                        'remaining_amount' => $remaining,
                        'progress_percent' => $total > 0 ? min(100, max(0, round(($paid / $total) * 100))) : 0,
                        'schedule' => [
                            ['title' => '30% Initial Deposit', 'amount' => $deposit, 'due_date' => $row['start_date'], 'status' => ($paid >= $deposit - 0.01 ? 'Paid' : 'Unpaid')],
                            ['title' => 'Remaining Balance', 'amount' => max(0, round($total - $deposit, 2)), 'due_date' => $row['end_date'], 'status' => ($total > 0 && $paid >= $total - 0.01 ? 'Paid' : 'Unpaid')]
                        ]
                    ];
                }
                echo json_encode(['success' => true, 'data' => $plans, 'currency' => $currency]);
                exit();

            case 'getInstallmentsList':
                $conn = getDBConnection();
                $sql = "SELECT p.plan_id AS sl, p.total_amount, u.full_name AS member_name 
                        FROM installment_plans p 
                        JOIN users u ON p.user_id = u.user_id
                        WHERE p.plan_status != 'canceled'";
                if (!$isAdminView) {
                    $sql .= " AND p.user_id = " . intval($user_id);
                }
                $res = $conn->query($sql);
                $list = [];
                while ($r = $res->fetch_assoc()) {
                    $list[] = [
                        'sl' => (int)$r['sl'],
                        'member_name' => $r['member_name'],
                        'total_amount' => (float)$r['total_amount']
                    ];
                }
                echo json_encode(['success' => true, 'data' => $list]);
                exit();

            default:
                echo json_encode(['success' => false, 'message' => 'Invalid action']);
                exit();
        }
    } catch (\Throwable $e) {
        error_log("payments.php error: " . $e->getMessage());
        header('Content-Type: application/json');
        echo json_encode(['success' => false, 'message' => 'An unexpected error occurred']);
        exit();
    }
}

// CSV import handler (V2 aware)
if (isset($_POST['action']) && $_POST['action'] === 'importPayments') {
    header('Content-Type: application/json');
    \Core\Helpers\SecurityHelper::requireValidCSRF();
    if (!hasPermission('view_dashboard_admin')) { echo json_encode(['success' => false, 'message' => 'Access denied']); exit(); }
    if (!isset($_FILES['csv_file']) || $_FILES['csv_file']['error'] !== UPLOAD_ERR_OK) {
        echo json_encode(['success' => false, 'message' => 'No file uploaded']); exit();
    }

    $handle = fopen($_FILES['csv_file']['tmp_name'], 'r');
    $header = fgetcsv($handle);
    if (!$header) { fclose($handle); echo json_encode(['success' => false, 'message' => 'Empty CSV']); exit(); }
    $header = array_map(function($h) { return strtolower(trim(str_replace(["\xEF\xBB\xBF", '"'], '', $h))); }, $header);
    $headerCount = count($header);

    $conn = getDBConnection();
    $invMap = [];
    $res = $conn->query(
        "SELECT ip.plan_id, ip.total_amount, ip.plan_status,
                COALESCE((SELECT SUM(amount - COALESCE(refunded_amount, 0)) FROM installment_plan_payments WHERE plan_id = ip.plan_id AND payment_status = 'paid'), 0) AS paid_total
         FROM installment_plans ip"
    );
    while ($r = $res->fetch_assoc()) {
        $invMap[(int)$r['plan_id']] = [
            'total_amount' => (float)$r['total_amount'],
            'paid_total'   => (float)$r['paid_total'],
            'plan_status'  => $r['plan_status']
        ];
    }

    $payService = new \Modules\Payments\PaymentService();
    $stmt = $conn->prepare("INSERT INTO installment_plan_payments (plan_id, amount, payment_method, payment_reference, payment_status, notes, paid_by, paid_at, verified_by, verified_at) VALUES (?, ?, ?, ?, 'paid', ?, ?, ?, ?, NOW())");
    $imported = 0; $skipped = 0; $errors = [];
    $lineNum = 1;
    $touchedPlans = [];

    while (($row = fgetcsv($handle)) !== false) {
        $lineNum++;
        $normRow = array_slice(array_pad($row, $headerCount, ''), 0, $headerCount);
        $d = array_combine($header, $normRow);
        $rawPid = $d['plan_id'] ?? ($d['invoice_no'] ?? '0');
        $pid = intval(preg_replace('/\D+/', '', (string)$rawPid));
        $amt = round((float)($d['amount'] ?? 0), 2);

        if (!$pid || !isset($invMap[$pid])) { $errors[] = "Line $lineNum: Plan #$pid not found"; $skipped++; continue; }
        if ($invMap[$pid]['plan_status'] === 'canceled' || $invMap[$pid]['plan_status'] === 'completed') { $errors[] = "Line $lineNum: Plan #$pid is {$invMap[$pid]['plan_status']}"; $skipped++; continue; }
        if ($amt <= 0) { $errors[] = "Line $lineNum: Amount must be positive"; $skipped++; continue; }
        $rem = max(0.0, round($invMap[$pid]['total_amount'] - $invMap[$pid]['paid_total'], 2));
        if ($amt > $rem + 0.01) { $errors[] = "Line $lineNum: Amount exceeds remaining balance ($rem)"; $skipped++; continue; }
        
        $method = !empty($d['payment_method']) ? trim($d['payment_method']) : 'CSV Import';
        $pdate = !empty($d['payment_date']) ? trim($d['payment_date']) : date('Y-m-d H:i:s');
        $ref = trim((string)($d['reference_no'] ?? ''));
        $notes = trim((string)($d['notes'] ?? 'Imported'));

        $stmt->bind_param("idsssisi", $pid, $amt, $method, $ref, $notes, $user_id, $pdate, $user_id);
        if ($stmt->execute()) {
            $imported++;
            $invMap[$pid]['paid_total'] += $amt;
            $touchedPlans[$pid] = true;
        } else {
            $errors[] = "Line $lineNum: DB error";
        }
    }
    $stmt->close();
    fclose($handle);
    foreach (array_keys($touchedPlans) as $tpid) {
        $payService->recalculatePlanStatus((int)$tpid);
    }
    echo json_encode(['success' => $imported > 0, 'imported' => $imported, 'skipped' => $skipped, 'message' => "Imported $imported records", 'errors' => count($errors)]);
    exit();
}

// ============================================================
// Render HTML page
// ============================================================
$branding = getSiteBranding();
$csrf_token = generateCSRFToken();
?>
<!--
  Developed by Renatus Bernard
  Website: https://wolinet.com
-->
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="csrf-token" content="<?php echo htmlspecialchars($csrf_token, ENT_QUOTES, 'UTF-8'); ?>">
    <meta name="apple-mobile-web-app-capable" content="yes">
    <meta name="mobile-web-app-capable" content="yes">
    <title>Payment Records - <?php echo htmlspecialchars($branding['site_name']); ?></title>

    <!-- System Config for JS -->
    <script>
        window.LipaConfig = {
            baseUrl: '<?php echo BASE_URL; ?>',
            assetUrl: '<?php echo ASSET_URL; ?>',
            csrfToken: '<?php echo htmlspecialchars($csrf_token, ENT_QUOTES, 'UTF-8'); ?>'
        };
    </script>

    <!-- jQuery (load first before other scripts) -->
    <script src="https://code.jquery.com/jquery-3.7.1.min.js"></script>
    <script>
        if (window.jQuery) {
            $.ajaxSetup({ headers: { 'X-CSRF-Token': '<?php echo htmlspecialchars($csrf_token, ENT_QUOTES, 'UTF-8'); ?>' } });
        }
    </script>

    <!-- CDN Dependencies -->
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css">

    <link rel="stylesheet" href="<?php echo BASE_URL; ?>assets/css/main.css?v=7.0">

    <style>
        body { background: #f8fafc; color: #1e293b; font-family: 'Inter', sans-serif; }
        .main-content { padding: 24px; }
        
        /* Card View Styles */
        .plans-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(320px, 1fr)); gap: 20px; margin-top: 20px; }
        .plan-card { 
            background: #ffffff; 
            border: 1px solid #e2e8f0; 
            border-radius: 16px; 
            padding: 24px; 
            transition: all 0.3s ease;
            box-shadow: 0 1px 3px rgba(0,0,0,0.05);
            display: flex;
            flex-direction: column;
            gap: 16px;
        }
        .plan-card:hover { transform: translateY(-4px); box-shadow: 0 12px 20px -5px rgba(0,0,0,0.1); border-color: #FF7A00; }
        
        .plan-header { display: flex; justify-content: space-between; align-items: flex-start; }
        .plan-title { font-size: 1.1rem; font-weight: 800; color: #111827; margin: 0; line-height: 1.3; }
        .plan-meta { font-size: 11px; color: #64748b; font-weight: 700; text-transform: uppercase; margin-top: 4px; display: flex; align-items: center; gap: 8px; }
        
        .plan-stats { display: grid; grid-template-columns: 1fr 1fr; gap: 12px; padding: 12px 0; border-top: 1px solid #f1f5f9; border-bottom: 1px solid #f1f5f9; }
        .stat-box .label { font-size: 10px; color: #94a3b8; text-transform: uppercase; font-weight: 700; }
        .stat-box .value { font-size: 1.1rem; font-weight: 800; color: #111827; margin-top: 2px; }
        
        .progress-bar { height: 8px; background: #f1f5f9; border-radius: 4px; overflow: hidden; position: relative; }
        .progress-fill { height: 100%; background: #FF7A00; transition: width 0.4s ease; }
        
        .plan-actions { display: grid; grid-template-columns: 1fr 1fr; gap: 10px; margin-top: auto; }
        .btn-schedule { background: #f8fafc; border: 1px solid #e2e8f0; color: #1e293b; padding: 12px; border-radius: 10px; font-weight: 700; font-size: 13px; text-align: center; }
        .btn-pay { background: #FF7A00; border: none; color: #fff; padding: 12px; border-radius: 10px; font-weight: 800; font-size: 13px; text-align: center; box-shadow: 0 4px 12px rgba(255,122,0,0.2); }
        .btn-pay:hover { background: #e66e00; }

        .status-pill { padding: 4px 10px; border-radius: 6px; font-size: 10px; font-weight: 800; text-transform: uppercase; }
        .status-active { background: #ecfdf5; color: #10b981; }
        .status-paused { background: #fffbeb; color: #f59e0b; }
        .status-completed { background: #eff6ff; color: #3b82f6; }

        /* Legacy Status (History) */
        .pay-badge { padding: 3px 10px; border-radius: 12px; font-size: 11px; font-weight: 600; }
        .pay-badge.paid { background: #d1fae5; color: #065f46; }
        .pay-badge.unpaid { background: #fee2e2; color: #991b1b; }

        .tab-nav { display: flex; gap: 20px; border-bottom: 2px solid #e2e8f0; margin-bottom: 24px; }
        .tab-item { padding: 12px 16px; font-weight: 700; font-size: 14px; cursor: pointer; color: #64748b; position: relative; border-bottom: 2px solid transparent; margin-bottom: -2px; }
        .tab-item.active { color: #FF7A00; border-bottom-color: #FF7A00; }

        .payments-summary { display: grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap: 16px; margin-bottom: 24px; }
        .summary-card { background: #fff; border: 1px solid #e2e8f0; border-radius: 12px; padding: 20px; box-shadow: 0 1px 3px rgba(0,0,0,0.05); }
        .summary-card .s-label { font-size: 11px; color: #64748b; text-transform: uppercase; font-weight: 700; margin-bottom: 4px; }
        .summary-card .s-value { font-size: 1.5rem; font-weight: 800; color: #111827; }

        /* ── Skeleton loaders ────────────────────────────────────────── */
        .skeleton-loader {
            padding: 20px 0;
        }
        .skeleton-row {
            display: flex;
            gap: 12px;
            margin-bottom: 10px;
        }
        .skeleton-cell {
            height: 18px;
            border-radius: 4px;
            background: linear-gradient(90deg, #e8edf2 25%, #f4f7fa 50%, #e8edf2 75%);
            background-size: 200% 100%;
            animation: shimmer 1.4s infinite;
        }
        @keyframes shimmer {
            0%   { background-position: 200% 0; }
            100% { background-position: -200% 0; }
        }

        /* ── Responsive ──────────────────────────────────────────────── */
        @media (max-width: 600px) {
            .payments-summary { flex-direction: column; }
            .summary-card { flex: 1 1 auto; }
        }
    </style>
</head>
<body>
    <?php include '../system/mobile-menu.php'; ?>

    <div class="app-container">
        <?php include '../system/sidebar.php'; ?>

        <!-- Main Content -->
        <div class="main-content">
            <div class="breadcrumb">
                <a href="../dashboard/"><i class="fas fa-home"></i> Dashboard</a>
                <span class="breadcrumb-sep">/</span>
                <span>Payments</span>
            </div>

            <div class="header">
                <h1><i class="fas fa-money-bill-wave"></i> Payment Records</h1>
                <?php include '../system/notifications_bell.php'; ?>
            </div>

            <!-- Main Tabs -->
            <div class="tab-nav">
                <?php if (!hasPermission('view_dashboard_admin')): ?>
                <div class="tab-item active" onclick="switchView('plans')"><i class="fas fa-layer-group"></i> My Payment Plans</div>
                <div class="tab-item" onclick="switchView('history')"><i class="fas fa-history"></i> Transaction History</div>
                <?php else: ?>
                <div class="tab-item" onclick="switchView('plans')"><i class="fas fa-layer-group"></i> Payment Plans</div>
                <div class="tab-item active" onclick="switchView('history')"><i class="fas fa-history"></i> Transaction History</div>
                <?php endif; ?>
            </div>

            <!-- 1. Plans View (Card Grid) -->
            <div id="plansView" <?php echo hasPermission('view_dashboard_admin') ? 'style="display:none;"' : ''; ?>>
                <div id="plansSkeleton" class="plans-grid">
                    <?php for($i=0; $i<6; $i++): ?>
                        <div class="plan-card" style="opacity:0.5;">
                            <div style="height:20px; background:#f1f5f9; width:70%; border-radius:4px;"></div>
                            <div style="height:15px; background:#f1f5f9; width:40%; border-radius:4px;"></div>
                            <div style="height:60px; background:#f1f5f9; border-radius:8px;"></div>
                            <div style="height:40px; background:#f1f5f9; border-radius:8px;"></div>
                        </div>
                    <?php endfor; ?>
                </div>
                <div id="plansGrid" class="plans-grid" style="display:none;"></div>
            </div>

            <!-- 2. History View (Table) -->
            <div id="historyView" <?php echo hasPermission('view_dashboard_admin') ? '' : 'style="display:none;"'; ?>>
                <!-- Skeleton Loader for History -->
                <div id="skeletonLoader" class="skeleton-loader" style="display:none;">
                    <?php for($i=0; $i<5; $i++): ?>
                        <div class="skeleton-row">
                            <div class="skeleton-cell" style="width:10%;"></div>
                            <div class="skeleton-cell" style="width:20%;"></div>
                            <div class="skeleton-cell" style="width:30%;"></div>
                            <div class="skeleton-cell" style="width:15%;"></div>
                            <div class="skeleton-cell" style="width:25%;"></div>
                        </div>
                    <?php endfor; ?>
                </div>

                <div id="dataSection" style="display:none;">
                    <!-- Filter Section -->
                    <div class="data-section" style="margin-bottom: 24px;">
                        <div class="form-grid" style="grid-template-columns: repeat(auto-fit, minmax(150px, 1fr)); gap: 12px;">
                            <div class="form-group">
                                <label style="font-size:11px;">Invoice No</label>
                                <input type="text" id="filterInvoice" placeholder="Search ID..." style="font-size:13px; padding:8px;">
                            </div>
                            <div class="form-group">
                                <label style="font-size:11px;">Member</label>
                                <input type="text" id="filterMember" placeholder="Search member..." style="font-size:13px; padding:8px;">
                            </div>
                            <div class="form-group">
                                <label style="font-size:11px;">Method</label>
                                <select id="filterMethod" style="font-size:13px; padding:8px;">
                                    <option value="">All Methods</option>
                                </select>
                            </div>
                            <div class="form-group">
                                <label style="font-size:11px;">From</label>
                                <input type="date" id="filterDateFrom" style="font-size:13px; padding:8px;">
                            </div>
                            <div class="form-group">
                                <label style="font-size:11px;">To</label>
                                <input type="date" id="filterDateTo" style="font-size:13px; padding:8px;">
                            </div>
                        </div>
                        <div style="display:flex; justify-content:flex-end; margin-top:10px;">
                            <button class="btn btn-secondary btn-sm" onclick="clearFilters()" style="padding:6px 12px; font-size:12px;">
                                <i class="fas fa-undo"></i> Clear Filters
                            </button>
                        </div>
                    </div>

                    <!-- Summary Cards -->
                    <div class="payments-summary" id="summaryBar" style="display:none;">
                    <div class="summary-card">
                        <div class="s-label">Total Transactions</div>
                        <div id="sumCount" class="s-value">0</div>
                    </div>
                    <div class="summary-card">
                        <div class="s-label">Total Collected</div>
                        <div id="sumAmount" class="s-value">0</div>
                    </div>
                </div>

                <div class="data-section">
                    <div class="section-header">
                        <h2><i class="fas fa-list"></i> Transaction History</h2>
                        <div class="btn-group-inline">
                            <button class="btn btn-primary" onclick="loadPayments()"><i class="fas fa-sync"></i> Refresh</button>
                            <?php if (hasPermission('view_dashboard_admin')): ?>
                            <button class="btn btn-info" onclick="openImportModal()"><i class="fas fa-file-import"></i> Import</button>
                            <?php endif; ?>
                        </div>
                    </div>
                    
                    <div class="table-responsive">
                        <div id="historyGrid" class="plans-grid"></div>
                    </div>
                </div>
            </div>

            <!-- Refund History -->
            <div class="data-section" id="refundSection" style="display:none; margin-top:24px;">
                <div class="section-header">
                    <h2><i class="fas fa-undo" style="color:#CC6200;"></i> Refund History</h2>
                    <button class="btn btn-primary btn-sm" onclick="loadRefunds()">
                        <i class="fas fa-sync"></i> Refresh
                    </button>
                </div>
                <div class="table-scroll-hint">
                    <i class="fas fa-arrows-alt-h"></i> Swipe left/right to see all columns
                </div>
                <div class="table-responsive">
                    <table id="refundsTable" class="display table-full-width"></table>
                </div>
            </div>

        </div><!-- /.main-content -->
    </div><!-- /.app-container -->

    <!-- ════════════════════════════════════════════════════════
         Add Payment Modal
    ══════════════════════════════════════════════════════════ -->
    <div class="modal-overlay" id="paymentModal">
        <div class="modal" onclick="event.stopPropagation()">
            <div class="modal-header">
                <h3 id="modalTitle"><i class="fas fa-money-bill-wave"></i> Add Payment</h3>
                <button class="close-btn" onclick="closeModal()">
                    <i class="fas fa-times"></i>
                </button>
            </div>
            <div class="modal-body">
                <form id="paymentForm" autocomplete="off">
                    <input type="hidden" id="formPaymentId" name="payment_id" value="">

                    <!-- Installment searchable select -->
                    <div class="form-group">
                        <label><i class="fas fa-file-contract"></i> Installment *</label>
                        <div class="searchable-select-wrapper" id="ssWrapper">
                            <input type="text" id="ssInput" class="ss-search-input"
                                   placeholder="Search invoice or member..."
                                   autocomplete="off" oninput="filterSSOptions()"
                                   onfocus="openSSDropdown()" onclick="openSSDropdown()">
                            <input type="hidden" id="formInstallments" name="installment_sl">
                            <div class="ss-dropdown" id="ssDropdown"></div>
                        </div>
                    </div>

                    <div class="form-grid">
                        <div class="form-group">
                            <label><i class="fas fa-dollar-sign"></i> Amount *</label>
                            <input type="number" id="formAmount" name="amount"
                                   required min="0.001" step="0.001"
                                   placeholder="0.000" style="font-size:16px;">
                        </div>

                        <div class="form-group">
                            <label><i class="fas fa-credit-card"></i> Payment Method</label>
                            <select id="formMethod" name="payment_method" style="font-size:16px;">
                                <option value="">-- Select Method --</option>
                            </select>
                        </div>

                        <div class="form-group">
                            <label><i class="fas fa-calendar-alt"></i> Payment Date *</label>
                            <input type="date" id="formPaymentDate" name="payment_date"
                                   required style="font-size:16px;">
                        </div>

                        <div class="form-group">
                            <label><i class="fas fa-hashtag"></i> Reference No</label>
                            <input type="text" id="formReferenceNo" name="reference_no"
                                   placeholder="Cheque / transfer reference..."
                                   style="font-size:16px;">
                        </div>
                    </div>

                    <div class="form-group">
                        <label><i class="fas fa-sticky-note"></i> Notes</label>
                        <textarea id="formNotes" name="notes" rows="2"
                                  placeholder="Optional notes..." style="font-size:16px;"></textarea>
                    </div>

                    <!-- Installment info preview -->
                    <div id="subInfoPreview" style="display:none; margin-bottom:12px;
                         padding:10px 14px; background:#e8f4fd; border-radius:8px;
                         border-left:4px solid #FF7A00; font-size:13px; color:#111111;">
                    </div>

                    <div class="form-actions">
                        <button type="submit" class="btn btn-primary" id="formSubmitBtn">
                            <i class="fas fa-save"></i> Save Payment
                        </button>
                        <button type="button" class="btn btn-secondary" onclick="closeModal()">
                            <i class="fas fa-times"></i> Cancel
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <!-- Import CSV Modal -->
    <?php if (hasPermission('view_dashboard_admin')): ?>
    <div class="modal-overlay" id="importModal">
        <div class="modal" onclick="event.stopPropagation()" style="max-width:640px;">
            <div class="modal-header">
                <h3><i class="fas fa-file-import"></i> Import Payments</h3>
                <button class="close-btn" onclick="closeImportModal()"><i class="fas fa-times"></i></button>
            </div>
            <div class="modal-body">
                <p style="color:var(--text-secondary);font-size:14px;margin-bottom:16px;">Upload a CSV file with payment records. Each row must reference a valid <strong>invoice_no</strong> from an existing installment. Payment status auto-updates based on total paid vs installment amount.</p>

                <div style="margin-bottom:20px;">
                    <a href="?action=downloadPaymentTemplate" class="btn btn-primary btn-sm" style="display:inline-flex;align-items:center;gap:6px;">
                        <i class="fas fa-download"></i> Download CSV Template
                    </a>
                </div>

                <div class="about-table-wrapper" style="margin:0 0 20px 0;border-radius:4px;overflow:hidden;border:1px solid var(--input-border);">
                    <table class="about-roles-table" style="font-size:12px;margin:0;">
                        <thead>
                            <tr>
                                <th style="text-align:left;">Column</th>
                                <th>Type</th>
                                <th>Note</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr>
                                <td style="text-align:left;font-weight:600;color:#CC6200;">invoice_no *</td>
                                <td>Text</td>
                                <td style="text-align:left;">Must match existing installment</td>
                            </tr>
                            <tr>
                                <td style="text-align:left;font-weight:600;color:#CC6200;">amount *</td>
                                <td>Decimal</td>
                                <td style="text-align:left;">Payment amount (e.g. 5000)</td>
                            </tr>
                            <tr>
                                <td style="text-align:left;">payment_method</td>
                                <td>Text</td>
                                <td style="text-align:left;">Cash, Bank Transfer, Online, etc.</td>
                            </tr>
                            <tr>
                                <td style="text-align:left;">payment_date</td>
                                <td>Date</td>
                                <td style="text-align:left;">YYYY-MM-DD format</td>
                            </tr>
                            <tr>
                                <td style="text-align:left;">reference_no</td>
                                <td>Text</td>
                                <td style="text-align:left;">Transaction reference</td>
                            </tr>
                            <tr>
                                <td style="text-align:left;">notes</td>
                                <td>Text</td>
                                <td style="text-align:left;">Optional remarks</td>
                            </tr>
                        </tbody>
                    </table>
                </div>

                <div class="form-group">
                    <label><i class="fas fa-file-csv"></i> Select CSV File *</label>
                    <input type="file" id="importFile" accept=".csv">
                </div>

                <div id="importResult" style="display:none;margin-top:16px;"></div>

                <div class="form-actions">
                    <button type="button" class="btn btn-primary" id="importBtn" onclick="submitImport()">
                        <i class="fas fa-upload"></i> Import
                    </button>
                    <button type="button" class="btn btn-secondary" onclick="closeImportModal()">
                        <i class="fas fa-times"></i> Cancel
                    </button>
                </div>
            </div>
        </div>
    </div>
    <?php endif; ?>

    <!-- DataTables and other JS dependencies (jQuery already loaded in head) -->
    <script src="<?php echo BASE_URL; ?>assets/vendor/sweetalert2/sweetalert2.all.min.js"></script>


    <script>
    // ── PHP vars passed to JS ───────────────────────────────────────────
    var API_BASE = '<?php echo BASE_URL; ?>apis/gateway.php';
    var IS_ADMIN    = <?php echo $isAdminOnly ? 'true' : 'false'; ?>;
    var IS_ADMIN_VIEW = <?php echo $isAdminView ? 'true' : 'false'; ?>;
    var IS_MEMBER = <?php echo (!$isAdminView) ? 'true' : 'false'; ?>;

    // ── Lazy-load export deps ───────────────────────────────────────────
    function loadExportDeps(callback) {
        if (window.pdfMake) { callback(); return; }
        var urls = [
            'https://cdnjs.cloudflare.com/ajax/libs/jszip/3.10.1/jszip.min.js',
            'https://cdnjs.cloudflare.com/ajax/libs/pdfmake/0.2.7/pdfmake.min.js',
            'https://cdnjs.cloudflare.com/ajax/libs/pdfmake/0.2.7/vfs_fonts.js'
        ];
        var loaded = 0;
        function loadNext() {
            if (loaded >= urls.length) { callback(); return; }
            var s = document.createElement('script');
            s.src = urls[loaded];
            s.onload = function() { loaded++; loadNext(); };
            document.head.appendChild(s);
        }
        loadNext();
    }

    // ── State ───────────────────────────────────────────────────────────
    var paymentsData   = [];
    var lastPaymentsJson = null;
    var plansData      = [];
    var InstallmentsList = [];
    var currency       = 'Tsh';
    var editMode = false;
    var editPaymentId = 0;
    var refundsData = [];

    // ── Init ────────────────────────────────────────────────────────────
    $(document).ready(function() {
        loadPlans();
        loadPayments();
        loadPaymentMethods();
        loadInstallmentsList();
        loadRefunds();
    });

    function switchView(view) {
        $('.tab-item').removeClass('active');
        $(`.tab-item[onclick="switchView('${view}')"]`).addClass('active');
        if (view === 'plans') {
            $('#plansView').show();
            $('#historyView').hide();
        } else {
            $('#plansView').hide();
            $('#historyView').show();
        }
    }

    function money(v) {
        return currency + ' ' + parseFloat(v||0).toLocaleString('en', { minimumFractionDigits: 0, maximumFractionDigits: 0 });
    }

    // ── Load Plans (Card View) ──────────────────────────────────────────
    function loadPlans() {
        if (!navigator.onLine) return;
        $('#plansSkeleton').show();
        $('#plansGrid').hide();

        $.getJSON('list.php?action=getInstallmentPlans', function(r) {
            $('#plansSkeleton').hide();
            if(!r.success) return;
            plansData = r.data;
            currency = r.currency || 'Tsh';
            renderPlans(r.data);
        }).fail(function() {
            $('#plansSkeleton').hide();
        });
    }

    function renderPlans(data) {
        const grid = $('#plansGrid').show();
        if (!data || data.length === 0) {
            grid.html('<div style="grid-column: 1 / -1; padding: 40px; text-align: center; color: #64748b;">No active payment plans found.</div>');
            return;
        }
        grid.html(data.map(p => `
            <div class="plan-card">
                <div class="plan-header">
                    <div>
                        <h3 class="plan-title">${escHtml(p.product_name)}</h3>
                        <div class="plan-meta">
                            <span class="status-pill status-${escHtml(p.plan_status)}">${escHtml(p.plan_status)}</span>
                            <span>•</span>
                            <span style="color:#FF7A00;">#${Number(p.plan_id)}</span>
                        </div>
                    </div>
                </div>

                <div class="plan-stats">
                    <div class="stat-box">
                        <div class="label">Total</div>
                        <div class="value">${money(p.total_amount)}</div>
                    </div>
                    <div class="stat-box">
                        <div class="label">Paid</div>
                        <div class="value" style="color:#10b981;">${money(p.paid_total)}</div>
                    </div>
                </div>

                <div>
                    <div style="display:flex; justify-content:space-between; margin-bottom:6px; font-size:11px; font-weight:700;">
                        <span style="color:#64748b;">PROGRESS</span>
                        <span style="color:#111827;">${Number(p.progress_percent)}%</span>
                    </div>
                    <div class="progress-bar">
                        <div class="progress-fill" style="width: ${Math.max(0, Math.min(100, Number(p.progress_percent || 0)))}%"></div>
                    </div>
                </div>

                <div class="plan-actions">
                    <button class="btn-schedule" onclick="showSchedule(${Number(p.plan_id)})">
                        <i class="fas fa-calendar-alt" style="margin-right:6px;"></i>Schedule
                    </button>
                    ${p.remaining_amount > 0 && p.plan_status !== 'canceled' ? `
                        <a href="make_payment.php?plan_id=${Number(p.plan_id)}" class="btn-pay" style="text-decoration:none;display:inline-block;text-align:center;">
                            <i class="fas fa-wallet" style="margin-right:6px;"></i>Pay Now
                        </a>
                    ` : (p.plan_status === 'canceled' ? `
                        <button class="btn-schedule" style="background:#fee2e2; border-color:#fecaca; color:#b91c1c; cursor:default;">
                            <i class="fas fa-ban" style="margin-right:6px;"></i>Canceled
                        </button>
                    ` : `
                        <button class="btn-schedule" style="background:#ecfdf5; border-color:#d1fae5; color:#10b981; cursor:default;">
                            <i class="fas fa-check-circle" style="margin-right:6px;"></i>Fully Paid
                        </button>
                    `)}
                </div>
            </div>
        `).join(''));
    }

    // ── Payment logic ──────────────────
    // REMOVED: Inline payNow() function - all payments now redirect to make_payment.php
    // This ensures a single, unified payment experience across the entire system.

    // ── Schedule Logic (Adapted from installments.php) ──────────────
    window.showSchedule = function(planId) {
        const p = plansData.find(x => x.plan_id == planId);
        if(!p || !p.schedule) return;
        
        const finalDeadline = p.schedule[1].due_date;
        
        let html = `
            <div style="text-align:left; font-size:14px; font-family:'Inter', sans-serif;">
                <div style="display:grid; grid-template-columns: 1fr 1fr; gap:16px; margin-bottom:24px; padding:20px; background:#f8fafc; border-radius:12px; border:1px solid #e2e8f0;">
                    <div>
                        <span style="color:#64748b; font-size:10px; text-transform:uppercase; font-weight:700; letter-spacing:0.5px;">Product</span><br>
                        <b style="color:#111827; font-size:16px;">${escHtml(p.product_name)}</b>
                    </div>
                    <div style="text-align:right;">
                        <span style="color:#64748b; font-size:10px; text-transform:uppercase; font-weight:700; letter-spacing:0.5px;">Reference</span><br>
                        <b style="color:#FF7A00; font-size:16px;">#${Number(p.plan_id)}</b>
                    </div>
                </div>

                <div style="color:#111827; font-size:12px; margin-bottom:12px; text-transform:uppercase; font-weight:700; letter-spacing:1px;">Milestones</div>
                <div style="border:1px solid #e2e8f0; border-radius:12px; overflow:hidden;">
                    <table style="width:100%; border-collapse:collapse;">
                        <thead>
                            <tr style="background:#f8fafc;">
                                <th style="padding:12px; text-align:left; font-size:10px; color:#64748b;">Milestone</th>
                                <th style="padding:12px; text-align:right; font-size:10px; color:#64748b;">Amount</th>
                                <th style="padding:12px; text-align:center; font-size:10px; color:#64748b;">Due By</th>
                            </tr>
                        </thead>
                        <tbody>
                            ${p.schedule.map(s => `
                                <tr style="border-top:1px solid #f1f5f9;">
                                    <td style="padding:12px; font-weight:500;">${escHtml(s.title)}</td>
                                    <td style="padding:12px; text-align:right; font-weight:700; color:#FF7A00;">${money(s.amount)}</td>
                                    <td style="padding:12px; text-align:center; color:#64748b;">${new Date(s.due_date).toLocaleDateString()}</td>
                                </tr>
                            `).join('')}
                        </tbody>
                    </table>
                </div>
            </div>
        `;

        Swal.fire({
            title: 'Payment Schedule',
            html: html,
            width: '500px',
            background: '#ffffff',
            confirmButtonColor: '#FF7A00'
        });
    }

    // populate payment method dropdowns from DB
    function loadPaymentMethods() {
        if (!navigator.onLine) return;
        $.ajax({
            url: 'list.php?action=getPaymentMethods',
            method: 'GET',
            dataType: 'json',
            success: function(r) {
                if (!r.success || !r.data) return;
                var filterSel = document.getElementById('filterMethod');
                var formSel = document.getElementById('formMethod');
                r.data.forEach(function(m) {
                    filterSel.appendChild(new Option(m, m));
                    formSel.appendChild(new Option(m, m));
                });
            },
            error: function() { /* Silence */ }
        });
    }

    function setDefaultDate() {
        var today = new Date();
        var y = today.getFullYear();
        var m = String(today.getMonth() + 1).padStart(2, '0');
        var d = String(today.getDate()).padStart(2, '0');
        document.getElementById('formPaymentDate').value = y + '-' + m + '-' + d;
    }

    // ── Load payments via AJAX ──────────────────────────────────────────
    function loadPayments() {
        if (!navigator.onLine) return;
        document.getElementById('skeletonLoader').style.display = 'block';
        document.getElementById('dataSection').style.display    = 'none';
        document.getElementById('summaryBar').style.display     = 'none';

        $.ajax({
            url: 'list.php?action=getPayments',
            method: 'GET',
            dataType: 'json',
            success: function(response) {
                document.getElementById('skeletonLoader').style.display = 'none';

                if (response.success) {
                    var newJson = JSON.stringify(response.data || []);
                    var newCurrency = response.currency || '';
                    if (newJson === lastPaymentsJson && currency === newCurrency) {
                        // Data hasn't changed, but we must restore visibility that we hid at the start
                        document.getElementById('dataSection').style.display = 'block';
                        if (paymentsData.length > 0) document.getElementById('summaryBar').style.display = 'flex';
                        return;
                    }
                    lastPaymentsJson = newJson;
                    
                    paymentsData = response.data;
                    currency     = newCurrency;
                    document.getElementById('dataSection').style.display = 'block';
                    updateSummaryBar(paymentsData, currency);
                    renderHistoryCards(paymentsData);
                } else {
                    Swal.fire({ icon: 'error', title: 'Error', text: response.message || 'Failed to load payments' });
                }
            },
            error: function(xhr, status, error) {
                document.getElementById('skeletonLoader').style.display = 'none';
                if (xhr.status === 0) return;
                console.error('AJAX Error:', error);
                Swal.fire({ icon: 'error', title: 'Connection Error', text: 'Could not connect to server.' });
            }
        });
    }

    // ── Summary bar ─────────────────────────────────────────────────────
    function updateSummaryBar(data, cur) {
        var paidRows = data.filter(function(r) { return r.payment_status === 'paid'; });
        var total    = data.length;
        var sumAmt   = paidRows.reduce(function(acc, r) { return acc + Number(r.amount || 0); }, 0);

        document.getElementById('sumCount').textContent  = paidRows.length + ' paid (' + total + ' total)';
        document.getElementById('sumAmount').textContent = cur + ' ' + sumAmt.toLocaleString('en', { minimumFractionDigits: 2, maximumFractionDigits: 2 });

        document.getElementById('summaryBar').style.display = 'flex';
    }

    // ── Render Cards ────────────────────────────────────────────────────
    function renderHistoryCards(data) {
        var grid = document.getElementById('historyGrid');
        if (!grid) return;
        grid.innerHTML = '';
        if (data.length === 0) {
            grid.innerHTML = '<div style="grid-column: 1 / -1; padding: 40px; text-align: center; color: #64748b;">No records found.</div>';
            return;
        }

        var html = data.map(function(row) {
            var valStatus = row.payment_status || 'pending';
            var cls = 'status-pill ';
            var amtStyle = 'color:#64748b;';
            var statusLabel = valStatus;
            if (valStatus === 'paid') {
                cls += 'status-active';
                amtStyle = 'color:#10b981;';
                statusLabel = 'Paid';
            } else if (valStatus === 'awaiting_verification') {
                cls += 'status-paused';
                amtStyle = 'color:#d97706;';
                statusLabel = 'Awaiting Verification';
            } else if (valStatus === 'pending') {
                cls += 'status-paused';
                amtStyle = 'color:#64748b;';
                statusLabel = 'Not Paid (Pending)';
            } else if (valStatus === 'failed') {
                cls += 'status-canceled';
                amtStyle = 'color:#dc2626;text-decoration:line-through;';
                statusLabel = 'Failed / Unpaid';
            } else if (valStatus === 'refunded') {
                cls += 'status-canceled';
                amtStyle = 'color:#64748b;';
                statusLabel = 'Refunded';
            }

            var btns = '';
            if (IS_ADMIN) {
                btns += '<button class="btn btn-secondary btn-sm" title="Edit Payment" onclick="openEditModal(' + Number(row.payment_id) + ')"><i class="fas fa-edit"></i></button> ';
                if (row.payment_status !== 'paid') {
                    btns += '<button class="btn btn-danger btn-sm js-del-pay" title="Delete Payment" data-pid="' + Number(row.payment_id) + '" data-inv="' + escHtml(row.invoice_no) + '" data-member="' + escHtml(row.member_name) + '"><i class="fas fa-trash"></i></button>';
                }
                if (row.payment_status === 'awaiting_verification' || row.payment_status === 'pending') {
                    btns += ' <button class="btn btn-sm" onclick="verifyPayment(' + Number(row.payment_id) + ')" title="Verify Payment" style="color:#10b981; border:1px solid #10b981;"><i class="fas fa-check-circle"></i></button>';
                }
                if (row.payment_status === 'paid') {
                    btns += ' <button class="btn btn-sm" onclick="refundPayment(' + Number(row.payment_id) + ', ' + Number(row.amount) + ')" title="Refund" style="color:#CC6200; border:1px solid #CC6200;"><i class="fas fa-undo"></i></button>';
                }
            }

            return `
            <div class="plan-card">
                <div class="plan-header">
                    <div>
                        <h3 class="plan-title">${escHtml(row.member_name)}</h3>
                        <div class="plan-meta">
                            <span class="${cls}">${escHtml(statusLabel)}</span>
                            <span>•</span>
                            <span style="color:#FF7A00;">${escHtml(row.invoice_no)}</span>
                        </div>
                    </div>
                </div>

                <div class="plan-stats">
                    <div class="stat-box">
                        <div class="label">Amount</div>
                        <div class="value" style="${amtStyle}">${currency} ${parseFloat(row.amount).toLocaleString('en', { minimumFractionDigits: 0, maximumFractionDigits: 0 })}</div>
                    </div>
                    <div class="stat-box">
                        <div class="label">Method</div>
                        <div class="value" style="font-size: 13px; margin-top: 5px;">${row.payment_method ? escHtml(row.payment_method) : '—'}</div>
                    </div>
                </div>

                <div style="font-size:12px; color:#64748b; margin-bottom: 6px;">
                    <div><i class="fas fa-calendar-alt"></i> Date: ${escHtml(row.payment_date || '—')}</div>
                    <div><i class="fas fa-hashtag"></i> Ref: ${escHtml(row.reference_no || '—')}</div>
                </div>

                <div class="plan-actions" style="grid-template-columns: auto; display: flex; justify-content: flex-end; gap: 8px;">
                    ${btns}
                </div>
            </div>`;
        }).join('');
        grid.innerHTML = html;
        $(grid).off('click', '.js-del-pay').on('click', '.js-del-pay', function() {
            deletePayment(Number(this.dataset.pid), this.dataset.inv || '', this.dataset.member || '');
        });
        
        // Attach filter listeners if not already attached
        if (!window.filtersAttached) {
            $('#filterInvoice, #filterMember').on('keyup', applyFilters);
            $('#filterMethod, #filterDateFrom, #filterDateTo').on('change', applyFilters);
            window.filtersAttached = true;
        }
    }

    // ── Custom filters ──────────────────────────────────────────────────
    function applyFilters() {
        var invoice  = document.getElementById('filterInvoice').value.toLowerCase().trim();
        var member = document.getElementById('filterMember').value.toLowerCase().trim();
        var method   = document.getElementById('filterMethod').value;
        var dateFrom = document.getElementById('filterDateFrom').value;
        var dateTo   = document.getElementById('filterDateTo').value;

        var filtered = paymentsData.filter(function(row) {
            if (invoice && row.invoice_no.toLowerCase().indexOf(invoice) === -1) return false;
            if (member && row.member_name.toLowerCase().indexOf(member) === -1) return false;
            if (method && row.payment_method !== method) return false;

            if (dateFrom || dateTo) {
                var raw = row.payment_date_raw;
                if (raw) {
                    if (dateFrom && raw < dateFrom) return false;
                    if (dateTo   && raw > dateTo)   return false;
                } else {
                    if (dateFrom || dateTo) return false;
                }
            }
            return true;
        });

        renderHistoryCards(filtered);
    }

    function clearFilters() {
        document.getElementById('filterInvoice').value  = '';
        document.getElementById('filterMember').value = '';
        document.getElementById('filterMethod').value   = '';
        document.getElementById('filterDateFrom').value = '';
        document.getElementById('filterDateTo').value   = '';
        applyFilters();
    }

    // ── Load InstallmentsList for modal ───────────────────────────────
    function loadInstallmentsList() {
        if (!navigator.onLine) return;
        $.ajax({
            url: 'list.php?action=getInstallmentsList',
            method: 'GET',
            dataType: 'json',
            success: function(response) {
                if (response.success) {
                    InstallmentsList = response.data;
                    renderSSOptions(InstallmentsList);
                }
            },
            error: function() { /* Silence */ }
        });
    }

    // ── Modal open / close ──────────────────────────────────────────────
    function openAddModal() {
        editMode = false;
        editPaymentId = 0;
        document.getElementById('paymentForm').reset();
        document.getElementById('formPaymentId').value = '';
        document.getElementById('formInstallments').value = '';
        document.getElementById('ssInput').value = '';
        document.getElementById('ssInput').readOnly = false;
        document.getElementById('ssInput').style.background = '#fff';
        document.getElementById('subInfoPreview').style.display = 'none';
        document.getElementById('modalTitle').innerHTML = '<i class="fas fa-money-bill-wave"></i> Add Payment';
        document.getElementById('formSubmitBtn').innerHTML = '<i class="fas fa-save"></i> Save Payment';
        setDefaultDate();
        renderSSOptions(InstallmentsList);

        document.getElementById('paymentModal').classList.add('active');
    }

    function closeModal() {
        document.getElementById('paymentModal').classList.remove('active');
        document.getElementById('ssDropdown').classList.remove('open');
    }

    // Close on overlay click
    document.getElementById('paymentModal').addEventListener('click', function(e) {
        if (e.target === this) closeModal();
    });

    // Close dropdown when clicking outside
    document.addEventListener('click', function(e) {
        var wrapper = document.getElementById('ssWrapper');
        if (wrapper && !wrapper.contains(e.target)) {
            document.getElementById('ssDropdown').classList.remove('open');
        }
    });

    // ── Searchable select ───────────────────────────────────────────────
    function renderSSOptions(list, searchTerm) {
        var dropdown = document.getElementById('ssDropdown');
        dropdown.innerHTML = '';

        var term = (searchTerm || '').toLowerCase().trim();
        var filtered = list.filter(function(s) {
            var text = ((s.invoice_no || '') + ' ' + s.member_name).toLowerCase();
            return !term || text.indexOf(term) !== -1;
        });

        if (filtered.length === 0) {
            var no = document.createElement('div');
            no.className = 'ss-option no-result';
            no.textContent = 'No installments found';
            dropdown.appendChild(no);
            return;
        }

        filtered.forEach(function(s) {
            var opt = document.createElement('div');
            opt.className = 'ss-option';
            opt.textContent = (s.invoice_no ? s.invoice_no + ' — ' : '') + s.member_name;
            opt.dataset.sl = s.sl;
            opt.dataset.label = (s.invoice_no ? s.invoice_no + ' — ' : '') + s.member_name;
            opt.dataset.total = s.total_amount;
            opt.addEventListener('click', function() {
                selectSSOption(this);
            });
            dropdown.appendChild(opt);
        });
    }

    function selectSSOption(el) {
        document.getElementById('ssInput').value            = el.dataset.label;
        document.getElementById('formInstallments').value = el.dataset.sl;
        document.getElementById('ssDropdown').classList.remove('open');

        // Show installment info preview
        var preview = document.getElementById('subInfoPreview');
        preview.innerHTML = '<i class="fas fa-info-circle" style="color:#FF7A00;"></i> ' +
            '<strong>' + escHtml(el.dataset.label) + '</strong>' +
            ' &nbsp;|&nbsp; Total Amount: <strong>' + currency + ' ' +
            parseFloat(el.dataset.total).toLocaleString('en', { minimumFractionDigits: 2, maximumFractionDigits: 2 }) + '</strong>';
        preview.style.display = 'block';
    }

    function openSSDropdown() {
        document.getElementById('ssDropdown').classList.add('open');
        filterSSOptions();
    }

    function filterSSOptions() {
        var term = document.getElementById('ssInput').value;
        renderSSOptions(InstallmentsList, term);
        document.getElementById('ssDropdown').classList.add('open');
    }

    // ── Open edit modal ────────────────────────────────────────────────
    function openEditModal(paymentId) {
        var row = paymentsData.find(function(p) { return p.payment_id === paymentId; });
        if (!row) { Swal.fire({ icon: 'error', title: 'Error', text: 'Payment not found' }); return; }

        editMode = true;
        editPaymentId = paymentId;

        document.getElementById('paymentForm').reset();
        document.getElementById('formPaymentId').value = paymentId;
        document.getElementById('formInstallments').value = row.plan_id;

        // installment field readonly in edit mode
        var label = (row.invoice_no ? row.invoice_no + ' — ' : '') + row.member_name;
        document.getElementById('ssInput').value = label;
        document.getElementById('ssInput').readOnly = true;
        document.getElementById('ssInput').style.background = '#f0f0f0';
        document.getElementById('ssDropdown').classList.remove('open');

        // show preview
        var preview = document.getElementById('subInfoPreview');
        preview.innerHTML = '<i class="fas fa-info-circle" style="color:#FF7A00;"></i> ' +
            '<strong>' + escHtml(label) + '</strong>' +
            ' &nbsp;|&nbsp; Total Amount: <strong>' + currency + ' ' +
            parseFloat(row.total_amount).toLocaleString('en', { minimumFractionDigits: 2, maximumFractionDigits: 2 }) + '</strong>';
        preview.style.display = 'block';

        // fill fields
        document.getElementById('formAmount').value = row.amount;
        document.getElementById('formMethod').value = row.payment_method || '';
        document.getElementById('formPaymentDate').value = row.payment_date_raw || '';
        document.getElementById('formReferenceNo').value = row.reference_no || '';
        document.getElementById('formNotes').value = row.notes || '';

        document.getElementById('modalTitle').innerHTML = '<i class="fas fa-edit"></i> Edit Payment';
        document.getElementById('formSubmitBtn').innerHTML = '<i class="fas fa-save"></i> Update Payment';

        document.getElementById('paymentModal').classList.add('active');
    }

    // ── Form submit ─────────────────────────────────────────────────────
    document.getElementById('paymentForm').addEventListener('submit', function(e) {
        e.preventDefault();

        if (!editMode) {
            var sl = document.getElementById('formInstallments').value;
            if (!sl) {
                Swal.fire({ icon: 'warning', title: 'Required', text: 'Please select a installment.' });
                return;
            }
        }

        var formData = new FormData(this);
        var action = editMode ? 'editPayment' : 'addPayment';

        Swal.fire({
            title: editMode ? 'Updating...' : 'Saving...',
            allowOutsideClick: false,
            didOpen: function() { Swal.showLoading(); }
        });

        $.ajax({
            url: '?action=' + action,
            method: 'POST',
            data: formData,
            processData: false,
            contentType: false,
            dataType: 'json',
            success: function(response) {
                if (response.success) {
                    Swal.fire({
                        icon: 'success',
                        title: 'Success!',
                        text: response.message,
                        timer: 2500,
                        showConfirmButton: false
                    });
                    closeModal();
                    setTimeout(function() { loadPayments(); }, 100);
                } else {
                    Swal.fire({ icon: 'error', title: 'Error', text: response.message });
                }
            },
            error: function(xhr, status, error) {
                console.error('AJAX Error:', error);
                Swal.fire({ icon: 'error', title: 'Error', text: 'Connection error: ' + error });
            }
        });
    });

    // ── Delete payment ──────────────────────────────────────────────────
    function deletePayment(paymentId, invoiceNo, memberName) {
        if (!navigator.onLine) return;
        Swal.fire({
            icon: 'warning',
            title: 'Delete Payment?',
            html: 'Invoice: <strong>' + escHtml(invoiceNo) + '</strong><br>Member: <strong>' + escHtml(memberName) + '</strong><br><br>This will recalculate the installment payment status.',
            showCancelButton: true,
            confirmButtonColor: '#CC6200',
            confirmButtonText: 'Delete',
            cancelButtonText: 'Cancel'
        }).then(function(result) {
            if (!result.isConfirmed) return;

            Swal.fire({
                title: 'Deleting...',
                allowOutsideClick: false,
                didOpen: function() { Swal.showLoading(); }
            });

            var formData = new FormData();
            formData.append('payment_id', paymentId);

            $.ajax({
                url: 'list.php?action=deletePayment',
                method: 'POST',
                data: formData,
                processData: false,
                contentType: false,
                dataType: 'json',
                success: function(response) {
                    if (response.success) {
                        Swal.fire({
                            icon: 'success',
                            text: response.message,
                            timer: 2500,
                            showConfirmButton: false
                        });
                        setTimeout(function() { loadPayments(); }, 100);
                    } else {
                        Swal.fire({ icon: 'error', title: 'Error', text: response.message });
                    }
                },
                error: function(xhr, status, error) {
                    if (xhr.status === 0) return;
                    console.error('AJAX Error:', error);
                    Swal.fire({ icon: 'error', title: 'Error', text: 'Connection error: ' + error });
                }
            });
        });
    }

    // ── Admin verification for offline cash ──────────────────────────────
    function verifyPayment(paymentId) {
        Swal.fire({
            title: 'Verify Payment?',
            text: "Are you sure you want to verify this offline cash payment? This will also activate the installment plan.",
            icon: 'question',
            showCancelButton: true,
            confirmButtonColor: '#10b981',
            cancelButtonColor: '#64748b',
            confirmButtonText: 'Yes, Verify It!'
        }).then((result) => {
            if (result.isConfirmed) {
                $.ajax({
                    url: '?action=verifyPayment',
                    method: 'POST',
                    data: { payment_id: paymentId },
                    dataType: 'json',
                    success: function(response) {
                        if (response.success) {
                            Swal.fire('Verified!', response.message, 'success');
                            loadPayments();
                        } else {
                            Swal.fire('Error', response.message, 'error');
                        }
                    },
                    error: function() {
                        Swal.fire('Error', 'Server communication failed', 'error');
                    }
                });
            }
        });
    }

    function refundPayment(paymentId, maxAmount) {
        Swal.fire({
            title: 'Issue Refund',
            html:
                '<div style="text-align:left;">' +
                '<label style="font-weight:600;font-size:13px;">Refund Amount *</label>' +
                '<input type="number" id="swalRefundAmt" class="swal2-input" value="' + maxAmount + '" min="0.01" step="0.01" style="font-size:16px;">' +
                '<label style="font-weight:600;font-size:13px;">Reason</label>' +
                '<textarea id="swalRefundReason" class="swal2-textarea" placeholder="Reason for refund..." style="font-size:16px;"></textarea>' +
                '</div>',
            showCancelButton: true,
            confirmButtonText: '<i class="fas fa-undo"></i> Process Refund',
            confirmButtonColor: '#CC6200',
            cancelButtonText: 'Cancel',
            focusConfirm: false,
            preConfirm: function() {
                var amt = parseFloat(document.getElementById('swalRefundAmt').value);
                var reason = document.getElementById('swalRefundReason').value.trim();
                if (!amt || amt <= 0) {
                    Swal.showValidationMessage('Enter a valid refund amount');
                    return false;
                }
                if (amt > maxAmount) {
                    Swal.showValidationMessage('Amount cannot exceed ' + maxAmount.toFixed(2));
                    return false;
                }
                return { amount: amt, reason: reason };
            }
        }).then(function(result) {
            if (!result.isConfirmed) return;

            Swal.fire({ title: 'Processing refund...', allowOutsideClick: false, didOpen: function() { Swal.showLoading(); } });

            var fd = new FormData();
            fd.append('payment_id', paymentId);
            fd.append('refund_amount', result.value.amount);
            fd.append('reason', result.value.reason);

            $.ajax({
                url: '?action=refundPayment',
                method: 'POST',
                data: fd,
                processData: false,
                contentType: false,
                dataType: 'json',
                success: function(res) {
                    if (res.success) {
                        Swal.fire({ icon: 'success', title: 'Refunded', text: res.message, timer: 2500, showConfirmButton: false });
                        setTimeout(function() { loadPayments(); loadRefunds(); }, 100);
                    } else {
                        Swal.fire({ icon: 'error', title: 'Error', text: res.message });
                    }
                },
                error: function(xhr, status, err) {
                    Swal.fire({ icon: 'error', title: 'Error', text: 'Connection error: ' + err });
                }
            });
        });
    }

    // ── Load refunds ────────────────────────────────────────────────────
    function loadRefunds() {
        $.ajax({
            url: '?action=getRefunds',
            method: 'GET',
            dataType: 'json',
            success: function(res) {
                if (res.success) {
                    refundsData = res.data;
                    if (refundsData.length > 0) {
                        document.getElementById('refundSection').style.display = 'block';
                        initRefundsTable(refundsData, res.currency || currency);
                    } else {
                        document.getElementById('refundSection').style.display = 'none';
                    }
                }
            },
            error: function() { /* silent */ }
        });
    }

    function initRefundsTable(data, cur) {
        var table = $('#refundsTable');
        table.empty();

        var html = '<thead><tr>' +
            '<th>Refund ID</th>' +
            '<th>Invoice No</th>' +
            '<th>Member</th>' +
            '<th>Original Payment</th>' +
            '<th>Refund Amount</th>' +
            '<th>Reason</th>' +
            '<th>Refunded By</th>' +
            '<th>Date</th>' +
            '</tr></thead><tbody>';

        if (data.length === 0) {
            html += '<tr><td colspan="8" style="text-align:center;">No refunds found</td></tr>';
        } else {
            data.forEach(function(row) {
                html += '<tr>' +
                    '<td>' + escHtml(row.refund_id) + '</td>' +
                    '<td>' + escHtml(row.invoice_no) + '</td>' +
                    '<td>' + escHtml(row.member_name) + '</td>' +
                    '<td>' + cur + ' ' + parseFloat(row.original_payment).toLocaleString('en', { minimumFractionDigits: 2, maximumFractionDigits: 2 }) + '</td>' +
                    '<td><strong style="color:#CC6200;">' + cur + ' ' + parseFloat(row.refund_amount).toLocaleString('en', { minimumFractionDigits: 2, maximumFractionDigits: 2 }) + '</strong></td>' +
                    '<td>' + (row.reason ? escHtml(row.reason) : '<span style="color:#aaa;">—</span>') + '</td>' +
                    '<td>' + (row.refunded_by_name ? escHtml(row.refunded_by_name) : '<span style="color:#aaa;">—</span>') + '</td>' +
                    '<td>' + escHtml(row.created_at) + '</td>' +
                    '</tr>';
            });
        }
        html += '</tbody>';
        table.html(html);
    }

    // ── Import CSV ───────────────────────────────────────────────────────
    <?php if (hasPermission('view_dashboard_admin')): ?>
    function openImportModal() {
        document.getElementById('importFile').value = '';
        document.getElementById('importResult').style.display = 'none';
        document.getElementById('importResult').innerHTML = '';
        document.getElementById('importBtn').disabled = false;
        document.getElementById('importBtn').innerHTML = '<i class="fas fa-upload"></i> Import';
        document.getElementById('importModal').classList.add('active');
    }

    function closeImportModal() {
        document.getElementById('importModal').classList.remove('active');
    }

    document.getElementById('importModal').addEventListener('click', function(e) {
        if (e.target === this) closeImportModal();
    });

    function submitImport() {
        var fileInput = document.getElementById('importFile');
        if (!fileInput.files.length) {
            Swal.fire({ icon: 'warning', text: 'Please select a CSV file' });
            return;
        }
        if (!fileInput.files[0].name.toLowerCase().endsWith('.csv')) {
            Swal.fire({ icon: 'warning', text: 'Only .csv files allowed' });
            return;
        }

        var formData = new FormData();
        formData.append('action', 'importPayments');
        formData.append('csv_file', fileInput.files[0]);

        var btn = document.getElementById('importBtn');
        btn.disabled = true;
        btn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Importing...';

        $.ajax({
            url: window.location.pathname,
            method: 'POST',
            data: formData,
            processData: false,
            contentType: false,
            dataType: 'json',
            success: function(r) {
                btn.disabled = false;
                btn.innerHTML = '<i class="fas fa-upload"></i> Import';
                var resDiv = document.getElementById('importResult');

                if (r.success) {
                    var html = '<div style="background:#FFE8D1;border:1px solid #FFCC99;border-radius:4px;padding:14px 16px;font-size:13px;">';
                    html += '<div style="font-weight:600;color:#7A3B00;margin-bottom:6px;"><i class="fas fa-check-circle"></i> Import Complete</div>';
                    html += '<div style="color:#7A3B00;">' + escHtml(r.message) + '</div>';
                    if (r.errors && r.errors > 0) {
                        html += '<div style="margin-top:6px;color:#7A3B00;font-size:12px;">' + r.errors + ' row(s) had errors and were skipped</div>';
                    }
                    html += '</div>';
                    resDiv.innerHTML = html;
                    resDiv.style.display = '';
                    if (r.imported > 0) { loadPayments(); loadRefunds(); }
                } else {
                    var html = '<div style="background:#FFE8D1;border:1px solid #FFCC99;border-radius:4px;padding:14px 16px;font-size:13px;">';
                    html += '<div style="font-weight:600;color:#7A3B00;"><i class="fas fa-exclamation-circle"></i> ' + escHtml(r.message) + '</div>';
                    html += '</div>';
                    resDiv.innerHTML = html;
                    resDiv.style.display = '';
                }
            },
            error: function() {
                btn.disabled = false;
                btn.innerHTML = '<i class="fas fa-upload"></i> Import';
                Swal.fire({ icon: 'error', title: 'Error', text: 'Connection error' });
            }
        });
    }
    <?php endif; ?>

    // ── Utility ─────────────────────────────────────────────────────────
    function escHtml(str) {
        if (!str) return '';
        return String(str)
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#39;');
    }
    </script>
</body>
</html>
