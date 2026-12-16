<?php
/**
 * Payment Status API Endpoint
 * 
 * Returns current payment status for polling from frontend.
 * Used by success/callback pages to check if payment is confirmed.
 * 
 * Usage:
 *   GET /apis/payment_status.php?order_id=INST-123-20240520-ABC123
 *   Response: {"success": true, "status": "completed", "verified": true, ...}
 */

require_once __DIR__ . '/../core/config.php';

header('Content-Type: application/json');

use Core\Database;
use Core\SelcomService;
use Core\Middleware\AuthMiddleware;
use Core\Middleware\OwnershipValidator;
use Core\Services\SelcomWebhookService;

class PaymentStatusAPI {
    private \mysqli $conn;
    private SelcomService $selcom;
    
    public function __construct() {
        $this->conn = Database::getInstance()->getConnection();
        $this->selcom = new SelcomService();
    }
    
    /**
     * Handle the API request
     */
    public function handle(): void {
        try {
            AuthMiddleware::requireAuth();
            $orderId = trim((string)($_GET['order_id'] ?? $_GET['reference'] ?? ''));
            $type = $_GET['type'] ?? 'auto'; // installment, order, or auto-detect
            
            if (empty($orderId)) {
                $this->error('Order ID is required');
                return;
            }
            
            // Detect flow type from order_id prefix if not specified
            if ($type === 'auto') {
                $type = $this->detectFlowType($orderId);
            }
            
            // Get status based on type
            $result = match($type) {
                'installment' => $this->getInstallmentStatus($orderId),
                'order' => $this->getOrderStatus($orderId),
                default => $this->getGenericStatus($orderId)
            };

            if (!empty($result['__forbidden'])) {
                $this->error('Unauthorized access to payment status', 403);
                return;
            }
            
            // If not confirmed locally, check with Selcom (but don't wait)
            if (empty($result['verified']) && in_array($result['local_status'] ?? '', ['pending', 'awaiting_verification'], true)) {
                $selcomStatus = $this->checkSelcomStatus($orderId);
                $result['gateway_status'] = $selcomStatus;
                
                // If gateway shows completed but local is pending/awaiting_verification, trigger webhook sync immediately
                if (!empty($selcomStatus['is_success'])) {
                    $webhookPayload = json_encode([
                        'order_id' => $orderId,
                        'transid' => $selcomStatus['transid'] ?? null,
                        'reference' => $selcomStatus['reference'] ?? null,
                        'payment_status' => 'COMPLETED',
                        'result' => 'SUCCESS',
                        'resultcode' => '000',
                        'amount' => $result['amount'] ?? 0,
                        '_source' => 'payment_status_poll'
                    ]);
                    $webhookService = new SelcomWebhookService($this->conn, $this->selcom);
                    $syncRes = $webhookService->handleRequest($webhookPayload ?: '{}', [], $_SERVER, [], true);

                    // Re-query local DB after webhook processing
                    $refreshed = match($type) {
                        'installment' => $this->getInstallmentStatus($orderId),
                        'order' => $this->getOrderStatus($orderId),
                        default => $this->getGenericStatus($orderId)
                    };
                    if (empty($refreshed['__forbidden'])) {
                        $result = $refreshed;
                    }
                    $result['gateway_status'] = $selcomStatus;
                    $result['sync_result'] = !empty($syncRes['success']);
                    if (empty($result['verified'])) {
                        $result['message'] = 'Payment confirmed at gateway. Syncing...';
                        $result['should_refresh'] = true;
                    }
                }
            }
            
            echo json_encode($result, JSON_PRETTY_PRINT);
            
        } catch (\Throwable $e) {
            error_log("[PaymentStatusAPI] Error: " . $e->getMessage());
            $this->error('Internal server error', 500);
        }
    }
    
    /**
     * Get installment payment status
     */
    private function getInstallmentStatus(string $orderId): array {
        $stmt = $this->conn->prepare(
            "SELECT ipp.payment_id, ipp.plan_id, ipp.amount, ipp.payment_status,
                    ipp.transaction_reference, ipp.selcom_order_id, ipp.verified_at,
                    ipp.receipt_number, ip.product_name, ip.plan_status,
                    u.user_id, u.full_name, u.email
             FROM installment_plan_payments ipp
             JOIN installment_plans ip ON ip.plan_id = ipp.plan_id
             JOIN users u ON u.user_id = ip.user_id
             WHERE ipp.transaction_reference = ? OR ipp.selcom_order_id = ?
             LIMIT 1"
        );
        $stmt->bind_param('ss', $orderId, $orderId);
        $stmt->execute();
        $payment = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        
        if (!$payment) {
            return [
                'success' => true,
                'found' => false,
                'status' => 'not_found',
                'verified' => false,
                'local_status' => 'unknown',
                'order_ref' => $orderId,
                'message' => 'Payment not found'
            ];
        }

        if (!OwnershipValidator::isElevated() && (int)$payment['user_id'] !== (int)($_SESSION['user_id'] ?? 0)) {
            return ['__forbidden' => true];
        }
        
        $isVerified = $payment['payment_status'] === 'paid' && !empty($payment['verified_at']);
        
        return [
            'success' => true,
            'found' => true,
            'type' => 'installment',
            'status' => $isVerified ? 'completed' : ($payment['payment_status'] === 'failed' ? 'failed' : 'pending'),
            'local_status' => $payment['payment_status'],
            'verified' => $isVerified,
            'order_ref' => $orderId,
            'order_id' => $orderId,
            'payment_id' => (int)$payment['payment_id'],
            'plan_id' => (int)$payment['plan_id'],
            'amount' => (float)$payment['amount'],
            'product_name' => $payment['product_name'],
            'plan_status' => $payment['plan_status'],
            'receipt_number' => $payment['receipt_number'],
            'customer_name' => $payment['full_name'],
            'customer_email' => $payment['email'],
            'verified_at' => $payment['verified_at'],
            'message' => $isVerified ? 'Payment verified' : 'Payment pending verification'
        ];
    }
    
    /**
     * Get order status
     */
    private function getOrderStatus(string $orderId): array {
        $stmt = $this->conn->prepare(
            "SELECT o.order_id, o.user_id, o.total_amount, o.payment_status, o.order_status,
                    o.receipt_number, o.verified_at, o.product_name,
                    u.full_name, u.email
             FROM orders o
             JOIN users u ON u.user_id = o.user_id
             WHERE o.transaction_reference = ? OR o.selcom_order_id = ?
             LIMIT 1"
        );
        $stmt->bind_param('ss', $orderId, $orderId);
        $stmt->execute();
        $order = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        
        if (!$order) {
            return [
                'success' => true,
                'found' => false,
                'status' => 'not_found',
                'local_status' => 'unknown',
                'verified' => false,
                'order_ref' => $orderId,
                'message' => 'Order not found'
            ];
        }

        if (!OwnershipValidator::isElevated() && (int)$order['user_id'] !== (int)($_SESSION['user_id'] ?? 0)) {
            return ['__forbidden' => true];
        }
        
        $isVerified = $order['payment_status'] === 'paid' && !empty($order['verified_at']);
        
        return [
            'success' => true,
            'found' => true,
            'type' => 'order',
            'status' => $isVerified ? 'completed' : ($order['payment_status'] === 'failed' ? 'failed' : 'pending'),
            'local_status' => $order['payment_status'],
            'verified' => $isVerified,
            'order_ref' => $orderId,
            'order_id' => (int)$order['order_id'],
            'amount' => (float)$order['total_amount'],
            'product_name' => $order['product_name'],
            'receipt_number' => $order['receipt_number'],
            'customer_name' => $order['full_name'],
            'verified_at' => $order['verified_at'],
            'message' => $isVerified ? 'Order paid' : 'Payment pending'
        ];
    }
    
    /**
     * Generic status check across all tables
     */
    private function getGenericStatus(string $orderId): array {
        // Try installment first
        $result = $this->getInstallmentStatus($orderId);
        if (!empty($result['__forbidden']) || !empty($result['found'])) {
            return $result;
        }
        
        // Try order
        $result = $this->getOrderStatus($orderId);
        if (!empty($result['__forbidden']) || !empty($result['found'])) {
            return $result;
        }
        
        return [
            'success' => true,
            'found' => false,
            'status' => 'not_found',
            'local_status' => 'unknown',
            'verified' => false,
            'order_ref' => $orderId,
            'message' => 'Transaction not found in any system'
        ];
    }
    
    /**
     * Check status with Selcom gateway
     */
    private function checkSelcomStatus(string $orderId): array {
        $result = $this->selcom->checkTransactionStatus($orderId);
        
        if (!$result['success']) {
            return [
                'checked' => false,
                'error' => $result['message'] ?? 'Failed to check status',
                'is_success' => false,
                'is_pending' => false,
                'is_failed' => false
            ];
        }
        
        $paymentState = $result['payment_state'] ?? [];
        
        return [
            'checked' => true,
            'gateway_status' => $paymentState['result'] ?? 'unknown',
            'gateway_code' => $paymentState['code'] ?? null,
            'is_success' => $paymentState['is_success'] ?? false,
            'is_pending' => $paymentState['is_pending'] ?? false,
            'is_failed' => $paymentState['is_failed'] ?? false,
            'transid' => $result['transid'] ?? null,
            'reference' => $result['reference'] ?? null
        ];
    }
    
    /**
     * Detect flow type from order_id prefix
     */
    private function detectFlowType(string $orderId): string {
        if (str_starts_with($orderId, 'INST') || str_starts_with($orderId, 'LIPA-INST')) {
            return 'installment';
        }
        if (str_starts_with($orderId, 'ORD')) {
            return 'order';
        }
        return 'auto';
    }
    
    /**
     * Return error response
     */
    private function error(string $message, int $code = 400): void {
        http_response_code($code);
        echo json_encode([
            'success' => false,
            'error' => $message,
            'status' => 'error',
            'verified' => false
        ], JSON_PRETTY_PRINT);
    }
}

// Handle the request
$api = new PaymentStatusAPI();
$api->handle();
