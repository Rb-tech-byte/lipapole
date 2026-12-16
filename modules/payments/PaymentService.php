<?php
/**
 * Payment Module Service
 */

namespace Modules\Payments;

use Core\Database;
use Core\Middleware\OwnershipValidator;
use Core\Helpers\ErrorHelper;

class PaymentService {
    /**
     * Fetch payments with optional filters.
     * Customers see only their own payments.
     */
    public function getPayments($filters = []) {
        $db = Database::getInstance();
        $conn = $db->getConnection();
        
        $sql = "SELECT p.*, s.plan_id, u.full_name as member_name 
                FROM installment_plan_payments p
                LEFT JOIN installment_plans s ON p.plan_id = s.plan_id
                LEFT JOIN users u ON s.user_id = u.user_id
                WHERE 1=1";
        $params = [];
        $types = '';
        
        if (!empty($filters['status'])) {
            $sql .= " AND p.payment_status = ?";
            $params[] = $filters['status'];
            $types .= 's';
        }
        
        if (!OwnershipValidator::isElevated()) {
            $sql .= " AND s.user_id = ?";
            $params[] = (int)($_SESSION['user_id'] ?? 0);
            $types .= 'i';
        }
        
        $sql .= " ORDER BY p.paid_at DESC";
        $res = empty($params) ? $db->query($sql) : $db->query($sql, $params, $types);
        
        $payments = [];
        while ($row = $res->fetch_assoc()) {
            $payments[] = $row;
        }
        return $payments;
    }

    /**
     * Get a single payment with ownership enforcement.
     */
    public function getPayment($paymentId) {
        $db = Database::getInstance();
        $sql = "SELECT p.*, s.user_id AS plan_owner
                FROM installment_plan_payments p
                LEFT JOIN installment_plans s ON p.plan_id = s.plan_id
                WHERE p.payment_id = ?";
        $params = [$paymentId];
        $types = 'i';

        if (!OwnershipValidator::isElevated()) {
            $sql .= " AND (s.user_id = ? OR p.paid_by = ?)";
            $uid = (int)($_SESSION['user_id'] ?? 0);
            $params[] = $uid;
            $params[] = $uid;
            $types .= 'ii';
        }

        $res = $db->query($sql, $params, $types);
        return $res->fetch_assoc();
    }

    /**
     * Add a new installment payment
     */
    public function addPayment($data) {
        $db = Database::getInstance();
        $conn = $db->getConnection();
        
        $planId = (int)($data['plan_id'] ?? 0);
        $amount = round((float)($data['amount'] ?? 0), 2);
        $method = trim((string)($data['method'] ?? 'Manual'));
        $reference = trim((string)($data['reference'] ?? ''));
        $notes = trim((string)($data['notes'] ?? ''));
        $userId = (int)($data['user_id'] ?? ($_SESSION['user_id'] ?? 0));
        $date = $data['date'] ?? date('Y-m-d H:i:s');

        if ($planId <= 0 || $amount <= 0) {
            return ['success' => false, 'message' => 'Valid plan ID and positive payment amount are required'];
        }
        if (!OwnershipValidator::ownsPlan($planId)) {
            return ['success' => false, 'message' => 'Permission denied for this installment plan'];
        }
        
        $isSelcom = ($method === 'Selcom');
        $defaultStatus = $isSelcom ? 'pending' : 'awaiting_verification';
        $status = $data['status'] ?? $defaultStatus;
        
        $allowedStatuses = ['pending', 'paid', 'failed', 'refunded', 'awaiting_verification'];
        if (!in_array($status, $allowedStatuses, true)) {
            $status = $defaultStatus;
        }
        if (!OwnershipValidator::isAdmin() && $status === 'paid') {
            $status = 'awaiting_verification';
        }

        $conn->begin_transaction();
        try {
            $planStmt = $conn->prepare("SELECT plan_id, total_amount, initial_deposit_amount, plan_status FROM installment_plans WHERE plan_id = ? FOR UPDATE");
            $planStmt->bind_param("i", $planId);
            $planStmt->execute();
            $plan = $planStmt->get_result()->fetch_assoc();
            $planStmt->close();

            if (!$plan) {
                $conn->rollback();
                return ['success' => false, 'message' => 'Installment plan not found'];
            }
            if (in_array($plan['plan_status'], ['canceled', 'completed'], true)) {
                $conn->rollback();
                return ['success' => false, 'message' => 'Cannot add payments to a ' . $plan['plan_status'] . ' plan'];
            }

            $sumStmt = $conn->prepare("SELECT COALESCE(SUM(amount - COALESCE(refunded_amount, 0)), 0) AS paid_total FROM installment_plan_payments WHERE plan_id = ? AND payment_status = 'paid'");
            $sumStmt->bind_param("i", $planId);
            $sumStmt->execute();
            $paidTotal = (float)($sumStmt->get_result()->fetch_assoc()['paid_total'] ?? 0);
            $sumStmt->close();

            $remaining = max(0.0, round((float)$plan['total_amount'] - $paidTotal, 2));
            if ($amount > $remaining + 0.01) {
                $conn->rollback();
                return ['success' => false, 'message' => 'Amount exceeds remaining plan balance (' . number_format($remaining, 2) . ')'];
            }

            $verifiedBy = ($status === 'paid') ? (int)($_SESSION['user_id'] ?? $userId) : null;
            $verifiedAt = ($status === 'paid') ? date('Y-m-d H:i:s') : null;
            $refVal = $reference !== '' ? $reference : null;

            $sql = "INSERT INTO installment_plan_payments (plan_id, amount, payment_method, payment_reference, payment_status, paid_by, paid_at, notes, verified_by, verified_at) 
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)";
            $stmt = $conn->prepare($sql);
            $stmt->bind_param("idsssissis", $planId, $amount, $method, $refVal, $status, $userId, $date, $notes, $verifiedBy, $verifiedAt);

            if (!$stmt->execute()) {
                $err = $stmt->error;
                $stmt->close();
                throw new \Exception('Failed to insert payment: ' . $err);
            }
            $paymentId = $conn->insert_id;
            $stmt->close();

            if ($status === 'paid') {
                $this->recalculatePlanStatus($planId);
            }

            \Core\Services\ActivityLogService::logActivity(
                (int)($_SESSION['user_id'] ?? $userId),
                $_SESSION['username'] ?? 'system',
                'Payment Added',
                "Payment of $amount added for Plan ID: $planId. Method: $method. Status: $status"
            );

            $conn->commit();
            return ['success' => true, 'message' => 'Payment recorded successfully', 'payment_id' => $paymentId];
        } catch (\Throwable $e) {
            $conn->rollback();
            return ErrorHelper::logAndRespond($e, 'Payment Recording');
        }
    }

    /**
     * Recalculate plan status (pending / active / completed) from verified paid payments.
     */
    public function recalculatePlanStatus(int $planId): void {
        $conn = Database::getInstance()->getConnection();

        $planStmt = $conn->prepare("SELECT total_amount, initial_deposit_amount, plan_status, end_date FROM installment_plans WHERE plan_id = ? FOR UPDATE");
        if (!$planStmt) return;
        $planStmt->bind_param("i", $planId);
        $planStmt->execute();
        $plan = $planStmt->get_result()->fetch_assoc();
        $planStmt->close();

        if (!$plan || $plan['plan_status'] === 'canceled') return;

        $payStmt = $conn->prepare("SELECT COALESCE(SUM(amount - COALESCE(refunded_amount, 0)), 0) FROM installment_plan_payments WHERE plan_id = ? AND payment_status = 'paid'");
        if (!$payStmt) return;
        $payStmt->bind_param("i", $planId);
        $payStmt->execute();
        $paid = 0.0;
        $payStmt->bind_result($paid);
        $payStmt->fetch();
        $payStmt->close();

        $paid = round((float)$paid, 2);
        $total = round((float)$plan['total_amount'], 2);
        $deposit = round((float)$plan['initial_deposit_amount'], 2);

        if ($total > 0 && $paid >= ($total - 0.01)) {
            $stmt = $conn->prepare("UPDATE installment_plans SET plan_status = 'completed', completed_at = COALESCE(completed_at, NOW()) WHERE plan_id = ?");
            if ($stmt) {
                $stmt->bind_param("i", $planId);
                $stmt->execute();
                $stmt->close();
            }
        } elseif ($paid >= max(0.0, $deposit - 0.01) && $paid > 0) {
            $nextStatus = (strtotime($plan['end_date']) < strtotime(date('Y-m-d'))) ? 'expired' : 'active';
            $stmt = $conn->prepare("UPDATE installment_plans SET plan_status = ?, activated_at = COALESCE(activated_at, NOW()), completed_at = NULL WHERE plan_id = ?");
            if ($stmt) {
                $stmt->bind_param("si", $nextStatus, $planId);
                $stmt->execute();
                $stmt->close();
            }
        } elseif ($plan['plan_status'] === 'completed' || $plan['plan_status'] === 'active') {
            $stmt = $conn->prepare("UPDATE installment_plans SET plan_status = 'pending', completed_at = NULL WHERE plan_id = ?");
            if ($stmt) {
                $stmt->bind_param("i", $planId);
                $stmt->execute();
                $stmt->close();
            }
        }
    }

    /**
     * Auto-complete a plan if fully paid
     */
    private function autoCompletePlan($planId) {
        $this->recalculatePlanStatus((int)$planId);
    }

    /**
     * Verify a pending payment
     */
    public function verifyPayment($paymentId) {
        $conn = Database::getInstance()->getConnection();
        $conn->begin_transaction();
        try {
            $infoStmt = $conn->prepare(
                "SELECT ipp.plan_id, ipp.amount, ipp.payment_status, ip.plan_status
                 FROM installment_plan_payments ipp
                 JOIN installment_plans ip ON ip.plan_id = ipp.plan_id
                 WHERE ipp.payment_id = ? FOR UPDATE"
            );
            $infoStmt->bind_param("i", $paymentId);
            $infoStmt->execute();
            $payment = $infoStmt->get_result()->fetch_assoc();
            $infoStmt->close();

            if (!$payment) {
                $conn->rollback();
                return ['success' => false, 'message' => 'Payment not found'];
            }
            if ($payment['plan_status'] === 'canceled') {
                $conn->rollback();
                return ['success' => false, 'message' => 'Cannot verify payment for a canceled plan'];
            }
            if (!in_array($payment['payment_status'], ['awaiting_verification', 'pending'], true)) {
                $conn->rollback();
                return ['success' => false, 'message' => 'Payment already processed (' . $payment['payment_status'] . ')'];
            }

            $verifierId = (int)($_SESSION['user_id'] ?? 0);
            $sql = "UPDATE installment_plan_payments SET payment_status = 'paid', verified_at = NOW(), verified_by = ? WHERE payment_id = ? AND payment_status IN ('awaiting_verification', 'pending')";
            $stmt = $conn->prepare($sql);
            $stmt->bind_param("ii", $verifierId, $paymentId);
            $stmt->execute();
            $affected = $stmt->affected_rows;
            $stmt->close();

            if ($affected > 0) {
                $this->recalculatePlanStatus((int)$payment['plan_id']);
                $conn->commit();
                (new \Core\Services\ReceiptService($conn))->generateInstallmentReceipt((int)$paymentId);
                \Core\Services\ActivityLogService::logActivity(
                    $verifierId,
                    $_SESSION['username'] ?? 'admin',
                    'Payment Verified',
                    "Verified payment #$paymentId for plan #" . $payment['plan_id']
                );
                return ['success' => true, 'message' => 'Payment verified successfully'];
            }

            $conn->rollback();
            return ['success' => false, 'message' => 'Payment already verified or not found'];
        } catch (\Throwable $e) {
            $conn->rollback();
            return ErrorHelper::logAndRespond($e, 'Payment Verification');
        }
    }

    /**
     * Delete a payment (Admin only, enforced by middleware).
     * Blocks deletion of verified paid payments.
     */
    public function deletePayment($paymentId) {
        if (!OwnershipValidator::isAdmin()) {
            return ['success' => false, 'message' => 'Admin access required.'];
        }

        $conn = Database::getInstance()->getConnection();
        $conn->begin_transaction();
        
        try {
            $selStmt = $conn->prepare("SELECT plan_id, amount, payment_status FROM installment_plan_payments WHERE payment_id = ? FOR UPDATE");
            $selStmt->bind_param("i", $paymentId);
            $selStmt->execute();
            $payment = $selStmt->get_result()->fetch_assoc();
            $selStmt->close();
            
            if (!$payment) {
                $conn->rollback();
                return ['success' => false, 'message' => 'Payment record not found.'];
            }
            if ($payment['payment_status'] === 'paid') {
                $conn->rollback();
                return ['success' => false, 'message' => 'Verified paid payments cannot be deleted. Please process a refund instead.'];
            }

            $rcpDel = $conn->prepare("DELETE FROM receipts WHERE payment_id = ?");
            $rcpDel->bind_param("i", $paymentId);
            $rcpDel->execute();
            $rcpDel->close();

            $delStmt = $conn->prepare("DELETE FROM installment_plan_payments WHERE payment_id = ?");
            $delStmt->bind_param("i", $paymentId);
            $delStmt->execute();
            $delStmt->close();

            $this->recalculatePlanStatus((int)$payment['plan_id']);
            
            \Core\Services\ActivityLogService::logActivity(
                (int)($_SESSION['user_id'] ?? 0),
                $_SESSION['username'] ?? 'admin',
                'Payment Deleted',
                "Deleted payment ID: $paymentId of amount " . $payment['amount'] . " for Plan ID: " . $payment['plan_id']
            );
            
            $conn->commit();
            return ['success' => true, 'message' => 'Payment deleted successfully.'];
        } catch (\Throwable $e) {
            $conn->rollback();
            return ErrorHelper::logAndRespond($e, 'Payment Deletion');
        }
    }

    /**
     * Bulk delete non-paid payments (Admin only).
     */
    public function bulkDeletePayments($ids) {
        if (!OwnershipValidator::isAdmin()) {
            return ['success' => false, 'message' => 'Admin access required.'];
        }
        $cleanIds = array_values(array_unique(array_filter(array_map('intval', is_array($ids) ? $ids : []), fn($id) => $id > 0)));
        if (empty($cleanIds)) {
            return ['success' => false, 'message' => 'No valid payments selected.'];
        }

        $conn = Database::getInstance()->getConnection();
        $conn->begin_transaction();
        
        try {
            $placeholders = implode(',', array_fill(0, count($cleanIds), '?'));
            $types = str_repeat('i', count($cleanIds));

            $chkStmt = $conn->prepare("SELECT COUNT(*) AS paid_cnt FROM installment_plan_payments WHERE payment_id IN ($placeholders) AND payment_status = 'paid'");
            $chkStmt->bind_param($types, ...$cleanIds);
            $chkStmt->execute();
            $paidCnt = (int)($chkStmt->get_result()->fetch_assoc()['paid_cnt'] ?? 0);
            $chkStmt->close();
            if ($paidCnt > 0) {
                $conn->rollback();
                return ['success' => false, 'message' => 'Selection includes verified paid payments which cannot be deleted. Refund them instead.'];
            }

            $rcpStmt = $conn->prepare("DELETE FROM receipts WHERE payment_id IN ($placeholders)");
            $rcpStmt->bind_param($types, ...$cleanIds);
            $rcpStmt->execute();
            $rcpStmt->close();
            
            $stmt = $conn->prepare("DELETE FROM installment_plan_payments WHERE payment_id IN ($placeholders)");
            $stmt->bind_param($types, ...$cleanIds);
            $stmt->execute();
            $deletedCount = $stmt->affected_rows;
            $stmt->close();
            
            \Core\Services\ActivityLogService::logActivity(
                (int)($_SESSION['user_id'] ?? 0),
                $_SESSION['username'] ?? 'admin',
                'Bulk Delete',
                "Deleted $deletedCount payments. IDs: " . implode(',', $cleanIds)
            );
            
            $conn->commit();
            return ['success' => true, 'message' => $deletedCount . ' payments deleted successfully.'];
        } catch (\Throwable $e) {
            $conn->rollback();
            return ErrorHelper::logAndRespond($e, 'Bulk Payment Deletion');
        }
    }
    /**
     * Update an existing payment (Admin only, enforced by middleware).
     */
    public function updatePayment($paymentId, $data) {
        if (!OwnershipValidator::isAdmin()) {
            return ['success' => false, 'message' => 'Admin access required.'];
        }

        $conn = Database::getInstance()->getConnection();
        
        $oldStmt = $conn->prepare("SELECT plan_id, amount, payment_status FROM installment_plan_payments WHERE payment_id = ?");
        $oldStmt->bind_param("i", $paymentId);
        $oldStmt->execute();
        $oldPayment = $oldStmt->get_result()->fetch_assoc();
        $oldStmt->close();
        
        if (!$oldPayment) {
            return ['success' => false, 'message' => 'Payment record not found.'];
        }
        
        $planId = (int)$oldPayment['plan_id'];
        $amount = isset($data['amount']) ? round((float)$data['amount'], 2) : (float)$oldPayment['amount'];
        if ($amount <= 0) {
            return ['success' => false, 'message' => 'Payment amount must be greater than zero.'];
        }
        $method = $data['method'] ?? null;
        $reference = $data['reference'] ?? null;
        $notes = $data['notes'] ?? null;
        $status = $data['status'] ?? $oldPayment['payment_status'];
        $date = $data['date'] ?? null;
        
        $allowedStatuses = ['pending', 'paid', 'failed', 'refunded', 'awaiting_verification'];
        if (!in_array($status, $allowedStatuses, true)) {
            $status = $oldPayment['payment_status'];
        }

        $conn->begin_transaction();
        try {
            $sql = "UPDATE installment_plan_payments SET 
                    amount = ?, 
                    payment_status = ?";
            $params = [$amount, $status];
            $types = 'ds';
            
            if ($method !== null) {
                $sql .= ", payment_method = ?";
                $params[] = $method;
                $types .= 's';
            }
            if ($reference !== null) {
                $sql .= ", payment_reference = ?";
                $params[] = $reference;
                $types .= 's';
            }
            if ($notes !== null) {
                $sql .= ", notes = ?";
                $params[] = $notes;
                $types .= 's';
            }
            if ($date !== null) {
                $sql .= ", paid_at = ?";
                $params[] = $date;
                $types .= 's';
            }
            
            $sql .= " WHERE payment_id = ?";
            $params[] = $paymentId;
            $types .= 'i';
            
            $stmt = $conn->prepare($sql);
            $stmt->bind_param($types, ...$params);
            $stmt->execute();
            $stmt->close();
            
            $this->recalculatePlanStatus($planId);
            
            \Core\Services\ActivityLogService::logActivity(
                (int)($_SESSION['user_id'] ?? 0),
                $_SESSION['username'] ?? 'admin',
                'Payment Updated',
                "Payment ID: $paymentId updated. Amount: $amount, Status: $status for Plan ID: $planId"
            );
            
            $conn->commit();
            return ['success' => true, 'message' => 'Payment updated successfully.'];
        } catch (\Throwable $e) {
            $conn->rollback();
            return ErrorHelper::logAndRespond($e, 'Payment Update');
        }
    }

    /**
     * Process a full product purchase via OrderService (validating product price from DB).
     */
    public function processFullPayment($data) {
        $conn = Database::getInstance()->getConnection();
        $productId = (int)($data['product_id'] ?? 0);
        if ($productId <= 0) {
            return ['success' => false, 'message' => 'Invalid product ID'];
        }

        $stmt = $conn->prepare("SELECT product_id, selling_price, is_active, is_in_stock FROM products WHERE product_id = ? LIMIT 1");
        $stmt->bind_param("i", $productId);
        $stmt->execute();
        $product = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if (!$product || (int)$product['is_active'] !== 1 || (int)$product['is_in_stock'] !== 1 || (float)$product['selling_price'] <= 0) {
            return ['success' => false, 'message' => 'Product is unavailable for purchase'];
        }

        $orderService = new \Modules\Orders\OrderService();
        return $orderService->createOrder([
            'user_id'    => (int)($data['user_id'] ?? ($_SESSION['user_id'] ?? 0)),
            'product_id' => $productId,
            'amount'     => (float)$product['selling_price'],
            'method'     => $data['method'] ?? 'Offline Cash',
            'phone'      => $data['phone'] ?? ''
        ]);
    }

    /**
     * Generate a receipt/invoice for a payment
     */
    public function generateReceipt($paymentId) {
        if (!OwnershipValidator::ownsPayment((int)$paymentId)) {
            return ['success' => false, 'message' => 'Permission denied'];
        }
        $conn = Database::getInstance()->getConnection();
        $res = (new \Core\Services\ReceiptService($conn))->generateInstallmentReceipt((int)$paymentId);
        if (!empty($res['success'])) {
            \Core\Services\ActivityLogService::logActivity(
                (int)($_SESSION['user_id'] ?? 0),
                $_SESSION['username'] ?? 'user',
                'Document Generated',
                "Receipt generated for payment ID: $paymentId"
            );
        }
        return $res;
    }
}
