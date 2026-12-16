<?php
namespace Core\Services;

use Core\Database;
use Core\NotificationService;
use Core\SelcomService;

class SelcomWebhookService {
    private \mysqli $conn;
    private SelcomService $selcom;
    private array $postCommitJobs = [];

    public function __construct(?\mysqli $conn = null, ?SelcomService $selcom = null) {
        $this->conn = $conn ?: Database::getInstance()->getConnection();
        $this->selcom = $selcom ?: new SelcomService();
    }

    public function handleRequest(string $rawInput, array $headers = [], array $server = [], array $post = [], bool $trustedInternal = false): array {
        $startTime = microtime(true);
        $payload = $this->parsePayload($rawInput, $post);
        $orderId = $this->extractOrderId($payload);
        $clientIp = (string)($server['REMOTE_ADDR'] ?? '');
        $headers = $this->normalizeHeaders($headers);
        $logId = $this->logWebhook($payload, $rawInput, $headers, $orderId, $clientIp);

        $elapsedMs = fn() => (int)round((microtime(true) - $startTime) * 1000);

        if (!$trustedInternal && !$this->isIpAllowed($clientIp)) {
            $this->markWebhookLog($logId, 'FAILED', 403, false, 'Webhook source IP not allowed', $elapsedMs());
            return ['success' => false, 'http_code' => 403, 'message' => 'Webhook source IP is not allowed', 'order_id' => $orderId];
        }
        if (!$trustedInternal && !$this->isSignatureAllowed($rawInput, $headers)) {
            $this->markWebhookLog($logId, 'FAILED', 403, false, 'Webhook signature/token validation failed', $elapsedMs());
            return ['success' => false, 'http_code' => 403, 'message' => 'Webhook signature/token validation failed', 'order_id' => $orderId];
        }
        if ($orderId === '') {
            $this->markWebhookLog($logId, 'FAILED', 400, false, 'Missing Selcom order_id/transid/reference', $elapsedMs());
            return ['success' => false, 'http_code' => 400, 'message' => 'Missing Selcom order_id/transid/reference', 'order_id' => ''];
        }

        try {
            $status = $this->selcom->parseGatewayStatus($payload);
            $flowType = $this->detectFlowType($orderId);
            $amount = $this->extractAmount($payload);
            $paymentStatus = $this->toSelcomTransactionStatus($status, $payload);

            // If webhook auth secret/token are both unconfigured, re-verify payment status directly via Selcom API
            if (!$trustedInternal && $status['is_success'] && !$this->hasStrongWebhookAuth()) {
                $gatewayCheck = $this->selcom->checkTransactionStatus($orderId);
                if (empty($gatewayCheck['success']) || empty($gatewayCheck['payment_state']['is_success'])) {
                    throw new \RuntimeException('Gateway API verification failed to confirm payment completion');
                }
            }

            $this->conn->begin_transaction();
            $this->upsertSelcomTransaction($orderId, $flowType, $payload, $status, $amount, $paymentStatus, $logId);
            $transaction = $this->lockSelcomTransaction($orderId);

            if ($transaction && $transaction['processing_status'] === 'processed' && $transaction['processed_at'] !== null) {
                $this->conn->commit();
                $this->markWebhookLog($logId, 'PROCESSED', 200, true, null, $elapsedMs());
                return $this->ok('Duplicate webhook acknowledged', ['order_id' => $orderId, 'duplicate' => true]);
            }

            if ($status['is_success']) {
                if ($flowType === 'order') {
                    $result = $this->processOrderPayment($orderId, $payload, $status, $amount);
                } else {
                    $result = $this->processInstallmentPayment($orderId, $payload, $status, $amount);
                }

                $this->markSelcomTransactionProcessed($orderId, $result, 'processed');
                $this->conn->commit();
                $this->markWebhookLog($logId, 'PROCESSED', 200, true, null, $elapsedMs());
                $this->runPostCommitJobs();

                return $this->ok('Webhook processed', [
                    'order_id' => $orderId,
                    'flow_type' => $flowType,
                    'result' => $result
                ]);
            }

            if ($status['is_failed']) {
                $result = $this->markLocalPaymentFailed($orderId, $flowType, $payload);
                $this->markSelcomTransactionProcessed($orderId, $result, 'failed', 'Gateway returned failed status');
                $this->conn->commit();
                $this->markWebhookLog($logId, 'PROCESSED', 200, true, null, $elapsedMs());
                return $this->ok('Failed payment recorded', ['order_id' => $orderId, 'flow_type' => $flowType]);
            }

            $this->markSelcomTransactionProcessed($orderId, [], 'received', 'Payment is still pending');
            $this->conn->commit();
            $this->markWebhookLog($logId, 'PROCESSED', 200, true, null, $elapsedMs());
            return $this->ok('Pending payment recorded', ['order_id' => $orderId, 'flow_type' => $flowType]);
        } catch (\Throwable $e) {
            try {
                $this->conn->rollback();
            } catch (\Throwable $ignored) {
            }

            error_log('[SelcomWebhookService] ' . $e->getMessage());
            $this->markWebhookLog($logId, 'FAILED', 200, false, $e->getMessage(), $elapsedMs());
            $this->recordTransactionFailure($orderId, $e->getMessage());
            $extra = ['order_id' => $orderId];
            if ($trustedInternal || (defined('DEBUG_MODE') && DEBUG_MODE)) {
                $extra['error'] = $e->getMessage();
            }
            return $this->ok('Webhook acknowledged for retry-safe processing', $extra);
        }
    }

    private function processInstallmentPayment(string $orderId, array $payload, array $status, float $webhookAmount = 0.0): array {
        $stmt = $this->conn->prepare(
            "SELECT p.*, ip.user_id, ip.product_name, ip.total_amount, ip.plan_status, u.email, u.phone, u.username, u.full_name
             FROM installment_plan_payments p
             JOIN installment_plans ip ON ip.plan_id = p.plan_id
             JOIN users u ON u.user_id = ip.user_id
             WHERE p.transaction_reference = ? OR p.selcom_order_id = ?
             LIMIT 1 FOR UPDATE"
        );
        $stmt->bind_param('ss', $orderId, $orderId);
        $stmt->execute();
        $payment = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if (!$payment) {
            throw new \RuntimeException('Installment payment not found for Selcom reference ' . $orderId);
        }
        if ($webhookAmount > 0 && abs($webhookAmount - (float)$payment['amount']) > 0.01 && $webhookAmount < (float)$payment['amount']) {
            throw new \RuntimeException('Paid amount (' . $webhookAmount . ') is less than expected payment amount (' . $payment['amount'] . ')');
        }

        $receiptNumber = $payment['receipt_number'] ?: $this->generateReceiptNumber();
        $paymentData = $this->appendPaymentEventJson($payment['payment_data'] ?? null, 'webhook', ['webhook' => $payload, 'status' => $status]);
        $transid = $this->nullableString($payload['transid'] ?? null);
        $reference = $this->nullableString($payload['reference'] ?? null);
        $paymentId = (int)$payment['payment_id'];

        $stmt = $this->conn->prepare(
            "UPDATE installment_plan_payments
             SET payment_status = 'paid',
                 paid_at = COALESCE(paid_at, NOW()),
                 verified_at = COALESCE(verified_at, NOW()),
                 transaction_reference = COALESCE(transaction_reference, ?),
                 selcom_order_id = COALESCE(selcom_order_id, ?),
                 selcom_transid = COALESCE(?, selcom_transid),
                 selcom_reference = COALESCE(?, selcom_reference),
                 webhook_confirmed = 1,
                 webhook_confirmed_at = COALESCE(webhook_confirmed_at, NOW()),
                 receipt_number = COALESCE(receipt_number, ?),
                 payment_data = ?
             WHERE payment_id = ?"
        );
        $stmt->bind_param('ssssssi', $orderId, $orderId, $transid, $reference, $receiptNumber, $paymentData, $paymentId);
        $stmt->execute();
        $stmt->close();

        $this->activateAndCompletePlan((int)$payment['plan_id']);
        $receiptId = $this->createReceipt($receiptNumber, [
            'payment_id' => $paymentId,
            'plan_id' => (int)$payment['plan_id'],
            'user_id' => (int)$payment['user_id'],
            'amount' => (float)$payment['amount'],
            'receipt_type' => ((int)($payment['is_deposit'] ?? 0) === 1) ? 'installment_deposit' : 'installment_payment',
            'generated_by' => null
        ]);

        $this->queueNotifications([
            'user_id' => (int)$payment['user_id'],
            'username' => $payment['username'] ?? '',
            'email' => $payment['email'] ?? '',
            'phone' => $payment['phone'] ?? '',
            'title' => 'Payment Verified',
            'message' => 'Your mobile payment of Tsh ' . number_format((float)$payment['amount'], 2) . ' for ' . $payment['product_name'] . ' has been verified.',
            'type' => 'payment_verified',
            'related' => ['plan_id' => (int)$payment['plan_id'], 'payment_id' => $paymentId],
            'activity' => 'Selcom Payment Verified',
            'activity_details' => 'Installment payment #' . $paymentId . ' verified from Selcom webhook ' . $orderId
        ]);

        return [
            'payment_id' => $paymentId,
            'plan_id' => (int)$payment['plan_id'],
            'receipt_id' => $receiptId
        ];
    }

    private function processOrderPayment(string $orderId, array $payload, array $status, float $webhookAmount = 0.0): array {
        $stmt = $this->conn->prepare(
            "SELECT o.*, u.email, u.phone, u.username, u.full_name
             FROM orders o
             JOIN users u ON u.user_id = o.user_id
             WHERE o.transaction_reference = ? OR o.selcom_order_id = ?
             LIMIT 1 FOR UPDATE"
        );
        $stmt->bind_param('ss', $orderId, $orderId);
        $stmt->execute();
        $order = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if (!$order) {
            throw new \RuntimeException('Order payment not found for Selcom reference ' . $orderId);
        }
        if ($webhookAmount > 0 && abs($webhookAmount - (float)$order['total_amount']) > 0.01 && $webhookAmount < (float)$order['total_amount']) {
            throw new \RuntimeException('Paid amount (' . $webhookAmount . ') is less than expected order total (' . $order['total_amount'] . ')');
        }

        $receiptNumber = $order['receipt_number'] ?: $this->generateReceiptNumber();
        $paymentData = $this->appendPaymentEventJson($order['payment_data'] ?? null, 'webhook', ['webhook' => $payload, 'status' => $status]);
        $orderPk = (int)$order['order_id'];

        $stmt = $this->conn->prepare(
            "UPDATE orders
             SET payment_status = 'paid',
                 order_status = 'paid',
                 receipt_number = COALESCE(receipt_number, ?),
                 payment_data = ?,
                 verified_at = COALESCE(verified_at, NOW()),
                 updated_at = NOW()
             WHERE order_id = ?"
        );
        $stmt->bind_param('ssi', $receiptNumber, $paymentData, $orderPk);
        $stmt->execute();
        $stmt->close();

        $receiptId = $this->createReceipt($receiptNumber, [
            'order_id' => $orderPk,
            'user_id' => (int)$order['user_id'],
            'amount' => (float)$order['total_amount'],
            'receipt_type' => 'full_payment',
            'generated_by' => null
        ]);

        $this->queueNotifications([
            'user_id' => (int)$order['user_id'],
            'username' => $order['username'] ?? '',
            'email' => $order['email'] ?? '',
            'phone' => $order['phone'] ?? '',
            'title' => 'Order Payment Verified',
            'message' => 'Your mobile payment for order #' . $orderPk . ' has been verified.',
            'type' => 'order_confirmed',
            'related' => ['order_id' => $orderPk],
            'activity' => 'Selcom Order Payment Verified',
            'activity_details' => 'Order #' . $orderPk . ' verified from Selcom webhook ' . $orderId
        ]);

        return [
            'order_id' => $orderPk,
            'receipt_id' => $receiptId
        ];
    }

    private function markLocalPaymentFailed(string $orderId, string $flowType, array $payload): array {
        $dataJson = json_encode($payload, JSON_UNESCAPED_SLASHES);
        if ($flowType === 'order') {
            $stmt = $this->conn->prepare(
                "UPDATE orders
                 SET payment_status = 'failed',
                     payment_data = ?,
                     updated_at = NOW()
                 WHERE payment_status <> 'paid'
                   AND (transaction_reference = ? OR selcom_order_id = ?)"
            );
            $stmt->bind_param('sss', $dataJson, $orderId, $orderId);
            $stmt->execute();
            $affected = $stmt->affected_rows;
            $stmt->close();
            return ['affected' => $affected];
        }

        $stmt = $this->conn->prepare(
            "UPDATE installment_plan_payments
             SET payment_status = 'failed',
                 payment_data = ?
             WHERE payment_status <> 'paid'
               AND (transaction_reference = ? OR selcom_order_id = ?)"
        );
        $stmt->bind_param('sss', $dataJson, $orderId, $orderId);
        $stmt->execute();
        $affected = $stmt->affected_rows;
        $stmt->close();
        return ['affected' => $affected];
    }

    private function activateAndCompletePlan(int $planId): void {
        $stmt = $this->conn->prepare(
            "SELECT ip.total_amount, ip.initial_deposit_amount, ip.plan_status,
                    COALESCE((SELECT SUM(amount - COALESCE(refunded_amount, 0)) FROM installment_plan_payments WHERE plan_id = ip.plan_id AND payment_status = 'paid'), 0) AS paid_total
             FROM installment_plans ip
             WHERE ip.plan_id = ? FOR UPDATE"
        );
        $stmt->bind_param('i', $planId);
        $stmt->execute();
        $plan = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if (!$plan || $plan['plan_status'] === 'canceled') {
            return;
        }

        $paidTotal = round((float)$plan['paid_total'], 2);
        $totalAmount = round((float)$plan['total_amount'], 2);
        $depositRequired = round((float)$plan['initial_deposit_amount'], 2);

        if ($plan['plan_status'] === 'pending' && $paidTotal >= max(0.0, $depositRequired - 0.01)) {
            $stmt = $this->conn->prepare("UPDATE installment_plans SET plan_status = 'active', activated_at = COALESCE(activated_at, NOW()) WHERE plan_id = ?");
            $stmt->bind_param('i', $planId);
            $stmt->execute();
            $stmt->close();
            $plan['plan_status'] = 'active';
        }

        if ($totalAmount > 0 && $plan['plan_status'] !== 'completed' && $paidTotal >= ($totalAmount - 0.01)) {
            $stmt = $this->conn->prepare("UPDATE installment_plans SET plan_status = 'completed', completed_at = COALESCE(completed_at, NOW()) WHERE plan_id = ?");
            $stmt->bind_param('i', $planId);
            $stmt->execute();
            $stmt->close();
        }
    }

    private function createReceipt(string $receiptNumber, array $data): int {
        $stmt = $this->conn->prepare("SELECT receipt_id FROM receipts WHERE receipt_number = ? LIMIT 1");
        $stmt->bind_param('s', $receiptNumber);
        $stmt->execute();
        $existing = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if ($existing) {
            return (int)$existing['receipt_id'];
        }

        $orderId = $data['order_id'] ?? null;
        $paymentId = $data['payment_id'] ?? null;
        $planId = $data['plan_id'] ?? null;
        $userId = (int)$data['user_id'];
        $amount = (float)$data['amount'];
        $type = (string)$data['receipt_type'];
        $generatedBy = !empty($data['generated_by']) ? (int)$data['generated_by'] : null;

        $stmt = $this->conn->prepare(
            "INSERT INTO receipts
             (receipt_number, order_id, payment_id, plan_id, user_id, amount, receipt_type, generated_by)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)"
        );
        $stmt->bind_param('siiiidsi', $receiptNumber, $orderId, $paymentId, $planId, $userId, $amount, $type, $generatedBy);
        $stmt->execute();
        $receiptId = $this->conn->insert_id;
        $stmt->close();

        return (int)$receiptId;
    }

    private function queueNotifications(array $job): void {
        $this->postCommitJobs[] = $job;
    }

    private function runPostCommitJobs(): void {
        foreach ($this->postCommitJobs as $job) {
            try {
                NotificationService::createBusiness(
                    $job['user_id'],
                    $job['type'],
                    $job['title'],
                    $job['message'],
                    $job['related'] ?? []
                );
            } catch (\Throwable $e) {
                error_log('[SelcomWebhookService] Notification failed: ' . $e->getMessage());
            }

            try {
                if (!empty($job['email'])) {
                    EmailService::sendEmail($job['email'], $job['title'], EmailService::buildGeneralTemplate($job['title'], '<p>' . htmlspecialchars($job['message']) . '</p>'));
                }
            } catch (\Throwable $e) {
                error_log('[SelcomWebhookService] Email failed: ' . $e->getMessage());
            }

            try {
                if (!empty($job['phone'])) {
                    SMSService::send($job['phone'], $job['message']);
                }
            } catch (\Throwable $e) {
                error_log('[SelcomWebhookService] SMS failed: ' . $e->getMessage());
            }

            try {
                ActivityLogService::logActivity($job['user_id'], $job['username'] ?: 'system', $job['activity'], $job['activity_details']);
            } catch (\Throwable $e) {
                error_log('[SelcomWebhookService] Activity log failed: ' . $e->getMessage());
            }
        }
        $this->postCommitJobs = [];
    }

    private function logWebhook(array $payload, string $rawInput, array $headers, string $orderId, string $clientIp): int {
        $payloadJson = json_encode([
            'payload' => $payload,
            'raw' => $rawInput
        ], JSON_UNESCAPED_SLASHES);
        $headersJson = json_encode($headers, JSON_UNESCAPED_SLASHES);
        $eventType = 'payment_status';
        $provider = 'selcom';
        $status = 'RECEIVED';
        $http = 200;
        $processed = 0;

        $stmt = $this->conn->prepare(
            "INSERT INTO webhook_logs
             (provider, event_type, payload, headers_json, reference, ip_address, processed, status, http_response_code, selcom_order_id)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
        );
        $stmt->bind_param('ssssssisis', $provider, $eventType, $payloadJson, $headersJson, $orderId, $clientIp, $processed, $status, $http, $orderId);
        $stmt->execute();
        $id = $this->conn->insert_id;
        $stmt->close();

        return (int)$id;
    }

    private function markWebhookLog(int $logId, string $status, int $httpCode, bool $processed, ?string $errorMessage = null, int $processingMs = 0): void {
        if ($logId <= 0) return;
        $processedInt = $processed ? 1 : 0;
        $processedAtSql = ($processed || $status === 'FAILED') ? 'NOW()' : 'processed_at';
        $stmt = $this->conn->prepare(
            "UPDATE webhook_logs SET status = ?, http_response_code = ?, processed = ?, processed_at = {$processedAtSql}, error_message = ?, processing_time_ms = ? WHERE id = ?"
        );
        if (!$stmt) return;
        $stmt->bind_param('siisii', $status, $httpCode, $processedInt, $errorMessage, $processingMs, $logId);
        $stmt->execute();
        $stmt->close();
    }

    private function upsertSelcomTransaction(string $orderId, string $flowType, array $payload, array $status, float $amount, string $paymentStatus, int $logId): void {
        $transid = $this->nullableString($payload['transid'] ?? null);
        $reference = $this->nullableString($payload['reference'] ?? null);
        $result = $status['result'] ?: null;
        $resultcode = $status['code'] ?: null;
        $channel = $this->nullableString($payload['channel'] ?? $payload['payment_channel'] ?? null);
        $phone = $this->nullableString($payload['msisdn'] ?? $payload['phone'] ?? $payload['buyer_phone'] ?? null);
        $rawPayload = json_encode($payload, JSON_UNESCAPED_SLASHES);

        $stmt = $this->conn->prepare(
            "INSERT INTO selcom_transactions
             (order_id, flow_type, transid, reference, result, resultcode, amount, payment_status, processing_status, webhook_log_id, channel, phone, raw_payload, webhook_received_at, attempts)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'received', ?, ?, ?, ?, NOW(), 1)
             ON DUPLICATE KEY UPDATE
                 flow_type = IF(processing_status = 'processed', flow_type, VALUES(flow_type)),
                 transid = COALESCE(VALUES(transid), transid),
                 reference = COALESCE(VALUES(reference), reference),
                 result = IF(processing_status = 'processed', result, COALESCE(VALUES(result), result)),
                 resultcode = IF(processing_status = 'processed', resultcode, COALESCE(VALUES(resultcode), resultcode)),
                 amount = IF(processing_status = 'processed', amount, IF(VALUES(amount) > 0, VALUES(amount), amount)),
                 payment_status = IF(processing_status = 'processed', payment_status, VALUES(payment_status)),
                 webhook_log_id = IF(processing_status = 'processed', webhook_log_id, VALUES(webhook_log_id)),
                 channel = COALESCE(VALUES(channel), channel),
                 phone = COALESCE(VALUES(phone), phone),
                 raw_payload = IF(processing_status = 'processed', raw_payload, VALUES(raw_payload)),
                 webhook_received_at = NOW(),
                 attempts = attempts + 1"
        );
        $stmt->bind_param('ssssssdsisss', $orderId, $flowType, $transid, $reference, $result, $resultcode, $amount, $paymentStatus, $logId, $channel, $phone, $rawPayload);
        $stmt->execute();
        $stmt->close();
    }

    private function lockSelcomTransaction(string $orderId): ?array {
        $stmt = $this->conn->prepare("SELECT * FROM selcom_transactions WHERE order_id = ? LIMIT 1 FOR UPDATE");
        $stmt->bind_param('s', $orderId);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        return $row ?: null;
    }

    private function markSelcomTransactionProcessed(string $orderId, array $result, string $processingStatus, ?string $error = null): void {
        $relatedPlanId = isset($result['plan_id']) ? (int)$result['plan_id'] : null;
        $relatedOrderId = isset($result['order_id']) ? (int)$result['order_id'] : null;
        $processedAtSql = $processingStatus === 'processed' || $processingStatus === 'failed' ? 'NOW()' : 'processed_at';
        $stmt = $this->conn->prepare(
            "UPDATE selcom_transactions
             SET processing_status = ?,
                 processed_at = {$processedAtSql},
                 related_plan_id = COALESCE(?, related_plan_id),
                 related_order_id = COALESCE(?, related_order_id),
                 last_error = ?
             WHERE order_id = ?"
        );
        $stmt->bind_param('siiss', $processingStatus, $relatedPlanId, $relatedOrderId, $error, $orderId);
        $stmt->execute();
        $stmt->close();
    }

    private function recordTransactionFailure(string $orderId, string $message): void {
        if ($orderId === '') return;
        try {
            $stmt = $this->conn->prepare(
                "INSERT INTO selcom_transactions
                 (order_id, flow_type, amount, payment_status, processing_status, last_error, processed_at, webhook_received_at, attempts)
                 VALUES (?, ?, 0, 'FAILED', 'failed', ?, NOW(), NOW(), 1)
                 ON DUPLICATE KEY UPDATE
                     processing_status = IF(processing_status = 'processed', 'processed', 'failed'),
                     last_error = IF(processing_status = 'processed', last_error, VALUES(last_error)),
                     processed_at = IF(processing_status = 'processed', processed_at, NOW()),
                     attempts = attempts + 1"
            );
            $flowType = $this->detectFlowType($orderId);
            $stmt->bind_param('sss', $orderId, $flowType, $message);
            $stmt->execute();
            $stmt->close();
        } catch (\Throwable $e) {
            error_log('[SelcomWebhookService] Failed to record transaction failure: ' . $e->getMessage());
        }
    }

    private function hasStrongWebhookAuth(): bool {
        return trim((string)getSetting('selcom_webhook_token', '')) !== ''
            || trim((string)getSetting('selcom_webhook_secret', '')) !== '';
    }

    private function appendPaymentEventJson(?string $existing, string $key, array $event): string {
        $decoded = $existing ? json_decode($existing, true) : null;
        $base = is_array($decoded) ? $decoded : ($existing ? ['legacy_note' => substr($existing, 0, 1000)] : []);
        $base[$key] = $event;
        $json = json_encode($base, JSON_UNESCAPED_SLASHES);
        if ($json !== false && strlen($json) <= 60000) {
            return $json;
        }
        return json_encode([$key => $event], JSON_UNESCAPED_SLASHES) ?: '{}';
    }

    private function parsePayload(string $rawInput, array $post): array {
        $payload = [];
        if ($rawInput !== '') {
            $decoded = json_decode($rawInput, true);
            if (is_array($decoded)) {
                $payload = $decoded;
            } else {
                parse_str($rawInput, $parsed);
                if (is_array($parsed)) {
                    $payload = $parsed;
                }
            }
        }
        if (!$payload && $post) {
            $payload = $post;
        }
        return is_array($payload) ? $payload : [];
    }

    private function extractOrderId(array $payload): string {
        $sources = [$payload];
        if (isset($payload['data'][0]) && is_array($payload['data'][0])) {
            $sources[] = $payload['data'][0];
        } elseif (isset($payload['data']) && is_array($payload['data'])) {
            $sources[] = $payload['data'];
        }
        foreach ($sources as $src) {
            foreach (['order_id', 'orderid', 'transid', 'reference'] as $key) {
                if (!empty($src[$key])) {
                    return trim((string)$src[$key]);
                }
            }
        }
        return '';
    }

    private function detectFlowType(string $orderId): string {
        if (strncmp($orderId, 'ORD-', 4) === 0) return 'order';
        if (strncmp($orderId, 'INST-', 5) === 0) return 'installment';
        return 'installment';
    }

    private function extractAmount(array $payload): float {
        $sources = [$payload];
        if (isset($payload['data'][0]) && is_array($payload['data'][0])) {
            $sources[] = $payload['data'][0];
        } elseif (isset($payload['data']) && is_array($payload['data'])) {
            $sources[] = $payload['data'];
        }
        foreach ($sources as $src) {
            foreach (['amount', 'paid_amount', 'payment_amount'] as $key) {
                if (isset($src[$key]) && is_numeric($src[$key])) {
                    return (float)$src[$key];
                }
            }
        }
        return 0.0;
    }

    private function toSelcomTransactionStatus(array $status, array $payload): string {
        $raw = strtoupper(trim((string)($payload['payment_status'] ?? $payload['status'] ?? $payload['result'] ?? '')));
        if ($status['is_success']) return 'COMPLETED';
        if (in_array($raw, ['CANCELLED', 'USERCANCELLED'], true)) return $raw;
        if ($status['is_failed']) return 'FAILED';
        if ($status['is_pending']) return 'INPROGRESS';
        return 'PENDING';
    }

    private function isIpAllowed(string $clientIp): bool {
        $whitelist = trim((string)getSetting('selcom_webhook_ip_whitelist', ''));
        if ($whitelist === '') {
            return true;
        }

        foreach (array_filter(array_map('trim', explode(',', $whitelist))) as $entry) {
            if ($this->ipMatches($clientIp, $entry)) {
                return true;
            }
        }
        return false;
    }

    private function ipMatches(string $ip, string $range): bool {
        if ($ip === '' || $range === '') return false;
        if (strpos($range, '/') === false) return $ip === $range;
        [$subnet, $bits] = explode('/', $range, 2);
        $ipLong = ip2long($ip);
        $subnetLong = ip2long($subnet);
        if ($ipLong === false || $subnetLong === false) return false;
        $mask = -1 << (32 - (int)$bits);
        return ($ipLong & $mask) === ($subnetLong & $mask);
    }

    private function isSignatureAllowed(string $rawInput, array $headers): bool {
        $token = trim((string)getSetting('selcom_webhook_token', ''));
        if ($token !== '') {
            $auth = (string)($headers['authorization'] ?? '');
            $headerToken = (string)($headers['x-selcom-webhook-token'] ?? '');
            if (!hash_equals('Bearer ' . $token, $auth) && !hash_equals($token, $headerToken)) {
                return false;
            }
        }

        $secret = trim((string)getSetting('selcom_webhook_secret', ''));
        if ($secret === '') {
            return true;
        }

        $signature = (string)($headers['x-selcom-signature'] ?? $headers['x-signature'] ?? $headers['x-hub-signature-256'] ?? '');
        $signature = preg_replace('/^sha256=/i', '', trim($signature));
        if ($signature === '') {
            return false;
        }

        $expected = hash_hmac('sha256', $rawInput, $secret);
        return hash_equals($expected, $signature);
    }

    private function normalizeHeaders(array $headers): array {
        $normalized = [];
        foreach ($headers as $key => $value) {
            $normalized[strtolower((string)$key)] = is_array($value) ? implode(',', $value) : (string)$value;
        }
        return $normalized;
    }

    private function nullableString($value): ?string {
        $value = trim((string)($value ?? ''));
        return $value === '' ? null : $value;
    }

    private function generateReceiptNumber(): string {
        return 'RCPT-' . date('Ymd') . '-' . strtoupper(substr(bin2hex(random_bytes(4)), 0, 8));
    }

    private function ok(string $message, array $extra = []): array {
        return array_merge(['success' => true, 'message' => $message], $extra);
    }
}
