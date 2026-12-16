<?php
/**
 * Receipt Generation Service
 * 
 * Handles creation of payment receipts for:
 * - Installment payments
 * - Full order payments
 */

namespace Core\Services;

use Core\Database;

class ReceiptService {
    private \mysqli $conn;
    
    public function __construct(?\mysqli $conn = null) {
        $this->conn = $conn ?: Database::getInstance()->getConnection();
    }
    
    /**
     * Generate a receipt for an installment payment
     */
    public function generateInstallmentReceipt(int $paymentId): array {
        $inTransaction = false;
        try {
            $this->conn->begin_transaction();
            $inTransaction = true;

            // Lock parent payment row to serialize concurrent receipt generation
            $stmt = $this->conn->prepare(
                "SELECT ipp.*, ip.user_id, ip.product_name, ip.total_amount, ip.duration_months,
                        ip.monthly_amount, ip.initial_deposit_amount,
                        u.full_name, u.email, u.phone, u.username
                 FROM installment_plan_payments ipp
                 JOIN installment_plans ip ON ip.plan_id = ipp.plan_id
                 JOIN users u ON u.user_id = ip.user_id
                 WHERE ipp.payment_id = ? AND ipp.payment_status = 'paid'
                 LIMIT 1 FOR UPDATE"
            );
            $stmt->bind_param('i', $paymentId);
            $stmt->execute();
            $payment = $stmt->get_result()->fetch_assoc();
            $stmt->close();

            if (!$payment) {
                $this->conn->rollback();
                return ['success' => false, 'error' => 'Payment not found or not paid'];
            }

            // Check if receipt already exists
            $stmt = $this->conn->prepare("SELECT receipt_id, receipt_number FROM receipts WHERE payment_id = ? LIMIT 1");
            $stmt->bind_param('i', $paymentId);
            $stmt->execute();
            $existing = $stmt->get_result()->fetch_assoc();
            $stmt->close();

            if ($existing) {
                $this->conn->commit();
                return [
                    'success' => true,
                    'receipt_id' => (int)$existing['receipt_id'],
                    'receipt_number' => $existing['receipt_number'],
                    'is_new' => false
                ];
            }

            $receiptNumber = $this->generateReceiptNumber();
            $receiptType = $payment['is_deposit'] ? 'installment_deposit' : 'installment_payment';

            $stmt = $this->conn->prepare(
                "SELECT COALESCE(SUM(amount - COALESCE(refunded_amount, 0)), 0) as total_paid, COUNT(*) as payment_count
                 FROM installment_plan_payments
                 WHERE plan_id = ? AND payment_status = 'paid'"
            );
            $stmt->bind_param('i', $payment['plan_id']);
            $stmt->execute();
            $totals = $stmt->get_result()->fetch_assoc();
            $stmt->close();

            $stmt = $this->conn->prepare(
                "INSERT INTO receipts 
                 (receipt_number, payment_id, plan_id, user_id, amount, receipt_type, generated_by)
                 VALUES (?, ?, ?, ?, ?, ?, ?)"
            );
            $userId = (int)$payment['user_id'];
            $planId = (int)$payment['plan_id'];
            $amount = (float)$payment['amount'];
            $generatedBy = (!empty($payment['verified_by']) && (int)$payment['verified_by'] > 0) ? (int)$payment['verified_by'] : null;

            $stmt->bind_param('siiidsi', $receiptNumber, $paymentId, $planId, $userId, $amount, $receiptType, $generatedBy);
            if (!$stmt->execute()) {
                $err = $stmt->error;
                $stmt->close();
                throw new \RuntimeException('Failed to create receipt: ' . $err);
            }
            $receiptId = $this->conn->insert_id;
            $stmt->close();

            $stmt = $this->conn->prepare("UPDATE installment_plan_payments SET receipt_number = ? WHERE payment_id = ?");
            $stmt->bind_param('si', $receiptNumber, $paymentId);
            $stmt->execute();
            $stmt->close();

            $this->conn->commit();
            $inTransaction = false;

            return [
                'success' => true,
                'receipt_id' => $receiptId,
                'receipt_number' => $receiptNumber,
                'is_new' => true,
                'details' => [
                    'customer_name' => $payment['full_name'],
                    'customer_email' => $payment['email'],
                    'customer_phone' => $payment['phone'],
                    'product_name' => $payment['product_name'],
                    'amount' => $amount,
                    'payment_date' => $payment['paid_at'],
                    'payment_method' => $payment['payment_method'],
                    'transaction_reference' => $payment['transaction_reference'] ?? $payment['selcom_order_id'],
                    'plan_total' => (float)$payment['total_amount'],
                    'total_paid_so_far' => (float)$totals['total_paid'],
                    'payments_made' => (int)$totals['payment_count'],
                    'remaining_balance' => max(0, (float)$payment['total_amount'] - (float)$totals['total_paid'])
                ]
            ];
        } catch (\Throwable $e) {
            if ($inTransaction) {
                $this->conn->rollback();
            }
            return ['success' => false, 'error' => $e->getMessage()];
        }
    }
    
    /**
     * Get receipt by ID or number
     */
    public function getReceipt($identifier): ?array {
        $isId = is_numeric($identifier);
        $field = $isId ? 'receipt_id' : 'receipt_number';
        $type = $isId ? 'i' : 's';
        $val = $isId ? (int)$identifier : (string)$identifier;
        
        $stmt = $this->conn->prepare(
            "SELECT r.*, u.full_name as customer_name, u.email as customer_email, u.phone as customer_phone,
                    COALESCE(ip.product_name, o.product_name) AS product_name
             FROM receipts r
             LEFT JOIN users u ON u.user_id = r.user_id
             LEFT JOIN installment_plans ip ON ip.plan_id = r.plan_id
             LEFT JOIN orders o ON o.order_id = r.order_id
             WHERE r.{$field} = ?
             LIMIT 1"
        );
        $stmt->bind_param($type, $val);
        $stmt->execute();
        $result = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        
        return $result ?: null;
    }
    
    /**
     * Get all receipts for a user
     */
    public function getUserReceipts(int $userId): array {
        $stmt = $this->conn->prepare(
            "SELECT r.*, COALESCE(ip.product_name, o.product_name) AS product_name
             FROM receipts r
             LEFT JOIN installment_plans ip ON ip.plan_id = r.plan_id
             LEFT JOIN orders o ON o.order_id = r.order_id
             WHERE r.user_id = ?
             ORDER BY r.generated_at DESC"
        );
        $stmt->bind_param('i', $userId);
        $stmt->execute();
        $result = $stmt->get_result();
        
        $receipts = [];
        while ($row = $result->fetch_assoc()) {
            $receipts[] = $row;
        }
        $stmt->close();
        
        return $receipts;
    }
    
    /**
     * Generate receipt number
     */
    private function generateReceiptNumber(): string {
        $prefix = 'RCP';
        $date = date('Ymd');
        $random = strtoupper(substr(bin2hex(random_bytes(3)), 0, 6));
        return "{$prefix}-{$date}-{$random}";
    }
}
