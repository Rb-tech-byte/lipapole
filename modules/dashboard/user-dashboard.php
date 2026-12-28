<?php
/**
 * User / Customer Dashboard — Real-time, fully interactive
 * All data from DB — no mocked values. Auto-refreshes every 30s.
 */

require_once '../../core/config.php';

use Core\Middleware\AuthMiddleware;
use Core\Permissions;
use Core\Database;

AuthMiddleware::requireRole(Permissions::ROLE_CUSTOMER);

$userId = (int)$_SESSION['user_id'];
$userName = htmlspecialchars($_SESSION['full_name'] ?? $_SESSION['username'] ?? 'Customer');
$branding = getSiteBranding();

$db = Database::getInstance();
$conn = $db->getConnection();

/* ══════════════════════════════════════════════════════════════════════════════
   AJAX — ?action=getUserStats   (called every 30 s by the frontend)
══════════════════════════════════════════════════════════════════════════════ */
if (isset($_GET['action']) && $_GET['action'] === 'getUserStats') {
    header('Content-Type: application/json');

    $stats = [
        'total_plans' => 0,
        'active_plans' => 0,
        'total_paid' => 0,
        'outstanding' => 0,
        'next_payment' => null
    ];

    // ── Installment Plan Stats ──
    $stmt = $conn->prepare(
        "SELECT 
            COUNT(*) as total_plans,
            SUM(CASE WHEN plan_status = 'active' THEN 1 ELSE 0 END) as active_plans,
            SUM(CASE WHEN plan_status IN ('active', 'near_expiry', 'expired', 'completed') THEN total_amount ELSE 0 END) as total_plan_value,
            SUM(CASE WHEN plan_status IN ('active', 'near_expiry', 'expired', 'completed') THEN initial_deposit_amount ELSE 0 END) as total_deposits
         FROM installment_plans 
         WHERE user_id = ?"
    );
    $stmt->bind_param('i', $userId);
    $stmt->execute();
    $planStats = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if ($planStats) {
        $stats['total_plans'] = (int)$planStats['total_plans'];
        $stats['active_plans'] = (int)$planStats['active_plans'];
    }

    // ── Payment Totals ──
    $stmt = $conn->prepare(
        "SELECT COALESCE(SUM(ipp.amount), 0) as total_paid
         FROM installment_plan_payments ipp
         JOIN installment_plans ip ON ip.plan_id = ipp.plan_id
         WHERE ip.user_id = ? AND ip.plan_status != 'canceled' AND ipp.payment_status = 'paid'"
    );
    $stmt->bind_param('i', $userId);
    $stmt->execute();
    $paymentStats = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    $stats['total_paid'] = (float)($paymentStats['total_paid'] ?? 0);
    $stats['outstanding'] = max(0, (float)($planStats['total_plan_value'] ?? 0) - $stats['total_paid']);

    // ── Next Payment ──
    $stmt = $conn->prepare(
        "SELECT ip.plan_id, ip.product_name, ip.total_amount, ip.initial_deposit_amount, ip.plan_status, ip.start_date, ip.end_date,
                (SELECT COALESCE(SUM(ipp.amount), 0) FROM installment_plan_payments ipp WHERE ipp.plan_id = ip.plan_id AND ipp.payment_status = 'paid') as paid_amount
         FROM installment_plans ip
         WHERE ip.user_id = ? 
           AND ip.plan_status IN ('pending', 'active', 'near_expiry', 'expired')
         ORDER BY ip.end_date ASC"
    );
    $stmt->bind_param('i', $userId);
    $stmt->execute();
    $res = $stmt->get_result();
    while ($row = $res->fetch_assoc()) {
        $totalAmount = (float)$row['total_amount'];
        $initialDeposit = (float)$row['initial_deposit_amount'];
        $paidAmount = (float)$row['paid_amount'];
        
        if ($row['plan_status'] === 'pending') {
            if ($paidAmount < $initialDeposit) {
                $stats['next_payment'] = [
                    'amount' => $initialDeposit - $paidAmount,
                    'due_date' => $row['start_date'],
                    'product_name' => $row['product_name'] . ' (Deposit)',
                    'plan_id' => (int)$row['plan_id'],
                    'payment_id' => 0
                ];
                break;
            }
        } else {
            if ($paidAmount < $totalAmount) {
                $stats['next_payment'] = [
                    'amount' => $totalAmount - $paidAmount,
                    'due_date' => $row['end_date'],
                    'product_name' => $row['product_name'],
                    'plan_id' => (int)$row['plan_id'],
                    'payment_id' => 0
                ];
                break;
            }
        }
    }
    $stmt->close();

    // ── Recent Plans (5) ──
    $recentPlans = [];
    $stmt = $conn->prepare(
        "SELECT ip.plan_id, ip.product_name, ip.plan_status, ip.duration_months, ip.total_amount,
            COALESCE(SUM(ipp_paid.amount), 0) as paid_so_far
         FROM installment_plans ip
         LEFT JOIN installment_plan_payments ipp_paid ON ipp_paid.plan_id = ip.plan_id AND ipp_paid.payment_status = 'paid'
         WHERE ip.user_id = ?
         GROUP BY ip.plan_id
         ORDER BY ip.created_at DESC LIMIT 5"
    );
    $stmt->bind_param('i', $userId);
    $stmt->execute();
    $res = $stmt->get_result();
    while ($row = $res->fetch_assoc()) $recentPlans[] = $row;
    $stmt->close();

    // ── Recent Payments (5) ──
    $recentPayments = [];
    $stmt = $conn->prepare(
        "SELECT ipp.amount, ipp.payment_status, ipp.payment_method, ipp.created_at, ip.product_name
         FROM installment_plan_payments ipp
         JOIN installment_plans ip ON ip.plan_id = ipp.plan_id
         WHERE ip.user_id = ?
         ORDER BY ipp.created_at DESC LIMIT 5"
    );
    $stmt->bind_param('i', $userId);
    $stmt->execute();
    $res = $stmt->get_result();
    while ($row = $res->fetch_assoc()) $recentPayments[] = $row;
    $stmt->close();

    echo json_encode([
        'success' => true,
        'stats' => $stats,
        'recent_plans' => $recentPlans,
        'recent_payments' => $recentPayments
    ]);
    exit;
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="csrf-token" content="<?= htmlspecialchars(generateCSRFToken()) ?>">
    <title>My Dashboard — <?= htmlspecialchars($branding['site_name'] ?? 'Lipa') ?></title>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css">
    <link rel="stylesheet" href="<?php echo ASSET_URL; ?>css/main.css?v=8.1">
    <script>
        window.LipaConfig = {
            baseUrl: <?= json_encode(BASE_URL) ?>,
            csrfToken: <?= json_encode(generateCSRFToken()) ?>
        };
    </script>
    <style>
        :root {
            --brand-navy: #111111;
            --brand-orange: #FF7A00;
            --bg-light: #f8fafc;
            --card-bg: #ffffff;
            --text-main: #1e293b;
            --text-muted: #64748b;
            --border-color: #e2e8f0;
        }
        body.dashboard-body { background: var(--bg-light); color: var(--text-main); }
        
        .dashboard-container { padding: 24px; max-width: 1400px; margin: 0 auto; animation: fadeInUp 0.4s ease forwards; }
        @keyframes fadeInUp { from { opacity: 0; transform: translateY(12px); } to { opacity: 1; transform: translateY(0); } }
        
        .welcome-section { padding: 30px 0 25px; }
        .welcome-section h1 { font-size: 2.1rem; font-weight: 800; margin-bottom: 8px; color: var(--brand-navy); }
        .welcome-section p { color: var(--text-muted); font-size: 1.05rem; }

        .db-header-actions { display: flex; align-items: center; gap: 10px; flex-wrap: wrap; }
.db-logout-btn { display: inline-flex; align-items: center; gap: 6px; padding: 6px 14px; border-radius: 20px; background: rgba(239,68,68,0.1); color: #ef4444; font-size: 0.8rem; font-weight: 700; text-decoration: none; transition: 0.2s; border: 1px solid rgba(239,68,68,0.2); }
.db-logout-btn:hover { background: rgba(239,68,68,0.2); }
/* Stats Grid */
        .admin-stats { display: grid; grid-template-columns: repeat(auto-fit, minmax(220px, 1fr)); gap: 18px; margin-bottom: 28px; }
        .astat { background: var(--card-bg); border: 1px solid var(--border-color); border-radius: 16px; padding: 20px; display: flex; align-items: center; gap: 16px; transition: .3s; }
        .astat:hover { border-color: rgba(255,122,0,.4); transform: translateY(-3px); box-shadow: 0 10px 15px -3px rgba(0,0,0,.05); }
        .astat-icon { width: 50px; height: 50px; border-radius: 14px; display: flex; align-items: center; justify-content: center; font-size: 1.3rem; flex-shrink: 0; }
        .astat-info h3 { font-size: 1.5rem; font-weight: 800; color: var(--brand-navy); margin: 0 0 2px 0; }
        .astat-info p { font-size: .8rem; color: var(--text-muted); margin: 0; text-transform: uppercase; letter-spacing: .5px; font-weight: 600; }

        /* Alerts */
        .next-payment-alert { background: linear-gradient(135deg, #FF7A00, #ff9f1a); color: white; border-radius: 16px; padding: 24px; margin-bottom: 24px; display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 16px; }
        .next-payment-alert.paid { background: linear-gradient(135deg, #10b981, #059669); }
        .next-payment-info h3 { font-size: 1rem; font-weight: 600; opacity: 0.95; margin-bottom: 6px; display: flex; align-items: center; gap: 8px; }
        .next-payment-info .amount { font-size: 1.7rem; font-weight: 800; }
        .next-payment-info .product { font-size: 0.9rem; opacity: 0.9; margin-top: 6px; }
        .pay-now-btn { background: white; color: var(--brand-navy); border: none; padding: 12px 24px; border-radius: 12px; font-weight: 700; cursor: pointer; text-decoration: none; display: inline-flex; align-items: center; gap: 8px; transition: transform 0.2s; }
        .pay-now-btn:hover { transform: scale(1.05); }

        /* Quick Actions */
        .quick-actions { display: grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap: 12px; margin-bottom: 30px; }
        .quick-action-btn { background: var(--card-bg); border: 1px solid var(--border-color); border-radius: 14px; padding: 16px 20px; display: flex; align-items: center; gap: 12px; text-decoration: none; color: var(--brand-navy); transition: all 0.2s; }
        .quick-action-btn:hover { border-color: #FF7A00; transform: translateY(-2px); box-shadow: 0 4px 10px rgba(255,122,0,.1); }
        .quick-action-btn i { width: 36px; height: 36px; border-radius: 10px; background: rgba(255,122,0,.12); color: #FF7A00; display: flex; align-items: center; justify-content: center; font-size: 16px; }
        .quick-action-btn span { font-weight: 600; font-size: 0.95rem; }

        /* Sections */
        .section { margin-bottom: 30px; }
        .section-header { display: flex; justify-content: space-between; align-items: center; margin-bottom: 16px; }
        .section-title { font-size: 1.15rem; font-weight: 700; color: var(--brand-navy); display: flex; align-items: center; gap: 10px; }
        .section-title i { color: #FF7A00; }
        .view-all-link { font-size: 0.9rem; color: #FF7A00; text-decoration: none; font-weight: 600; }
        .view-all-link:hover { text-decoration: underline; }
        .card { background: var(--card-bg); border: 1px solid var(--border-color); border-radius: 16px; overflow: hidden; }

        /* Tables (Responsive) */
        .table-responsive { overflow-x: auto; }
        .data-table { width: 100%; border-collapse: collapse; }
        .data-table th { text-align: left; padding: 14px 16px; font-size: 0.75rem; font-weight: 700; text-transform: uppercase; letter-spacing: 0.5px; color: var(--text-muted); border-bottom: 1px solid var(--border-color); background: rgba(0,0,0,0.01); }
        .data-table td { padding: 16px; border-bottom: 1px solid var(--border-color); font-size: 0.9rem; vertical-align: middle; }
        .data-table tr:last-child td { border-bottom: none; }
        .data-table tbody tr:hover { background: rgba(255,122,0,0.02); }
        
        .badge { display: inline-flex; align-items: center; padding: 4px 10px; border-radius: 20px; font-size: 0.75rem; font-weight: 700; text-transform: uppercase; letter-spacing: 0.5px; }
        .badge-success { background: rgba(16, 185, 129, 0.15); color: #10b981; border: 1px solid rgba(16, 185, 129, 0.2); }
        .badge-warning { background: rgba(245, 158, 11, 0.15); color: #f59e0b; border: 1px solid rgba(245, 158, 11, 0.2); }
        .badge-danger { background: rgba(239, 68, 68, 0.15); color: #ef4444; border: 1px solid rgba(239, 68, 68, 0.2); }
        .badge-info { background: rgba(59, 130, 246, 0.15); color: #3b82f6; border: 1px solid rgba(59, 130, 246, 0.2); }
        .badge-default { background: rgba(100, 116, 139, 0.15); color: #64748b; border: 1px solid rgba(100, 116, 139, 0.2); }

        .progress-bar { height: 6px; background: rgba(0,0,0,0.05); border-radius: 3px; overflow: hidden; margin-top: 6px; }
        .progress-fill { height: 100%; background: linear-gradient(90deg, #FF7A00, #ff9f1a); border-radius: 3px; transition: width 0.5s ease; }
        .progress-text { font-size: 0.75rem; color: var(--text-muted); margin-top: 4px; }

        .empty-state { text-align: center; padding: 40px 20px; }
        .empty-state i { font-size: 40px; color: var(--text-muted); margin-bottom: 16px; opacity: 0.5; }
        .empty-state h4 { color: var(--brand-navy); font-weight: 700; margin-bottom: 6px; }
        .empty-state p { color: var(--text-muted); font-size: 0.9rem; margin: 0; }
        
        .pulse { animation: pulse 1.5s infinite; }
        @keyframes pulse { 0% { opacity: 0.6; } 50% { opacity: 0.3; } 100% { opacity: 0.6; } }

        /* Mobile Cards Layout (Fallback) */
        @media (max-width: 768px) {
            .data-table thead { display: none; }
            .data-table, .data-table tbody, .data-table tr, .data-table td { display: block; width: 100%; }
            .data-table tr { margin-bottom: 12px; border: 1px solid var(--border-color); border-radius: 12px; padding: 12px; }
            .data-table td { text-align: right; padding: 8px 0; border: none; border-bottom: 1px solid rgba(0,0,0,0.05); display: flex; justify-content: space-between; align-items: center; gap: 10px; }
            .data-table td:last-child { border-bottom: none; }
            .data-table td::before { content: attr(data-label); font-weight: 700; color: var(--text-muted); font-size: 0.75rem; text-transform: uppercase; }
            .progress-bar { width: 100px; }
        }
    </style>
</head>
<body class="dashboard-body">
    <?php include '../system/mobile-menu.php'; ?>
    <div class="app-container">
        <?php include '../system/sidebar.php'; ?>
        <div class="main-content">
            <div class="dashboard-container">
                
                <div class="welcome-section" style="display:flex; justify-content:space-between; align-items:flex-start; flex-wrap:wrap; gap:12px;">
                    <div>
                        <h1>Welcome back, <?= $userName ?> 👋</h1>
                        <p>Here's a real-time overview of your account and activity.</p>
                    </div>
                    <div class="db-header-actions">
                        <a href="../auth/logout.php" class="db-logout-btn"><i class="fas fa-sign-out-alt"></i> Logout</a>
                    </div>
                </div>

                <div id="alert-container">
                    <!-- Next payment alert injected here -->
                </div>

                <div class="admin-stats">
                    <div class="astat">
                        <div class="astat-icon" style="background:rgba(255,122,0,.15);color:#FF7A00;"><i class="fas fa-file-invoice-dollar"></i></div>
                        <div class="astat-info"><h3 id="s-plans" class="pulse">—</h3><p>Total Plans</p></div>
                    </div>
                    <div class="astat">
                        <div class="astat-icon" style="background:rgba(16,185,129,.15);color:#10b981;"><i class="fas fa-check-circle"></i></div>
                        <div class="astat-info"><h3 id="s-active" class="pulse">—</h3><p>Active Plans</p></div>
                    </div>
                    <div class="astat">
                        <div class="astat-icon" style="background:rgba(6,182,212,.15);color:#06b6d4;"><i class="fas fa-money-bill-wave"></i></div>
                        <div class="astat-info"><h3 id="s-paid" class="pulse">—</h3><p>Total Paid (Tsh)</p></div>
                    </div>
                    <div class="astat" id="astat-outstanding">
                        <div class="astat-icon" style="background:rgba(239,68,68,.15);color:#ef4444;"><i class="fas fa-wallet"></i></div>
                        <div class="astat-info"><h3 id="s-out" class="pulse">—</h3><p>Outstanding (Tsh)</p></div>
                    </div>
                </div>

                <div class="quick-actions">
                    <a href="../installments/add.php" class="quick-action-btn"><i class="fas fa-plus"></i><span>New Installment Plan</span></a>
                    <a href="../products/catalog.php" class="quick-action-btn"><i class="fas fa-shopping-bag"></i><span>Browse Products</span></a>
                    <a href="../operations/account.php" class="quick-action-btn"><i class="fas fa-user-cog"></i><span>Account Settings</span></a>
                </div>

                <div class="section">
                    <div class="section-header">
                        <h2 class="section-title"><i class="fas fa-file-invoice-dollar"></i> My Installment Plans</h2>
                        <a href="../installments/" class="view-all-link">View All <i class="fas fa-arrow-right"></i></a>
                    </div>
                    <div class="card">
                        <div class="table-responsive">
                            <table class="data-table">
                                <thead><tr><th>Product</th><th>Status</th><th>Total</th><th>Paid</th><th>Progress</th></tr></thead>
                                <tbody id="tb-plans"><tr><td colspan="5" style="text-align:center;padding:40px;"><i class="fas fa-spinner fa-spin"></i></td></tr></tbody>
                            </table>
                        </div>
                    </div>
                </div>

                <div class="section">
                    <div class="section-header">
                        <h2 class="section-title"><i class="fas fa-history"></i> Recent Payments</h2>
                        <a href="../payments/" class="view-all-link">View All <i class="fas fa-arrow-right"></i></a>
                    </div>
                    <div class="card">
                        <div class="table-responsive">
                            <table class="data-table">
                                <thead><tr><th>Product</th><th>Amount</th><th>Method</th><th>Status</th><th>Date</th></tr></thead>
                                <tbody id="tb-payments"><tr><td colspan="5" style="text-align:center;padding:40px;"><i class="fas fa-spinner fa-spin"></i></td></tr></tbody>
                            </table>
                        </div>
                    </div>
                </div>

            </div>
        </div>
    </div>

    <script src="https://code.jquery.com/jquery-3.7.1.min.js"></script>
    <script src="<?php echo BASE_URL; ?>assets/vendor/sweetalert2/sweetalert2.all.min.js"></script>
    <script>
        if (window.jQuery) {
            $.ajaxSetup({
                headers: {
                    'X-CSRF-Token': $('meta[name="csrf-token"]').attr('content') || ''
                }
            });
        }
        const fmtMoney = v => parseFloat(v||0).toLocaleString('en-US');
        const fmtDate  = d => d ? new Date(d).toLocaleDateString('en-GB',{day:'2-digit',month:'short',year:'numeric'}) : '—';
        const esc      = t => String(t ?? '')
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#39;');
        
        function getStatusBadge(status) {
            const s = (status || '').toString().toLowerCase();
            const colors = {
                'active': 'success', 'completed': 'info', 'pending': 'warning',
                'pending_review': 'warning', 'awaiting_verification': 'warning', 'near_expiry': 'warning',
                'canceled': 'danger', 'cancelled': 'danger', 'expired': 'danger', 'failed': 'danger', 'suspended': 'danger',
                'refunded': 'default', 'paid': 'success'
            };
            return `<span class="badge badge-${colors[s] || 'default'}">${esc(s.replace(/_/g, ' '))}</span>`;
        }

        let lastDataStr = null;

        function loadDashboardData() {
            $.ajax({
                url: '?action=getUserStats',
                dataType: 'json',
                success: function(res) {
                    if (!res.success) return;
                    const ds = JSON.stringify(res);
                    if (ds === lastDataStr) return; // Prevent DOM repaints if no changes
                    lastDataStr = ds;

                    const s = res.stats;
                    
                    // Stats
                    $('.pulse').removeClass('pulse');
                    $('#s-plans').text(s.total_plans);
                    $('#s-active').text(s.active_plans);
                    $('#s-paid').text(fmtMoney(s.total_paid));
                    $('#s-out').text(fmtMoney(s.outstanding));

                    // Alerts
                    let alertHtml = '';
                    if (s.next_payment) {
                        alertHtml = `
                        <div class="next-payment-alert">
                            <div class="next-payment-info">
                                <h3><i class="fas fa-clock"></i> Next Payment Due</h3>
                                <div class="amount">${fmtMoney(s.next_payment.amount)} Tsh</div>
                                <div class="product">${esc(s.next_payment.product_name)} • Due ${fmtDate(s.next_payment.due_date)}</div>
                            </div>
                            <a href="../payments/make_payment.php?plan_id=${s.next_payment.plan_id}&payment_id=${s.next_payment.payment_id}" class="pay-now-btn">
                                <i class="fas fa-credit-card"></i> Pay Now
                            </a>
                        </div>`;
                    } else if (s.active_plans > 0) {
                        alertHtml = `
                        <div class="next-payment-alert paid">
                            <div class="next-payment-info">
                                <h3><i class="fas fa-check-circle"></i> All Caught Up!</h3>
                                <div class="amount">No Pending Payments</div>
                                <div class="product">Your active plans are up to date</div>
                            </div>
                            <a href="../installments/" class="pay-now-btn">
                                <i class="fas fa-eye"></i> View Plans
                            </a>
                        </div>`;
                    }
                    $('#alert-container').html(alertHtml);

                    // Recent Plans
                    if (res.recent_plans.length === 0) {
                        $('#tb-plans').html(`<tr><td colspan="5"><div class="empty-state"><i class="fas fa-file-invoice"></i><h4>No Installment Plans Yet</h4><p>Start a new plan to purchase equipment.</p></div></td></tr>`);
                    } else {
                        let html = '';
                        res.recent_plans.forEach(p => {
                            const total = parseFloat(p.total_amount);
                            const paid = parseFloat(p.paid_so_far);
                            const pct = total > 0 ? Math.min((paid/total)*100, 100) : 0;
                            html += `<tr>
                                <td data-label="Product"><strong>${esc(p.product_name)}</strong><br><small style="color:var(--text-muted);">${p.duration_months} months</small></td>
                                <td data-label="Status">${getStatusBadge(p.plan_status)}</td>
                                <td data-label="Total">${fmtMoney(total)} Tsh</td>
                                <td data-label="Paid">${fmtMoney(paid)} Tsh</td>
                                <td data-label="Progress">
                                    <div style="text-align:right;">
                                        <div class="progress-bar"><div class="progress-fill" style="width:${pct}%"></div></div>
                                        <div class="progress-text">${pct.toFixed(1)}%</div>
                                    </div>
                                </td>
                            </tr>`;
                        });
                        $('#tb-plans').html(html);
                    }

                    // Recent Payments
                    if (res.recent_payments.length === 0) {
                        $('#tb-payments').html(`<tr><td colspan="5"><div class="empty-state"><i class="fas fa-receipt"></i><h4>No Payments Yet</h4><p>Your payment history will appear here.</p></div></td></tr>`);
                    } else {
                        let html = '';
                        res.recent_payments.forEach(p => {
                            html += `<tr>
                                <td data-label="Product"><strong>${esc(p.product_name)}</strong></td>
                                <td data-label="Amount">${fmtMoney(p.amount)} Tsh</td>
                                <td data-label="Method">${esc(p.payment_method||'N/A')}</td>
                                <td data-label="Status">${getStatusBadge(p.payment_status)}</td>
                                <td data-label="Date">${fmtDate(p.created_at)}</td>
                            </tr>`;
                        });
                        $('#tb-payments').html(html);
                    }
                }
            });
        }

        $(document).ready(function() {
            loadDashboardData();
            setInterval(loadDashboardData, 30000); // 30 seconds
        });
    </script>
</body>
</html>
