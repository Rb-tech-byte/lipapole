<?php
/**
 * Developed by Renatus Bernard
 * Website: https://wolinet.com
 */

require_once '../../core/config.php';

// Auth Guard
use Core\Middleware\AuthMiddleware;

AuthMiddleware::requireAuth();
AuthMiddleware::requirePermission('view_reports');
$username    = $_SESSION['username'];
$user_id     = (int)$_SESSION['user_id'];
$isAdminView = \Core\Middleware\OwnershipValidator::isElevated();
$current_page = 'reports';

// Handle AJAX requests
if (isset($_GET['action'])) {
    header('Content-Type: application/json');
    $conn = getDBConnection();

    try {
        switch ($_GET['action']) {
            case 'getRevenueReport':
                $service = new \Modules\Reports\ReportService();
                $data = $service->getRevenueReport($user_id, $isAdminView);
                echo json_encode(['success' => true, 'data' => $data, 'currency' => getCurrency()]);
                exit();

            case 'getProductReport':
                $prod_sql = "SELECT product_name, color_code, SUM(count) as count, SUM(revenue) as revenue, SUM(profit) as profit
                        FROM (
                            SELECT pr.product_name,
                                   COALESCE(pr.color_code, '#999999') AS color_code,
                                   COUNT(*) AS count,
                                   SUM(p.total_amount) AS revenue,
                                   SUM(p.total_amount - COALESCE(pr.purchase_price, 0)) AS profit
                            FROM installment_plans p
                            INNER JOIN users u ON p.user_id = u.user_id
                            JOIN products pr ON p.product_id = pr.product_id
                            WHERE p.plan_status NOT IN ('canceled', 'pending')
                            " . ($isAdminView ? "" : " AND p.user_id = ?") . "
                            GROUP BY product_name, color_code
                        ) AS combined
                        GROUP BY product_name, color_code
                        ORDER BY revenue DESC";

                $stmt = $conn->prepare($prod_sql);
                if (!$stmt) { throw new Exception('Product SQL Error: ' . $conn->error); }
                if (!$isAdminView) {
                    $stmt->bind_param("i", $user_id);
                }
                $stmt->execute();
                $res = $stmt->get_result();
                $data = [];
                while ($row = $res->fetch_assoc()) {
                    $data[] = [
                        'product_name' => $row['product_name'],
                        'color_code'    => $row['color_code'],
                        'count'         => (int)$row['count'],
                        'revenue'       => round((float)($row['revenue'] ?? 0), 3),
                        'profit'        => round((float)($row['profit'] ?? 0), 3)
                    ];
                }
                $stmt->close();

                echo json_encode(['success' => true, 'data' => $data, 'currency' => getCurrency()]);
                exit();

            case 'getPaymentReport':
                $pay_sql = "SELECT 
                                CASE 
                                    WHEN ipp.payment_status = 'paid' THEN 'Paid' 
                                    WHEN ipp.payment_status = 'pending' THEN 'Pending'
                                    WHEN ipp.payment_status = 'awaiting_verification' THEN 'Awaiting Verification'
                                    WHEN ipp.payment_status = 'failed' THEN 'Failed'
                                    WHEN ipp.payment_status = 'refunded' THEN 'Refunded'
                                    ELSE 'Other'
                                END AS payment_status,
                                COUNT(*) AS count,
                                SUM(ipp.amount) AS amount
                            FROM installment_plan_payments ipp
                            INNER JOIN installment_plans p ON ipp.plan_id = p.plan_id
                            INNER JOIN users u ON p.user_id = u.user_id
                            WHERE 1=1
                            " . ($isAdminView ? "" : " AND p.user_id = ?") . "
                            GROUP BY payment_status";
                
                $stmt = $conn->prepare($pay_sql);
                if (!$stmt) { throw new Exception('Payment SQL Error: ' . $conn->error); }
                if (!$isAdminView) {
                    $stmt->bind_param("i", $user_id);
                }
                $stmt->execute();
                $res = $stmt->get_result();
                $data = [];
                while ($row = $res->fetch_assoc()) {
                    $data[] = [
                        'payment_status' => $row['payment_status'],
                        'count'          => (int)$row['count'],
                        'amount'         => round((float)($row['amount'] ?? 0), 3)
                    ];
                }
                $stmt->close();

                echo json_encode(['success' => true, 'data' => $data, 'currency' => getCurrency()]);
                exit();

            case 'getExpiryReport':
                $exp_sql = "SELECT p.plan_id as sl,
                        u.full_name AS member_name,
                        p.end_date as expiry_date,
                        p.total_amount,
                        p.plan_status as payment_status,
                        'Medium' as priority,
                        pr.product_name,
                        DATEDIFF(p.end_date, CURDATE()) AS days_left
                        FROM installment_plans p
                        INNER JOIN users u ON p.user_id = u.user_id
                        LEFT JOIN products pr ON p.product_id = pr.product_id
                        WHERE p.plan_status IN ('active', 'near_expiry') AND p.end_date BETWEEN CURDATE() AND DATE_ADD(CURDATE(), INTERVAL 90 DAY)";
                if ($isAdminView) {
                    $stmt = $conn->prepare($exp_sql . " ORDER BY p.end_date ASC");
                    $stmt->execute();
                } else {
                    $stmt = $conn->prepare($exp_sql . " AND p.user_id = ? ORDER BY p.end_date ASC");
                    $stmt->bind_param("i", $user_id);
                    $stmt->execute();
                }

                $result = $stmt->get_result();
                $data = [];
                while ($row = $result->fetch_assoc()) {
                    $data[] = [
                        'sl'               => (int)$row['sl'],
                        'member_name'    => $row['member_name'],
                        'invoice_no'       => '#' . $row['sl'],
                        'expiry_date'      => $row['expiry_date'],
                        'total_amount'     => round((float)($row['total_amount'] ?? 0), 3),
                        'payment_status'   => $row['payment_status'],
                        'priority'         => $row['priority'],
                        'product_name'     => $row['product_name'] ?? 'Uncategorized',
                        'days_left'        => (int)$row['days_left']
                    ];
                }
                $stmt->close();

                echo json_encode(['success' => true, 'data' => $data, 'currency' => getCurrency()]);
                exit();

            default:
                echo json_encode(['success' => false, 'message' => 'Invalid action']);
                exit();
        }
    } catch (Exception $e) {
        echo json_encode(\Core\Helpers\ErrorHelper::logAndRespond($e, 'Reports API'));
        exit();
    }
}

// Render HTML
$page_title = 'Reports & Analytics';
$breadcrumbs = ['Dashboard' => '../dashboard/', 'Reports' => null];

// Capture content
ob_start();
?>

<style>
    .report-tabs { display:flex; gap:8px; margin-bottom:24px; border-bottom:1px solid var(--border-color); overflow-x:auto; padding-bottom: 2px; }
    .report-tab {
        padding: 12px 20px;
        border: none;
        background: transparent;
        color: var(--text-muted);
        font-size: 14px;
        font-weight: 700;
        cursor: pointer;
        border-bottom: 3px solid transparent;
        transition: 0.2s;
        white-space: nowrap;
        display: flex;
        align-items: center;
        gap: 8px;
    }
    .report-tab:hover { color: var(--brand-navy); background: rgba(255,122,0,0.05); border-radius: 8px 8px 0 0; }
    .report-tab.active { color: var(--brand-orange); border-bottom-color: var(--brand-orange); }

    /* Modern Grid for Reports */
    .plans-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(300px, 1fr)); gap: 16px; margin-top: 20px; }
    .plan-card { background: #fff; border: 1px solid #e2e8f0; border-radius: 12px; padding: 20px; box-shadow: 0 1px 3px rgba(0,0,0,0.05); }
    .plan-header { display: flex; justify-content: space-between; align-items: flex-start; margin-bottom: 16px; }
    .plan-title { font-size: 16px; font-weight: 800; color: #1e293b; margin: 0 0 4px 0; }
    .plan-meta { font-size: 12px; color: #64748b; display: flex; align-items: center; gap: 8px; }
    .status-pill { padding: 4px 10px; border-radius: 20px; font-size: 11px; font-weight: 700; text-transform: uppercase; }
    .status-active { background: #dcfce7; color: #166534; }
    .status-canceled { background: #fee2e2; color: #991b1b; }
    
    .empty-state { text-align: center; padding: 40px; color: #64748b; font-size: 14px; }
</style>

<!-- Report Tabs -->
<div class="report-tabs">
    <button class="report-tab active" data-tab="revenue" onclick="switchTab('revenue')"><i class="fas fa-chart-area"></i> Revenue</button>
    <button class="report-tab" data-tab="product" onclick="switchTab('product')"><i class="fas fa-tags"></i> Products</button>
    <button class="report-tab" data-tab="payment" onclick="switchTab('payment')"><i class="fas fa-credit-card"></i> Payments</button>
    <button class="report-tab" data-tab="expiry" onclick="switchTab('expiry')"><i class="fas fa-hourglass-half"></i> Expiries</button>
</div>

<div id="tab-revenue" class="report-tab-panel active">
    <div class="card">
        <div class="card-header">
            <h3><i class="fas fa-chart-line"></i> Revenue Analysis</h3>
            <button class="btn btn-sm btn-primary" onclick="loadRevenueReport()"><i class="fas fa-sync"></i> Refresh</button>
        </div>
        <div class="card-body">
            <div id="revenueEmpty" class="empty-state" style="display:none;">No revenue data available.</div>
            <div id="revenueChartContainer" style="height:350px;">
                <canvas id="revenueChart"></canvas>
            </div>
        </div>
    </div>
</div>

<div id="tab-product" class="report-tab-panel" style="display:none;">
    <div class="card">
        <div class="card-header">
            <h3><i class="fas fa-box"></i> Product Breakdown</h3>
            <button class="btn btn-sm btn-primary" onclick="loadProductReport()"><i class="fas fa-sync"></i> Refresh</button>
        </div>
        <div class="card-body">
            <div id="productEmpty" class="empty-state" style="display:none;">No product data available.</div>
            <div id="productChartContainer" style="height:350px;">
                <canvas id="productChart"></canvas>
            </div>
        </div>
    </div>
</div>

<div id="tab-payment" class="report-tab-panel" style="display:none;">
    <div class="card">
        <div class="card-header">
            <h3><i class="fas fa-wallet"></i> Payment Status</h3>
            <button class="btn btn-sm btn-primary" onclick="loadPaymentReport()"><i class="fas fa-sync"></i> Refresh</button>
        </div>
        <div class="card-body">
            <div id="paymentEmpty" class="empty-state" style="display:none;">No payment data available.</div>
            <div id="paymentChartContainer" style="height:350px;">
                <canvas id="paymentChart"></canvas>
            </div>
        </div>
    </div>
</div>

<div id="tab-expiry" class="report-tab-panel" style="display:none;">
    <div class="card">
        <div class="card-header">
            <h3><i class="fas fa-hourglass-half"></i> Upcoming Expiries (90 Days)</h3>
            <button class="btn btn-sm btn-primary" onclick="loadExpiryReport()"><i class="fas fa-sync"></i> Refresh</button>
        </div>
        <div class="card-body">
            <div id="expiryGrid" class="plans-grid"></div>
        </div>
    </div>
</div>

<script src="https://cdnjs.cloudflare.com/ajax/libs/Chart.js/4.4.1/chart.umd.min.js"></script>

<script>
    var revenueChart = null;
    var productChart = null;
    var paymentChart = null;
    function escHtml(v) {
        return String(v ?? '')
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#39;');
    }

    $(document).ready(function() {
        loadAllReports();
    });

    function switchTab(tab) {
        $('.report-tab').removeClass('active');
        $(`.report-tab[data-tab="${tab}"]`).addClass('active');
        $('.report-tab-panel').hide();
        $(`#tab-${tab}`).show();
        
        // Lazy load for specific tabs if they weren't loaded
        if (tab === 'expiry' && $('#expiryGrid').is(':empty')) {
            loadExpiryReport();
        }
    }

    function loadAllReports() {
        loadRevenueReport();
        loadProductReport();
        loadPaymentReport();
        loadExpiryReport();
    }

    function loadRevenueReport() {
        $.getJSON('?action=getRevenueReport', function(r) {
            if (r.success) renderRevenueChart(r.data, r.currency);
        });
    }

    function loadProductReport() {
        $.getJSON('?action=getProductReport', function(r) {
            if (r.success) renderProductChart(r.data);
        });
    }

    function loadPaymentReport() {
        $.getJSON('?action=getPaymentReport', function(r) {
            if (r.success) renderPaymentChart(r.data);
        });
    }

    function loadExpiryReport() {
        $('#expiryGrid').html('<div class="empty-state" style="grid-column: 1 / -1;">Loading...</div>');
        $.getJSON('?action=getExpiryReport', function(r) {
            if (r.success) renderExpiryReport(r.data, r.currency);
        });
    }

    function renderRevenueChart(data, currency) {
        if (!data || data.length === 0) {
            $('#revenueChartContainer').hide();
            $('#revenueEmpty').show();
            return;
        }
        $('#revenueEmpty').hide();
        $('#revenueChartContainer').show();
        
        const ctx = document.getElementById('revenueChart').getContext('2d');
        if (revenueChart) revenueChart.destroy();
        revenueChart = new Chart(ctx, {
            type: 'line',
            data: {
                labels: data.map(d => d.month),
                datasets: [{
                    label: `Revenue (${currency})`,
                    data: data.map(d => d.revenue),
                    borderColor: '#FF7A00',
                    backgroundColor: 'rgba(255, 122, 0, 0.1)',
                    fill: true
                }]
            },
            options: { responsive: true, maintainAspectRatio: false }
        });
    }

    function renderProductChart(data) {
        if (!data || data.length === 0) {
            $('#productChartContainer').hide();
            $('#productEmpty').show();
            return;
        }
        $('#productEmpty').hide();
        $('#productChartContainer').show();

        const ctx = document.getElementById('productChart').getContext('2d');
        if (productChart) productChart.destroy();
        productChart = new Chart(ctx, {
            type: 'doughnut',
            data: {
                labels: data.map(d => d.product_name),
                datasets: [{
                    data: data.map(d => d.revenue),
                    backgroundColor: data.map(d => d.color_code || '#FF7A00')
                }]
            },
            options: { responsive: true, maintainAspectRatio: false }
        });
    }

    function renderPaymentChart(data) {
        if (!data || data.length === 0) {
            $('#paymentChartContainer').hide();
            $('#paymentEmpty').show();
            return;
        }
        $('#paymentEmpty').hide();
        $('#paymentChartContainer').show();

        const ctx = document.getElementById('paymentChart').getContext('2d');
        if (paymentChart) paymentChart.destroy();
        paymentChart = new Chart(ctx, {
            type: 'pie',
            data: {
                labels: data.map(d => d.payment_status),
                datasets: [{
                    data: data.map(d => d.amount),
                    backgroundColor: ['#10b981', '#f59e0b', '#ef4444']
                }]
            },
            options: { responsive: true, maintainAspectRatio: false }
        });
    }

    function renderExpiryReport(data, currency) {
        const grid = $('#expiryGrid');
        if (!data || data.length === 0) {
            grid.html('<div class="empty-state" style="grid-column: 1 / -1;">No upcoming expiries found.</div>');
            return;
        }

        const html = data.map(row => {
            let cls = 'status-active';
            if (row.payment_status === 'canceled') cls = 'status-canceled';
            
            return `
            <div class="plan-card">
                <div class="plan-header">
                    <div>
                        <h3 class="plan-title">${escHtml(row.member_name)}</h3>
                        <div class="plan-meta">
                            <span class="status-pill ${cls}">${escHtml(row.payment_status)}</span>
                            <span>•</span>
                            <span style="color:#FF7A00;">${escHtml(row.invoice_no)}</span>
                        </div>
                    </div>
                </div>
                <div style="font-size:13px; margin-bottom: 8px; color: #475569;">
                    <div style="margin-bottom:4px;"><strong>Product:</strong> ${escHtml(row.product_name)}</div>
                    <div style="margin-bottom:4px;"><strong>Total Amount:</strong> ${escHtml(currency)} ${Number(row.total_amount || 0).toLocaleString()}</div>
                    <div><strong>Expiry Date:</strong> ${escHtml(row.expiry_date)} <span style="color:#ef4444; font-weight:600;">(${Number(row.days_left || 0)} days left)</span></div>
                </div>
            </div>`;
        }).join('');
        grid.html(html);
    }
</script>

<?php
$content = ob_get_clean();
include CORE_PATH . 'layouts/admin.php';
?>
