<?php
/**
 * Admin Transaction Monitoring Dashboard
 * 
 * View and manage all Selcom transactions, webhook logs, and payment statuses.
 * Allows manual verification, retry of failed payments, and transaction analysis.
 */

require_once __DIR__ . '/../core/config.php';

use Core\Middleware\AuthMiddleware;
use Core\Services\SelcomWebhookService;
use Core\Helpers\SelcomPaymentHelper;

AuthMiddleware::requireAuth();
AuthMiddleware::requirePermission('payments.verify');
$user = $_SESSION;

$db = \Core\Database::getInstance();
$conn = $db->getConnection();

// Handle actions
$action = $_GET['action'] ?? 'list';
$message = '';
$error = '';

// Process actions
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!validateCSRFToken($_POST['csrf_token'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ''))) {
        $error = 'Invalid CSRF security token. Please refresh the page and try again.';
    } elseif ($action === 'retry') {
        $orderId = trim((string)($_POST['order_id'] ?? ''));
        if ($orderId !== '') {
            $result = SelcomPaymentHelper::retryTransaction($orderId, BASE_URL);
            if (!empty($result['success']) && empty($result['error'])) {
                $newOrder = $result['order_id'] ?? $orderId;
                $message = "Transaction {$orderId} retried successfully. New order: {$newOrder}";
            } else {
                $error = "Failed to retry: " . ($result['error'] ?? $result['message'] ?? 'Unknown error');
            }
        }
    } elseif ($action === 'verify') {
        $orderId = trim((string)($_POST['order_id'] ?? ''));
        if ($orderId !== '') {
            // Trigger webhook processing manually
            $selcom = new \Core\SelcomService();
            $status = $selcom->checkTransactionStatus($orderId);
            
            if (!empty($status['success']) && empty($status['error']) && !empty($status['payment_state']['is_success'])) {
                $webhookService = new SelcomWebhookService();
                $payload = json_encode([
                    'order_id' => $orderId,
                    'transid' => $status['transid'] ?? null,
                    'reference' => $status['reference'] ?? null,
                    'payment_status' => 'COMPLETED',
                    'result' => 'SUCCESS',
                    'resultcode' => '000',
                    'amount' => $status['order_info']['amount'] ?? 0,
                    '_source' => 'manual_verification'
                ]);
                $result = $webhookService->handleRequest($payload ?: '{}', [], ['REMOTE_ADDR' => $_SERVER['REMOTE_ADDR'] ?? ''], [], true);
                
                if (!empty($result['success']) && empty($result['error'])) {
                    $message = "Transaction {$orderId} verified successfully";
                } else {
                    $error = "Verification failed: " . ($result['message'] ?? $result['error'] ?? 'Unknown error');
                }
            } else {
                $error = "Transaction not ready for verification. Status: " . ($status['status'] ?? ($status['message'] ?? 'unknown'));
            }
        }
    }
}

// Get filter parameters
$status = $_GET['status'] ?? '';
$flowType = $_GET['flow_type'] ?? '';
$dateFromRaw = (string)($_GET['date_from'] ?? '');
$dateToRaw = (string)($_GET['date_to'] ?? '');
$dateFrom = preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateFromRaw) ? $dateFromRaw : date('Y-m-d', strtotime('-7 days'));
$dateTo = preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateToRaw) ? $dateToRaw : date('Y-m-d');
$search = trim((string)($_GET['search'] ?? ''));

// Build query
$where = ["st.created_at BETWEEN ? AND ?"];
$params = [$dateFrom . ' 00:00:00', $dateTo . ' 23:59:59'];
$types = 'ss';

if ($status) {
    $where[] = "st.payment_status = ?";
    $params[] = $status;
    $types .= 's';
}
if ($flowType) {
    $where[] = "st.flow_type = ?";
    $params[] = $flowType;
    $types .= 's';
}
if ($search) {
    $where[] = "(st.order_id LIKE ? OR st.transid LIKE ? OR st.reference LIKE ?)";
    $searchPattern = "%{$search}%";
    $params[] = $searchPattern;
    $params[] = $searchPattern;
    $params[] = $searchPattern;
    $types .= 'sss';
}

$whereClause = implode(' AND ', $where);

// Get statistics
$statsQuery = "SELECT 
    COUNT(*) as total,
    SUM(CASE WHEN payment_status = 'COMPLETED' THEN 1 ELSE 0 END) as completed,
    SUM(CASE WHEN payment_status = 'PENDING' THEN 1 ELSE 0 END) as pending,
    SUM(CASE WHEN payment_status = 'FAILED' THEN 1 ELSE 0 END) as failed,
    SUM(CASE WHEN payment_status = 'COMPLETED' THEN amount ELSE 0 END) as total_amount
FROM selcom_transactions st
WHERE {$whereClause}";

$stmt = $conn->prepare($statsQuery);
$stmt->bind_param($types, ...$params);
$stmt->execute();
$statistics = $stmt->get_result()->fetch_assoc();
$stmt->close();

// Get transactions list
$page = max(1, intval($_GET['page'] ?? 1));
$perPage = 50;
$offset = ($page - 1) * $perPage;

$query = "SELECT st.*, 
    COALESCE(u.username, uo.username, 'Unknown') as customer_name,
    CASE 
        WHEN st.flow_type = 'installment' THEN COALESCE(ip.product_name, 'Installment Plan')
        WHEN st.flow_type = 'order' THEN COALESCE(o.product_name, 'Direct Order')
        ELSE 'Direct Order'
    END as related_item
FROM selcom_transactions st
LEFT JOIN installment_plans ip ON ip.plan_id = st.related_plan_id
LEFT JOIN users u ON u.user_id = ip.user_id
LEFT JOIN orders o ON o.order_id = st.related_order_id
LEFT JOIN users uo ON uo.user_id = o.user_id
WHERE {$whereClause}
ORDER BY st.created_at DESC
LIMIT ? OFFSET ?";

$stmt = $conn->prepare($query);
$stmt->bind_param($types . 'ii', ...[...$params, $perPage, $offset]);
$stmt->execute();
$transactions = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$stmt->close();

// Get total count for pagination
$countQuery = "SELECT COUNT(*) as total FROM selcom_transactions st WHERE {$whereClause}";
$stmt = $conn->prepare($countQuery);
$stmt->bind_param($types, ...$params);
$stmt->execute();
$totalCount = $stmt->get_result()->fetch_assoc()['total'];
$stmt->close();

$totalPages = ceil($totalCount / $perPage);

// Get recent webhook logs
$webhookLogsQuery = "SELECT wl.*, st.payment_status as transaction_status
FROM webhook_logs wl
LEFT JOIN selcom_transactions st ON st.order_id = wl.selcom_order_id
WHERE wl.created_at >= DATE_SUB(NOW(), INTERVAL 24 HOUR)
ORDER BY wl.created_at DESC
LIMIT 20";
$webhookLogs = $conn->query($webhookLogsQuery)->fetch_all(MYSQLI_ASSOC);

$current_page = 'transactions';
$page_title = 'Transaction Monitoring';
ob_start();
?>

<div class="container-fluid">
    <h1 class="h3 mb-4 text-gray-800">
        <i class="fas fa-exchange-alt"></i> Transaction Monitoring
    </h1>
    
    <?php if ($message): ?>
    <div class="alert alert-success alert-dismissible fade show" role="alert">
        <i class="fas fa-check-circle"></i> <?php echo htmlspecialchars($message); ?>
        <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
    </div>
    <?php endif; ?>
    
    <?php if ($error): ?>
    <div class="alert alert-danger alert-dismissible fade show" role="alert">
        <i class="fas fa-exclamation-circle"></i> <?php echo htmlspecialchars($error); ?>
        <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
    </div>
    <?php endif; ?>

    <!-- Statistics Cards -->
    <div class="row mb-4">
        <div class="col-xl-3 col-md-6">
            <div class="card border-left-primary shadow h-100 py-2">
                <div class="card-body">
                    <div class="row no-gutters align-items-center">
                        <div class="col mr-2">
                            <div class="text-xs font-weight-bold text-primary text-uppercase mb-1">Total Transactions</div>
                            <div class="h5 mb-0 font-weight-bold text-gray-800"><?php echo number_format((int)($statistics['total'] ?? 0)); ?></div>
                        </div>
                        <div class="col-auto">
                            <i class="fas fa-calendar fa-2x text-gray-300"></i>
                        </div>
                    </div>
                </div>
            </div>
        </div>
        
        <div class="col-xl-3 col-md-6">
            <div class="card border-left-success shadow h-100 py-2">
                <div class="card-body">
                    <div class="row no-gutters align-items-center">
                        <div class="col mr-2">
                            <div class="text-xs font-weight-bold text-success text-uppercase mb-1">Completed</div>
                            <div class="h5 mb-0 font-weight-bold text-gray-800"><?php echo number_format((int)($statistics['completed'] ?? 0)); ?></div>
                        </div>
                        <div class="col-auto">
                            <i class="fas fa-check-circle fa-2x text-gray-300"></i>
                        </div>
                    </div>
                </div>
            </div>
        </div>
        
        <div class="col-xl-3 col-md-6">
            <div class="card border-left-warning shadow h-100 py-2">
                <div class="card-body">
                    <div class="row no-gutters align-items-center">
                        <div class="col mr-2">
                            <div class="text-xs font-weight-bold text-warning text-uppercase mb-1">Pending</div>
                            <div class="h5 mb-0 font-weight-bold text-gray-800"><?php echo number_format((int)($statistics['pending'] ?? 0)); ?></div>
                        </div>
                        <div class="col-auto">
                            <i class="fas fa-clock fa-2x text-gray-300"></i>
                        </div>
                    </div>
                </div>
            </div>
        </div>
        
        <div class="col-xl-3 col-md-6">
            <div class="card border-left-info shadow h-100 py-2">
                <div class="card-body">
                    <div class="row no-gutters align-items-center">
                        <div class="col mr-2">
                            <div class="text-xs font-weight-bold text-info text-uppercase mb-1">Total Amount</div>
                            <div class="h5 mb-0 font-weight-bold text-gray-800"><?php echo number_format((float)($statistics['total_amount'] ?? 0), 2); ?> Tsh</div>
                        </div>
                        <div class="col-auto">
                            <i class="fas fa-dollar-sign fa-2x text-gray-300"></i>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- Filters -->
    <div class="card shadow mb-4">
        <div class="card-header py-3">
            <h6 class="m-0 font-weight-bold text-primary">Filters</h6>
        </div>
        <div class="card-body">
            <form method="get" class="row g-3">
                <input type="hidden" name="page" value="1">
                
                <div class="col-md-2">
                    <label class="form-label">Status</label>
                    <select name="status" class="form-select">
                        <option value="">All</option>
                        <option value="COMPLETED" <?php echo $status === 'COMPLETED' ? 'selected' : ''; ?>>Completed</option>
                        <option value="PENDING" <?php echo $status === 'PENDING' ? 'selected' : ''; ?>>Pending</option>
                        <option value="FAILED" <?php echo $status === 'FAILED' ? 'selected' : ''; ?>>Failed</option>
                        <option value="INPROGRESS" <?php echo $status === 'INPROGRESS' ? 'selected' : ''; ?>>In Progress</option>
                    </select>
                </div>
                
                <div class="col-md-2">
                    <label class="form-label">Type</label>
                    <select name="flow_type" class="form-select">
                        <option value="">All</option>
                        <option value="installment" <?php echo $flowType === 'installment' ? 'selected' : ''; ?>>Installment</option>
                        <option value="order" <?php echo $flowType === 'order' ? 'selected' : ''; ?>>Order</option>
                    </select>
                </div>
                
                <div class="col-md-2">
                    <label class="form-label">Date From</label>
                    <input type="date" name="date_from" class="form-control" value="<?php echo htmlspecialchars($dateFrom, ENT_QUOTES, 'UTF-8'); ?>">
                </div>
                
                <div class="col-md-2">
                    <label class="form-label">Date To</label>
                    <input type="date" name="date_to" class="form-control" value="<?php echo htmlspecialchars($dateTo, ENT_QUOTES, 'UTF-8'); ?>">
                </div>
                
                <div class="col-md-3">
                    <label class="form-label">Search</label>
                    <input type="text" name="search" class="form-control" placeholder="Order ID, Trans ID..." value="<?php echo htmlspecialchars($search); ?>">
                </div>
                
                <div class="col-md-1">
                    <label class="form-label">&nbsp;</label>
                    <button type="submit" class="btn btn-primary w-100">
                        <i class="fas fa-filter"></i>
                    </button>
                </div>
            </form>
        </div>
    </div>

    <!-- Transactions Table -->
    <div class="card shadow mb-4">
        <div class="card-header py-3 d-flex justify-content-between align-items-center">
            <h6 class="m-0 font-weight-bold text-primary">Transactions</h6>
            <span class="badge bg-secondary"><?php echo number_format($totalCount); ?> total</span>
        </div>
        <div class="card-body">
            <div class="table-responsive">
                <table class="table table-bordered table-hover">
                    <thead>
                        <tr>
                            <th>Order ID</th>
                            <th>Type</th>
                            <th>Amount</th>
                            <th>Status</th>
                            <th>Processing</th>
                            <th>Customer</th>
                            <th>Item</th>
                            <th>Date</th>
                            <th>Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($transactions as $tx): ?>
                        <tr class="<?php echo $tx['payment_status'] === 'COMPLETED' ? 'table-success' : ($tx['payment_status'] === 'FAILED' ? 'table-danger' : ''); ?>">
                            <td>
                                <code><?php echo htmlspecialchars($tx['order_id']); ?></code>
                                <?php if ($tx['transid']): ?>
                                <br><small class="text-muted"><?php echo htmlspecialchars($tx['transid']); ?></small>
                                <?php endif; ?>
                            </td>
                            <td>
                                <span class="badge bg-<?php echo $tx['flow_type'] === 'installment' ? 'primary' : 'secondary'; ?>">
                                    <?php echo ucfirst($tx['flow_type']); ?>
                                </span>
                            </td>
                            <td><?php echo number_format($tx['amount'], 2); ?> Tsh</td>
                            <td>
                                <span class="badge bg-<?php 
                                    echo match($tx['payment_status']) {
                                        'COMPLETED' => 'success',
                                        'PENDING' => 'warning',
                                        'FAILED' => 'danger',
                                        'INPROGRESS' => 'info',
                                        default => 'secondary'
                                    };
                                ?>">
                                    <?php echo $tx['payment_status']; ?>
                                </span>
                            </td>
                            <td>
                                <span class="badge bg-<?php 
                                    echo match($tx['processing_status']) {
                                        'processed' => 'success',
                                        'received' => 'warning',
                                        'failed' => 'danger',
                                        'processing' => 'info',
                                        default => 'secondary'
                                    };
                                ?>">
                                    <?php echo $tx['processing_status']; ?>
                                </span>
                                <?php if ($tx['attempts'] > 1): ?>
                                <br><small class="text-muted"><?php echo $tx['attempts']; ?> attempts</small>
                                <?php endif; ?>
                            </td>
                            <td><?php echo htmlspecialchars($tx['customer_name']); ?></td>
                            <td><?php echo htmlspecialchars($tx['related_item'] ?? 'N/A'); ?></td>
                            <td><?php echo date('Y-m-d H:i', strtotime($tx['created_at'])); ?></td>
                            <td>
                                <div class="btn-group btn-group-sm">
                                    <?php if ($tx['payment_status'] === 'PENDING' || $tx['payment_status'] === 'INPROGRESS'): ?>
                                    <form method="post" action="?action=verify" class="d-inline" onsubmit="return confirm('Verify this transaction?');">
                                        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(generateCSRFToken(), ENT_QUOTES, 'UTF-8'); ?>">
                                        <input type="hidden" name="order_id" value="<?php echo htmlspecialchars($tx['order_id'], ENT_QUOTES, 'UTF-8'); ?>">
                                        <button type="submit" class="btn btn-success" title="Verify">
                                            <i class="fas fa-check"></i>
                                        </button>
                                    </form>
                                    <?php endif; ?>
                                    
                                    <?php if ($tx['payment_status'] === 'FAILED' || $tx['attempts'] > 5): ?>
                                    <form method="post" action="?action=retry" class="d-inline" onsubmit="return confirm('Retry this transaction?');">
                                        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(generateCSRFToken(), ENT_QUOTES, 'UTF-8'); ?>">
                                        <input type="hidden" name="order_id" value="<?php echo htmlspecialchars($tx['order_id'], ENT_QUOTES, 'UTF-8'); ?>">
                                        <button type="submit" class="btn btn-warning" title="Retry">
                                            <i class="fas fa-redo"></i>
                                        </button>
                                    </form>
                                    <?php endif; ?>
                                    
                                    <button type="button" class="btn btn-info js-tx-details" data-order-id="<?php echo htmlspecialchars($tx['order_id'], ENT_QUOTES, 'UTF-8'); ?>" title="Details">
                                        <i class="fas fa-eye"></i>
                                    </button>
                                </div>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            
            <!-- Pagination -->
            <?php if ($totalPages > 1): ?>
            <nav aria-label="Page navigation">
                <ul class="pagination justify-content-center">
                    <?php for ($i = 1; $i <= $totalPages; $i++): ?>
                    <li class="page-item <?php echo $i === $page ? 'active' : ''; ?>">
                        <a class="page-link" href="?<?php echo http_build_query(array_merge($_GET, ['page' => $i])); ?>">
                            <?php echo $i; ?>
                        </a>
                    </li>
                    <?php endfor; ?>
                </ul>
            </nav>
            <?php endif; ?>
        </div>
    </div>

    <!-- Webhook Logs -->
    <div class="card shadow">
        <div class="card-header py-3">
            <h6 class="m-0 font-weight-bold text-primary">Recent Webhook Activity (24h)</h6>
        </div>
        <div class="card-body">
            <div class="table-responsive">
                <table class="table table-sm table-hover">
                    <thead>
                        <tr>
                            <th>Time</th>
                            <th>Order ID</th>
                            <th>Status</th>
                            <th>HTTP</th>
                            <th>IP Address</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($webhookLogs as $log): ?>
                        <tr>
                            <td><?php echo date('H:i:s', strtotime($log['created_at'])); ?></td>
                            <td><code><?php echo htmlspecialchars($log['selcom_order_id'] ?? 'N/A'); ?></code></td>
                            <td>
                                <span class="badge bg-<?php 
                                    echo match($log['status']) {
                                        'PROCESSED' => 'success',
                                        'RECEIVED' => 'warning',
                                        'FAILED' => 'danger',
                                        default => 'secondary'
                                    };
                                ?>">
                                    <?php echo $log['status']; ?>
                                </span>
                            </td>
                            <td><?php echo $log['http_response_code'] ?? '-'; ?></td>
                            <td><?php echo htmlspecialchars($log['ip_address'] ?? 'N/A'); ?></td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>

<script>
document.addEventListener('click', function(e) {
    const btn = e.target.closest('.js-tx-details');
    if (!btn) return;
    const orderId = btn.dataset.orderId || '';
    if (!orderId) return;
    fetch(`../apis/payment_status.php?order_id=${encodeURIComponent(orderId)}`)
        .then(r => r.json())
        .then(data => {
            const details = JSON.stringify(data, null, 2);
            alert('Transaction Details:\n\n' + details);
        })
        .catch(err => alert('Error loading details: ' + err));
});
</script>

<?php
$content = ob_get_clean();
include __DIR__ . '/../core/layouts/admin.php';
?>
