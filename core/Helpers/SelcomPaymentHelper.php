<?php
/**
 * Enhanced Selcom Payment Helper
 * 
 * Provides utility functions for creating and managing Selcom payments
 * for installment plans and direct orders.
 */

namespace Core\Helpers;

use Core\Database;
use Core\SelcomService;

class SelcomPaymentHelper {
    
    private static ?\mysqli $conn = null;
    
    /**
     * Get database connection
     */
    private static function getConnection(): \mysqli {
        if (self::$conn === null) {
            self::$conn = Database::getInstance()->getConnection();
        }
        return self::$conn;
    }

    /**
     * Generate a unique order reference for installment payments
     */
    public static function generateInstallmentOrderRef(int $planId, int $paymentId): string {
        $prefix = 'INST';
        $date = date('Ymd');
        $random = strtoupper(substr(bin2hex(random_bytes(4)), 0, 6));
        return "{$prefix}-{$planId}-{$paymentId}-{$date}-{$random}";
    }

    /**
     * Generate a unique order reference for direct orders
     */
    public static function generateOrderRef(int $orderId): string {
        $prefix = 'ORD';
        $date = date('Ymd');
        $random = strtoupper(substr(bin2hex(random_bytes(4)), 0, 6));
        return "{$prefix}-{$orderId}-{$date}-{$random}";
    }

    /**
     * Create a Selcom order for an installment plan payment
     * 
     * @param int $paymentId The installment_plan_payments.payment_id
     * @param string $baseUrl Base URL for callbacks (e.g., https://lipa.com)
     * @return array ['success' => bool, 'order_id' => string, 'payment_url' => string|null, 'error' => string|null]
     */
    public static function createInstallmentPaymentOrder(int $paymentId, string $baseUrl): array {
        $conn = self::getConnection();
        
        // Get payment details with user and plan info
        $stmt = $conn->prepare(
            "SELECT ipp.*, ip.user_id, ip.product_name, ip.total_amount, ip.plan_id,
                    u.full_name, u.email, u.phone
             FROM installment_plan_payments ipp
             JOIN installment_plans ip ON ip.plan_id = ipp.plan_id
             JOIN users u ON u.user_id = ip.user_id
             WHERE ipp.payment_id = ? 
             LIMIT 1"
        );
        $stmt->bind_param('i', $paymentId);
        $stmt->execute();
        $payment = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        
        if (!$payment) {
            return ['success' => false, 'error' => 'Payment not found', 'order_id' => null, 'payment_url' => null];
        }
        if ($payment['payment_status'] === 'paid') {
            return ['success' => false, 'error' => 'Payment is already paid', 'order_id' => $payment['selcom_order_id'] ?? $payment['transaction_reference'], 'payment_url' => null];
        }
        
        // Generate order reference
        $orderRef = self::generateInstallmentOrderRef($payment['plan_id'], $paymentId);
        
        // Create Selcom order
        $selcom = new SelcomService();
        $phone = $selcom->normalizePhone($payment['phone'] ?? '');
        
        $result = $selcom->createOrderMinimal([
            'vendor' => $selcom->getVendor(),
            'order_id' => $orderRef,
            'buyer_email' => $payment['email'] ?: 'customer@lipa.com',
            'buyer_name' => $payment['full_name'] ?: 'Customer',
            'buyer_phone' => $phone,
            'amount' => number_format((float)$payment['amount'], 2, '.', ''),
            'currency' => 'TZS',
            'no_of_items' => 1,
            'redirect_url' => rtrim($baseUrl, '/') . '/modules/payments/callback.php?ref=' . urlencode($orderRef),
            'cancel_url' => rtrim($baseUrl, '/') . '/modules/payments/callback.php?ref=' . urlencode($orderRef) . '&status=cancelled',
            'webhook' => rtrim($baseUrl, '/') . '/webhook/selcom.php',
            'merchant_remarks' => "Installment Payment: {$payment['product_name']}"
        ]);
        
        if (!$result['success']) {
            return [
                'success' => false, 
                'error' => $result['message'] ?? 'Failed to create order',
                'order_id' => $orderRef,
                'payment_url' => null,
                'raw_response' => $result
            ];
        }
        
        // Update payment record with order reference
        $stmt = $conn->prepare(
            "UPDATE installment_plan_payments 
             SET transaction_reference = ?, 
                 selcom_order_id = ?,
                 payment_status = 'pending'
             WHERE payment_id = ?"
        );
        $stmt->bind_param('ssi', $orderRef, $orderRef, $paymentId);
        $stmt->execute();
        $stmt->close();
        
        // Create initial selcom_transactions record
        self::createPendingTransaction($orderRef, 'installment', $payment['amount'], $payment['plan_id']);
        
        // Trigger wallet push if phone available
        $walletResult = null;
        if ($phone) {
            $walletResult = $selcom->walletPayment([
                'transid' => $orderRef,
                'order_id' => $orderRef,
                'msisdn' => $phone
            ]);
        }
        
        // Extract payment URL from response
        $paymentUrl = self::extractPaymentUrl($result);
        
        return [
            'success' => true,
            'order_id' => $orderRef,
            'payment_url' => $paymentUrl,
            'wallet_push' => $walletResult,
            'raw_response' => $result
        ];
    }

    /**
     * Check the status of a transaction
     * 
     * @param string $orderId The Selcom order ID
     * @return array Status information
     */
    public static function checkOrderStatus(string $orderId): array {
        $selcom = new SelcomService();
        return $selcom->checkTransactionStatus($orderId);
    }

    /**
     * Retry a failed transaction by creating a new order
     * 
     * @param string $oldOrderId The previous order ID that failed
     * @param string $baseUrl Base URL for callbacks
     * @return array New order information
     */
    public static function retryTransaction(string $oldOrderId, string $baseUrl): array {
        $conn = self::getConnection();
        
        // Find the original transaction
        $stmt = $conn->prepare(
            "SELECT st.*, 
                    CASE st.flow_type
                        WHEN 'installment' THEN (SELECT payment_id FROM installment_plan_payments WHERE transaction_reference = st.order_id OR selcom_order_id = st.order_id LIMIT 1)
                        ELSE NULL
                    END as entity_id
             FROM selcom_transactions st
             WHERE st.order_id = ?
             LIMIT 1"
        );
        $stmt->bind_param('s', $oldOrderId);
        $stmt->execute();
        $transaction = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        
        if (!$transaction) {
            return ['success' => false, 'error' => 'Original transaction not found'];
        }
        if ($transaction['payment_status'] === 'COMPLETED' || $transaction['processing_status'] === 'processed') {
            return ['success' => false, 'error' => 'Transaction is already completed'];
        }
        
        // Create new order first before marking old transaction as retried
        if ($transaction['flow_type'] === 'installment' && $transaction['entity_id']) {
            $retryRes = self::createInstallmentPaymentOrder((int)$transaction['entity_id'], $baseUrl);
            if (!empty($retryRes['success'])) {
                $stmt = $conn->prepare(
                    "UPDATE selcom_transactions 
                     SET processing_status = 'retrying',
                         last_error = CONCAT(COALESCE(last_error,''), ' | Retried at: ', NOW()),
                         updated_at = NOW()
                     WHERE order_id = ?"
                );
                $stmt->bind_param('s', $oldOrderId);
                $stmt->execute();
                $stmt->close();
            }
            return $retryRes;
        }
        
        return ['success' => false, 'error' => 'Unable to retry - entity not found'];
    }

    /**
     * Create a pending transaction record
     */
    private static function createPendingTransaction(string $orderId, string $flowType, float $amount, ?int $planId): void {
        $conn = self::getConnection();
        
        $stmt = $conn->prepare(
            "INSERT INTO selcom_transactions 
             (order_id, flow_type, amount, payment_status, processing_status, 
              related_plan_id, created_at)
             VALUES (?, ?, ?, 'PENDING', 'received', ?, NOW())
             ON DUPLICATE KEY UPDATE
                 flow_type = VALUES(flow_type),
                 updated_at = NOW()"
        );
        $stmt->bind_param('ssdi', $orderId, $flowType, $amount, $planId);
        $stmt->execute();
        $stmt->close();
    }

    /**
     * Extract payment URL from Selcom response
     */
    private static function extractPaymentUrl(array $result): ?string {
        $raw = $result['data']['data'][0]['payment_gateway_url']
            ?? $result['data']['data']['payment_gateway_url']
            ?? $result['data']['payment_gateway_url']
            ?? $result['data']['data']['url']
            ?? null;
        if (!is_string($raw) || $raw === '') {
            return null;
        }
        if (preg_match('#^https?://#i', $raw)) {
            return $raw;
        }
        $decoded = base64_decode($raw, true);
        if ($decoded !== false && preg_match('#^https?://#i', $decoded)) {
            return $decoded;
        }
        return $raw;
    }

    /**
     * Get transaction statistics for dashboard
     */
    public static function getTransactionStats(string $period = 'today'): array {
        $conn = self::getConnection();
        
        $dateFilter = match($period) {
            'today' => 'DATE(created_at) = CURDATE()',
            'yesterday' => 'DATE(created_at) = DATE_SUB(CURDATE(), INTERVAL 1 DAY)',
            'this_week' => 'created_at >= DATE_SUB(CURDATE(), INTERVAL 7 DAY)',
            'this_month' => 'created_at >= DATE_SUB(CURDATE(), INTERVAL 30 DAY)',
            default => '1=1'
        };
        
        $sql = "SELECT 
                    payment_status,
                    flow_type,
                    COUNT(*) as count,
                    SUM(amount) as total_amount
                FROM selcom_transactions
                WHERE {$dateFilter}
                GROUP BY payment_status, flow_type";
        
        $result = $conn->query($sql);
        $stats = [];
        
        while ($row = $result->fetch_assoc()) {
            $stats[] = $row;
        }
        
        return $stats;
    }
}
