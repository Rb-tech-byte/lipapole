<?php
/**
 * Order Service - Full Payment Workflow
 * Handles full payment purchases (not installments)
 */

namespace Modules\Orders;

use Core\Database;
use Core\SelcomService;
use Core\Middleware\OwnershipValidator;
use Core\Helpers\ErrorHelper;

class OrderService {
    
    /**
     * Create a new order with full payment
     */
    public function createOrder($data) {
        $db = Database::getInstance();
        $conn = $db->getConnection();
        
        $userId = (int)$data['user_id'];
        $productId = (int)$data['product_id'];
        $amount = (float)$data['amount'];
        $method = $data['method'] ?? 'Offline Cash';
        $phone = $data['phone'] ?? '';
        
        $isOnlinePayment = in_array($method, ['Selcom', 'M-Pesa', 'Airtel Money', 'Tigo Pesa', 'Card']);
        $orderStatus = $isOnlinePayment ? 'pending' : 'pending_verification';
        $paymentStatus = $isOnlinePayment ? 'pending' : 'awaiting_verification';
        
        // Get product details (must be active & in stock)
        $productStmt = $conn->prepare("SELECT product_name, selling_price, is_active, is_in_stock FROM products WHERE product_id = ?");
        $productStmt->bind_param("i", $productId);
        $productStmt->execute();
        $productResult = $productStmt->get_result();
        $product = $productResult->fetch_assoc();
        $productStmt->close();
        
        if (!$product || (int)$product['is_active'] !== 1 || (int)$product['is_in_stock'] !== 1 || (float)$product['selling_price'] <= 0) {
            return ['success' => false, 'message' => 'Product not found or currently unavailable'];
        }
        
        // Use authoritative DB product price (and verify if caller supplied an amount)
        $price = (float)$product['selling_price'];
        if ($amount > 0 && abs($amount - $price) > 0.01) {
            return ['success' => false, 'message' => 'Payment amount does not match product price'];
        }
        $amount = $price;
        
        // Generate invoice number; receipt_number is assigned only once payment is verified/paid
        $invoiceNumber = $this->generateInvoiceNumber();
        
        $conn->begin_transaction();
        try {
            $sql = "INSERT INTO orders (user_id, product_id, product_name, total_amount, payment_method, 
                    order_status, payment_status, invoice_number, created_at) 
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, NOW())";
            $stmt = $conn->prepare($sql);
            $stmt->bind_param("iisdssss", $userId, $productId, $product['product_name'], $amount, 
                             $method, $orderStatus, $paymentStatus, $invoiceNumber);
            
            if (!$stmt->execute()) {
                $err = $stmt->error;
                $stmt->close();
                throw new \Exception($err);
            }
            
            $orderId = $conn->insert_id;
            $stmt->close();

            $itemStmt = $conn->prepare("INSERT INTO order_items (order_id, product_id, product_name, quantity, unit_price, total_price) VALUES (?, ?, ?, 1, ?, ?)");
            $itemStmt->bind_param("iisdd", $orderId, $productId, $product['product_name'], $amount, $amount);
            $itemStmt->execute();
            $itemStmt->close();

            $conn->commit();
        } catch (\Throwable $e) {
            $conn->rollback();
            return ErrorHelper::logAndRespond($e, 'Order Creation');
        }
        
        // If online payment, initiate Selcom
        $selcomResult = null;
        if ($isOnlinePayment && $method === 'Selcom') {
            $selcomResult = $this->initiateSelcomPayment($orderId, $amount, $userId, $phone);
            
            if (!empty($selcomResult['success'])) {
                $updStmt = $conn->prepare("UPDATE orders SET selcom_order_id = ?, transaction_reference = ? WHERE order_id = ?");
                $updStmt->bind_param("ssi", $selcomResult['order_reference'], $selcomResult['order_reference'], $orderId);
                $updStmt->execute();
                $updStmt->close();
            } else {
                $failStmt = $conn->prepare("UPDATE orders SET payment_status = 'failed', order_status = 'cancelled' WHERE order_id = ?");
                $failStmt->bind_param("i", $orderId);
                $failStmt->execute();
                $failStmt->close();
                return [
                    'success' => false,
                    'order_id' => $orderId,
                    'message' => $selcomResult['message'] ?? 'Failed to initiate payment gateway'
                ];
            }
        }
        
        // Create notification
        $this->createNotification($userId, 'order_confirmed', 'Order Created', 
            "Your order #{$orderId} for {$product['product_name']} has been created. Status: {$orderStatus}", $orderId);
        
        return [
            'success' => true,
            'order_id' => $orderId,
            'receipt_number' => null,
            'invoice_number' => $invoiceNumber,
            'status' => $orderStatus,
            'payment_status' => $paymentStatus,
            'is_online_payment' => $isOnlinePayment,
            'selcom_result' => $selcomResult,
            'message' => $isOnlinePayment 
                ? 'Order created. Please complete payment.' 
                : 'Order created and awaiting payment verification.'
        ];
    }
    
    /**
     * Initiate Selcom payment for order
     */
    private function initiateSelcomPayment($orderId, $amount, $userId, $phone) {
        $selcom = new SelcomService();
        $conn = Database::getInstance()->getConnection();
        
        if (!$selcom->isConfigured()) {
            return [
                'success' => false,
                'message' => 'Payment gateway not configured'
            ];
        }
        
        $db = Database::getInstance();
        $user = $db->query("SELECT email, phone, full_name FROM users WHERE user_id = ?", [$userId], 'i')->fetch_assoc();
        
        if (!$user) {
            return ['success' => false, 'message' => 'User not found'];
        }
        
        $paymentPhone = $phone ?: ($user['phone'] ?? '');
        $normalizedPhone = $paymentPhone !== '' ? $this->normalizePhone($paymentPhone) : null;
        if ($paymentPhone !== '' && !$normalizedPhone) {
            return ['success' => false, 'message' => 'Invalid Tanzanian phone number format'];
        }
        
        $orderRef = 'ORD-' . $orderId . '-' . time();
        $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
        $host = $_SERVER['HTTP_HOST'] ?? 'localhost';
        $baseFullUrl = $scheme . '://' . $host . rtrim(BASE_URL, '/');
        
        // Create Selcom order with webhook + callback URLs
        $create = $selcom->createOrderMinimal([
            'vendor' => $selcom->getVendor(),
            'order_id' => $orderRef,
            'buyer_email' => $user['email'] ?? 'customer@example.com',
            'buyer_name' => $user['full_name'] ?? 'Customer',
            'buyer_phone' => $normalizedPhone ?: '',
            'amount' => number_format((float)$amount, 2, '.', ''),
            'currency' => 'TZS',
            'no_of_items' => 1,
            'redirect_url' => $baseFullUrl . '/modules/payments/callback.php?order_id=' . urlencode($orderRef),
            'cancel_url' => $baseFullUrl . '/modules/payments/callback.php?order_id=' . urlencode($orderRef) . '&status=cancelled',
            'webhook' => $baseFullUrl . '/webhook/selcom.php',
            'buyer_remarks' => 'Order #' . $orderId . ' Full Payment',
            'merchant_remarks' => 'Product purchase - Order #' . $orderId
        ]);
        
        if (empty($create['success'])) {
            return [
                'success' => false,
                'message' => 'Failed to create payment order: ' . ($create['message'] ?? 'Unknown error'),
                'selcom_response' => $create
            ];
        }

        // Insert tracking row in selcom_transactions
        $stStmt = $conn->prepare(
            "INSERT INTO selcom_transactions (order_id, flow_type, amount, payment_status, processing_status, related_order_id, phone)
             VALUES (?, 'order', ?, 'PENDING', 'received', ?, ?)
             ON DUPLICATE KEY UPDATE related_order_id = VALUES(related_order_id), updated_at = NOW()"
        );
        if ($stStmt) {
            $amtF = (float)$amount;
            $stStmt->bind_param("sdis", $orderRef, $amtF, $orderId, $normalizedPhone);
            $stStmt->execute();
            $stStmt->close();
        }
        
        $rawUrl = $create['data']['data'][0]['payment_gateway_url']
            ?? $create['data']['data']['payment_gateway_url']
            ?? $create['data']['payment_gateway_url']
            ?? null;
        $paymentUrl = is_string($rawUrl) && !preg_match('#^https?://#i', $rawUrl) ? (base64_decode($rawUrl, true) ?: $rawUrl) : $rawUrl;
        
        // Trigger wallet push if phone available
        $pushResult = null;
        $pushState = ['is_failed' => false];
        if ($normalizedPhone) {
            $transId = 'TXN-ORD-' . $orderId . '-' . substr(bin2hex(random_bytes(3)), 0, 6);
            $pushResult = $selcom->walletPayment([
                'transid' => $transId,
                'order_id' => $orderRef,
                'msisdn' => $normalizedPhone
            ]);
            $pushState = $selcom->parseGatewayStatus($pushResult['data'] ?? $pushResult, 'wallet_push');
        }
        
        return [
            'success' => true,
            'order_reference' => $orderRef,
            'payment_url' => $paymentUrl,
            'push_initiated' => !empty($pushResult['success']) && empty($pushState['is_failed']),
            'push_result' => $pushResult,
            'message' => (!empty($pushResult['success']) && empty($pushState['is_failed']))
                ? 'Payment push notification sent to your phone'
                : 'Please complete payment using the provided link'
        ];
    }
    
    /**
     * Verify an order payment (for offline/manual payments)
     */
    public function verifyOrderPayment($orderId, $adminId, $notes = '') {
        $db = Database::getInstance();
        $conn = $db->getConnection();
        
        // Check if order exists and is pending verification
        $checkStmt = $conn->prepare("SELECT order_status, payment_status, user_id, product_name, total_amount FROM orders WHERE order_id = ?");
        $checkStmt->bind_param("i", $orderId);
        $checkStmt->execute();
        $checkResult = $checkStmt->get_result();
        $order = $checkResult->fetch_assoc();
        $checkStmt->close();
        
        if (!$order) {
            return ['success' => false, 'message' => 'Order not found'];
        }
        
        if ($order['payment_status'] !== 'awaiting_verification') {
            return ['success' => false, 'message' => 'Order is not awaiting verification (current status: ' . $order['payment_status'] . ')'];
        }
        
        // Update order status
        $updStmt = $conn->prepare("UPDATE orders SET payment_status = 'paid', order_status = 'paid', 
                                verified_by = ?, verified_at = NOW(), verification_notes = ? WHERE order_id = ?");
        $updStmt->bind_param("isi", $adminId, $notes, $orderId);
        $success = $updStmt->execute();
        $updStmt->close();
        
        if ($success) {
            // Generate receipt
            $receiptId = $this->generateReceipt($orderId, 'full_payment');
            
            // Notify user
            $this->createNotification($order['user_id'], 'payment_verified', 'Payment Verified', 
                "Your payment for order #{$orderId} ({$order['product_name']}) has been verified. Amount: TZS " . number_format($order['total_amount']), $orderId);
            
            return [
                'success' => true,
                'message' => 'Order payment verified successfully',
                'receipt_id' => $receiptId
            ];
        }
        
        return ['success' => false, 'message' => 'Failed to verify order'];
    }
    
    /**
     * Reject an order payment
     */
    public function rejectOrderPayment($orderId, $adminId, $reason) {
        $db = Database::getInstance();
        $conn = $db->getConnection();
        
        $stmt = $conn->prepare("UPDATE orders SET payment_status = 'failed', order_status = 'cancelled', 
                              verified_by = ?, verified_at = NOW(), verification_notes = ? 
                              WHERE order_id = ? AND payment_status = 'awaiting_verification'");
        $stmt->bind_param("isi", $adminId, $reason, $orderId);
        $stmt->execute();
        $affected = $stmt->affected_rows;
        $stmt->close();

        if ($affected <= 0) {
            return ['success' => false, 'message' => 'Order is not awaiting verification or was not found'];
        }
        return ['success' => true, 'message' => 'Order payment rejected'];
    }
    
    /**
     * Handle Selcom callback for order payment
     */
    public function handlePaymentCallback($orderId, $callbackData) {
        $db = Database::getInstance();
        $conn = $db->getConnection();
        
        $selcom = new SelcomService();
        $statusInfo = $selcom->parseGatewayStatus($callbackData);
        
        if ($statusInfo['is_success']) {
            $conn->begin_transaction();
            try {
                $orderStmt = $conn->prepare("SELECT selcom_order_id, transaction_reference, payment_status FROM orders WHERE order_id = ? FOR UPDATE");
                $orderStmt->bind_param("i", $orderId);
                $orderStmt->execute();
                $order = $orderStmt->get_result()->fetch_assoc();
                $orderStmt->close();

                if (!$order) {
                    $conn->rollback();
                    return ['success' => false, 'message' => 'Order not found'];
                }
                if ($order['payment_status'] === 'paid') {
                    $conn->commit();
                    return ['success' => true, 'message' => 'Payment already confirmed'];
                }

                $orderRef = $order['selcom_order_id']
                    ?? $order['transaction_reference']
                    ?? $callbackData['order_id']
                    ?? $callbackData['transid']
                    ?? $callbackData['reference']
                    ?? '';

                if (!$selcom->isConfigured() || $orderRef === '') {
                    $conn->commit();
                    return ['success' => true, 'message' => 'Payment verification pending'];
                }

                $verifyRes = $selcom->checkTransactionStatus((string)$orderRef);
                $verifyStatus = $verifyRes['payment_state'] ?? ['is_success' => false];
                if (!$verifyRes['success'] || !$verifyStatus['is_success']) {
                    $conn->commit();
                    return ['success' => true, 'message' => 'Payment verification pending'];
                }

                $stmt = $conn->prepare("UPDATE orders SET payment_status = 'paid', order_status = 'paid', 
                                      payment_data = ?, verified_at = COALESCE(verified_at, NOW()), updated_at = NOW() 
                                      WHERE order_id = ? AND payment_status <> 'paid'");
                $paymentData = json_encode(['callback' => $callbackData, 'verification' => $verifyRes]);
                $stmt->bind_param("si", $paymentData, $orderId);
                $stmt->execute();
                $affected = $stmt->affected_rows;
                $stmt->close();

                $conn->commit();
                if ($affected > 0) {
                    $this->generateReceipt($orderId, 'full_payment');
                }
                return ['success' => true, 'message' => 'Payment confirmed'];
            } catch (\Throwable $e) {
                $conn->rollback();
                return ErrorHelper::logAndRespond($e, 'Order Callback');
            }
        }

        if ($statusInfo['is_failed']) {
            $stmt = $conn->prepare("UPDATE orders SET payment_status = 'failed', payment_data = ? WHERE order_id = ? AND payment_status <> 'paid'");
            $paymentData = json_encode($callbackData);
            $stmt->bind_param("si", $paymentData, $orderId);
            $stmt->execute();
            $stmt->close();
            
            return ['success' => false, 'message' => 'Payment failed: ' . ($callbackData['message'] ?? 'Unknown error')];
        }

        return ['success' => true, 'message' => 'Payment status pending'];
    }
    
    /**
     * Get orders for a user
     */
    public function getOrders($userId = null, $filters = []) {
        $db = Database::getInstance();
        
        $sql = "SELECT o.*, u.full_name as customer_name 
                FROM orders o
                LEFT JOIN users u ON o.user_id = u.user_id
                WHERE 1=1";
        $params = [];
        $types = '';
        
        if (!OwnershipValidator::isElevated()) {
            $effectiveUid = (int)($userId ?: ($_SESSION['user_id'] ?? 0));
            if ($effectiveUid <= 0) {
                return [];
            }
            $sql .= " AND o.user_id = ?";
            $params[] = $effectiveUid;
            $types .= 'i';
        } elseif ($userId) {
            $sql .= " AND o.user_id = ?";
            $params[] = (int)$userId;
            $types .= 'i';
        }
        
        if (!empty($filters['status'])) {
            $sql .= " AND o.order_status = ?";
            $params[] = $filters['status'];
            $types .= 's';
        }
        
        $sql .= " ORDER BY o.created_at DESC";
        
        $res = empty($params) ? $db->query($sql) : $db->query($sql, $params, $types);
        
        $orders = [];
        while ($row = $res->fetch_assoc()) {
            $orders[] = $row;
        }
        
        return $orders;
    }
    
    /**
     * Generate receipt number
     */
    private function generateReceiptNumber() {
        return 'RCP-' . date('Y') . '-' . strtoupper(substr(uniqid(), -6));
    }
    
    /**
     * Generate invoice number
     */
    private function generateInvoiceNumber() {
        return 'INV-' . date('Y') . '-' . strtoupper(substr(uniqid(), -6));
    }
    
    /**
     * Generate and store receipt
     */
    private function generateReceipt($orderId, $type) {
        $db = Database::getInstance();
        $conn = $db->getConnection();
        
        // Get order details
        $orderStmt = $conn->prepare("SELECT * FROM orders WHERE order_id = ?");
        $orderStmt->bind_param("i", $orderId);
        $orderStmt->execute();
        $orderResult = $orderStmt->get_result();
        $order = $orderResult->fetch_assoc();
        $orderStmt->close();
        
        if (!$order) return null;
        
        // Create receipt record
        $receiptNumber = $this->generateReceiptNumber();
        $stmt = $conn->prepare("INSERT INTO receipts (receipt_number, order_id, user_id, amount, receipt_type, generated_by) 
                              VALUES (?, ?, ?, ?, ?, ?)");
        $stmt->bind_param("siidsi", $receiptNumber, $orderId, $order['user_id'], $order['total_amount'], $type, $order['verified_by']);
        $stmt->execute();
        $receiptId = $conn->insert_id;
        $stmt->close();
        
        // Update order with receipt number
        $updStmt = $conn->prepare("UPDATE orders SET receipt_number = ? WHERE order_id = ?");
        $updStmt->bind_param("si", $receiptNumber, $orderId);
        $updStmt->execute();
        $updStmt->close();
        
        return $receiptId;
    }
    
    /**
     * Create user notification
     */
    private function createNotification($userId, $type, $title, $message, $orderId) {
        $db = Database::getInstance();
        $stmt = $db->getConnection()->prepare("INSERT INTO user_notifications 
            (user_id, notification_type, title, message, related_order_id) VALUES (?, ?, ?, ?, ?)");
        $stmt->bind_param("isssi", $userId, $type, $title, $message, $orderId);
        $stmt->execute();
        $stmt->close();
    }
    
    /**
     * Normalize phone number
     */
    private function normalizePhone($phone) {
        $phone = preg_replace('/[^0-9]/', '', (string)$phone);
        
        if (strpos($phone, '0') === 0 && strlen($phone) === 10) {
            $phone = '255' . substr($phone, 1);
        } elseif ((strpos($phone, '6') === 0 || strpos($phone, '7') === 0) && strlen($phone) === 9) {
            $phone = '255' . $phone;
        }
        
        if (!preg_match('/^255[67]\d{8}$/', $phone)) {
            return null;
        }
        
        return $phone;
    }
}
