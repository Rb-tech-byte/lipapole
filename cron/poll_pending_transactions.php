<?php
/**
 * Cron Job: Poll Pending Selcom Transactions
 * 
 * This script runs every 5-10 minutes to check on pending transactions
 * that haven't received webhook confirmations. It queries the Selcom API
 * for order status and updates the local database accordingly.
 * 
 * Example cron setup (every 5 minutes):
 * [minute] [hour] [day] [month] [weekday] /usr/bin/php /path/to/lipa/cron/poll_pending_transactions.php >> /var/log/lipa/cron.log 2>&1
 * 
 * For Windows Task Scheduler, run every 5 minutes:
 * php C:\wamp64\www\lipa\cron\poll_pending_transactions.php
 */

// Ensure this is run from CLI only before loading config
if (php_sapi_name() !== 'cli') {
    http_response_code(403);
    die('This script must be run from the command line.');
}

require_once __DIR__ . '/../core/config.php';

use Core\Database;
use Core\Services\SelcomWebhookService;

class PendingTransactionPoller {
    private \mysqli $conn;
    private \Core\SelcomService $selcom;
    private array $stats = [
        'checked' => 0,
        'updated' => 0,
        'failed' => 0,
        'no_change' => 0,
        'errors' => []
    ];

    public function __construct() {
        $this->conn = Database::getInstance()->getConnection();
        $this->selcom = new \Core\SelcomService();
    }

    /**
     * Execute the polling process
     */
    public function execute(): array {
        $startTime = microtime(true);
        
        echo "[" . date('Y-m-d H:i:s') . "] Starting pending transaction poll...\n";
        
        // Check if polling is enabled
        if (!$this->isPollingEnabled()) {
            echo "Polling is disabled in system settings.\n";
            return $this->stats;
        }

        // Get pending transactions that need checking
        $pendingTransactions = $this->getPendingTransactions();
        
        if (empty($pendingTransactions)) {
            echo "No pending transactions to check.\n";
            return $this->stats;
        }

        echo "Found " . count($pendingTransactions) . " pending transaction(s) to check.\n";

        foreach ($pendingTransactions as $transaction) {
            $this->checkTransaction($transaction);
        }

        $duration = round((microtime(true) - $startTime) * 1000, 2);
        
        echo "[" . date('Y-m-d H:i:s') . "] Polling completed in {$duration}ms\n";
        echo "Stats: " . json_encode($this->stats, JSON_PRETTY_PRINT) . "\n";

        $this->logActivity($duration);
        
        return $this->stats;
    }

    /**
     * Check if polling is enabled in system settings
     */
    private function isPollingEnabled(): bool {
        $setting = $this->getSetting('selcom_cron_poll_enabled', '1');
        return $setting === '1' || $setting === 'true';
    }

    /**
     * Get pending transactions that need to be checked
     */
    private function getPendingTransactions(): array {
        $minAgeMinutes = (int)$this->getSetting('selcom_poll_pending_minutes', '10');
        
        $stmt = $this->conn->prepare(
            "SELECT st.*, 
                    COALESCE(ip.user_id, o.user_id) AS user_id,
                    COALESCE(ip.product_name, o.product_name) AS product_name,
                    u.email, u.phone AS user_phone, u.username, u.full_name
             FROM selcom_transactions st
             LEFT JOIN installment_plans ip ON ip.plan_id = st.related_plan_id
             LEFT JOIN orders o ON o.order_id = st.related_order_id
             LEFT JOIN users u ON u.user_id = COALESCE(ip.user_id, o.user_id)
             WHERE st.processing_status IN ('received', 'processing', 'retrying')
               AND st.payment_status IN ('PENDING', 'INPROGRESS')
               AND st.created_at < DATE_SUB(NOW(), INTERVAL ? MINUTE)
               AND st.attempts < 50
             ORDER BY st.created_at ASC
             LIMIT 100"
        );
        
        $stmt->bind_param('i', $minAgeMinutes);
        $stmt->execute();
        $result = $stmt->get_result();
        $transactions = [];
        
        while ($row = $result->fetch_assoc()) {
            $transactions[] = $row;
        }
        
        $stmt->close();
        return $transactions;
    }

    /**
     * Check a single transaction with Selcom API
     */
    private function checkTransaction(array $transaction): void {
        $this->stats['checked']++;
        $orderId = $transaction['order_id'];
        
        echo "Checking order: {$orderId}... ";
        
        try {
            // Query Selcom for order status
            $statusResult = $this->selcom->checkTransactionStatus($orderId);
            
            if (empty($statusResult['success']) || !empty($statusResult['error'])) {
                $this->handleCheckError($transaction, $statusResult);
                return;
            }

            $paymentState = $statusResult['payment_state'] ?? [];
            $orderInfo = $statusResult['order_info'] ?? [];
            
            // Determine new status
            $newStatus = $this->determinePaymentStatus($paymentState);
            
            if ($newStatus === 'PENDING' || $newStatus === 'INPROGRESS') {
                // No change, just increment attempts
                $this->incrementAttempts($orderId);
                $this->stats['no_change']++;
                echo "Still pending\n";
                return;
            }

            // Status changed - process the update
            $this->processStatusChange($transaction, $newStatus, $orderInfo, $paymentState);
            
        } catch (\Throwable $e) {
            $this->stats['failed']++;
            $this->stats['errors'][] = "{$orderId}: " . $e->getMessage();
            $this->recordError($orderId, $e->getMessage());
            echo "ERROR: " . $e->getMessage() . "\n";
        }
    }

    /**
     * Determine payment status from gateway response
     */
    private function determinePaymentStatus(array $paymentState): string {
        if (!empty($paymentState['is_success'])) {
            return 'COMPLETED';
        }
        if (in_array($paymentState['result'] ?? '', ['CANCELLED', 'USERCANCELLED'], true)) {
            return $paymentState['result'];
        }
        if (!empty($paymentState['is_failed'])) {
            return 'FAILED';
        }
        return 'PENDING';
    }

    /**
     * Process a status change (completed, failed, cancelled)
     */
    private function processStatusChange(array $transaction, string $newStatus, array $orderInfo, array $paymentState): void {
        $orderId = $transaction['order_id'];
        
        // Build webhook-like payload for processing
        $payload = array_merge($orderInfo, [
            'order_id' => $orderId,
            'transid' => $orderInfo['transid'] ?? $transaction['transid'],
            'reference' => $orderInfo['reference'] ?? $transaction['reference'],
            'payment_status' => $newStatus,
            'amount' => $orderInfo['amount'] ?? $transaction['amount'],
            'channel' => $orderInfo['channel'] ?? $orderInfo['payment_channel'] ?? null,
            'msisdn' => $orderInfo['msisdn'] ?? $orderInfo['phone'] ?? $transaction['phone'] ?? $transaction['user_phone'] ?? null,
            'result' => $paymentState['result'] ?? null,
            'resultcode' => $paymentState['code'] ?? null,
            '_source' => 'cron_poll' // Mark as polled, not webhook
        ]);

        // Use the webhook service to process the update
        $webhookService = new SelcomWebhookService($this->conn, $this->selcom);
        
        // Simulate webhook request processing
        $rawPayload = json_encode($payload);
        $result = $webhookService->handleRequest($rawPayload, [], ['REMOTE_ADDR' => '127.0.0.1'], [], true);
        
        if ($result['success'] ?? false) {
            $this->stats['updated']++;
            echo "Updated to {$newStatus}\n";
        } else {
            $this->stats['failed']++;
            echo "Failed to process: " . ($result['message'] ?? 'Unknown error') . "\n";
        }
    }

    /**
     * Handle error from status check
     */
    private function handleCheckError(array $transaction, array $result): void {
        $orderId = $transaction['order_id'];
        $error = $result['message'] ?? 'Unknown error';
        
        // If order not found at gateway, mark as failed after several attempts
        if (($result['http_code'] ?? $result['http'] ?? 0) === 404 && $transaction['attempts'] > 10) {
            $this->processStatusChange($transaction, 'FAILED', [], [
                'is_failed' => true,
                'result' => 'NOT_FOUND',
                'code' => '404'
            ]);
            return;
        }
        
        $this->incrementAttempts($orderId);
        $this->stats['no_change']++;
        echo "Check failed (will retry): {$error}\n";
    }

    /**
     * Increment attempt counter for a transaction
     */
    private function incrementAttempts(string $orderId): void {
        $stmt = $this->conn->prepare(
            "UPDATE selcom_transactions 
             SET attempts = attempts + 1, 
                 updated_at = NOW()
             WHERE order_id = ?"
        );
        $stmt->bind_param('s', $orderId);
        $stmt->execute();
        $stmt->close();
    }

    /**
     * Record an error in the transaction log
     */
    private function recordError(string $orderId, string $error): void {
        $stmt = $this->conn->prepare(
            "UPDATE selcom_transactions 
             SET last_error = ?, 
                 attempts = attempts + 1,
                 updated_at = NOW()
             WHERE order_id = ?"
        );
        $errorShort = substr($error, 0, 500);
        $stmt->bind_param('ss', $errorShort, $orderId);
        $stmt->execute();
        $stmt->close();
    }

    /**
     * Log the polling activity
     */
    private function logActivity(float $duration): void {
        try {
            $details = json_encode([
                'checked' => $this->stats['checked'],
                'updated' => $this->stats['updated'],
                'failed' => $this->stats['failed'],
                'duration_ms' => $duration,
                'errors' => $this->stats['errors']
            ], JSON_UNESCAPED_SLASHES);

            $stmt = $this->conn->prepare(
                "INSERT INTO activity_logs (user_id, username, action, details, ip_address, timestamp) 
                 VALUES (0, 'system', 'Cron Poll Pending Transactions', ?, '127.0.0.1', NOW())"
            );
            $stmt->bind_param('s', $details);
            $stmt->execute();
            $stmt->close();
        } catch (\Throwable $e) {
            error_log("[CronPoller] Failed to log activity: " . $e->getMessage());
        }
    }

    /**
     * Get system setting value
     */
    private function getSetting(string $key, string $default = ''): string {
        $stmt = $this->conn->prepare("SELECT setting_value FROM system_settings WHERE setting_key = ?");
        $stmt->bind_param('s', $key);
        $stmt->execute();
        $result = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        return $result['setting_value'] ?? $default;
    }
}

// ========================================================================
// Script Execution
// ========================================================================

// Prevent concurrent execution
$lockFile = sys_get_temp_dir() . '/lipa_cron_poll.lock';
$fp = fopen($lockFile, 'c');

if (!flock($fp, LOCK_EX | LOCK_NB)) {
    echo "Another instance of the poller is already running.\n";
    exit(0);
}

try {
    $poller = new PendingTransactionPoller();
    $stats = $poller->execute();
    
    // Exit with appropriate code
    exit($stats['failed'] > 0 ? 1 : 0);
} catch (\Throwable $e) {
    error_log("[CronPoller] Fatal error: " . $e->getMessage());
    echo "Fatal error: " . $e->getMessage() . "\n";
    exit(1);
} finally {
    flock($fp, LOCK_UN);
    fclose($fp);
}
