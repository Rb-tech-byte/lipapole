<?php
/**
 * Admin Dashboard — Real-time, fully interactive
 * All data from DB — no mocked values. Auto-refreshes every 30s.
 */

require_once '../../core/config.php';

use Core\Middleware\AuthMiddleware;
use Core\Permissions;
use Core\Database;

AuthMiddleware::requireElevated();

$userId   = (int)$_SESSION['user_id'];
$userName = htmlspecialchars($_SESSION['full_name'] ?? $_SESSION['username'] ?? 'Admin');
$userRole = $_SESSION['role'] ?? 'staff';
$branding = getSiteBranding();
$isAdmin  = ($userRole === Permissions::ROLE_ADMIN);
if (!defined('ASSET_URL')) define('ASSET_URL', BASE_URL . 'assets/');

$db   = Database::getInstance();
$conn = $db->getConnection();

/* ══════════════════════════════════════════════════════════════════════════════
   AJAX — ?action=getStats   (called every 30 s by the frontend)
══════════════════════════════════════════════════════════════════════════════ */
if (isset($_GET['action']) && $_GET['action'] === 'getStats') {
    header('Content-Type: application/json');

    /* ── Users ── */
    $u = $conn->query("SELECT
            COUNT(*) AS total,
            SUM(u.is_active = 1) AS active,
            SUM(COALESCE(r.role_slug, u.role) = 'customer') AS customers,
            SUM(COALESCE(r.role_slug, u.role) IN ('admin','staff')) AS staff
        FROM users u
        LEFT JOIN roles r ON r.id = u.role_id")->fetch_assoc();

    /* ── Plans ── */
    $p = $conn->query("SELECT
            COUNT(*) AS total,
            SUM(plan_status = 'active') AS active,
            SUM(plan_status = 'pending') AS pending,
            SUM(plan_status = 'completed') AS completed,
            COALESCE(SUM(CASE WHEN plan_status != 'canceled' THEN total_amount ELSE 0 END), 0) AS plan_value
        FROM installment_plans")->fetch_assoc();

    /* ── Payments ── */
    $pay = $conn->query("SELECT
            COUNT(*) AS total,
            SUM(payment_status = 'paid') AS paid,
            SUM(payment_status IN ('pending', 'awaiting_verification')) AS pending,
            SUM(payment_status = 'failed') AS failed,
            COALESCE(SUM(CASE WHEN payment_status='paid' THEN amount END), 0) AS revenue
        FROM installment_plan_payments")->fetch_assoc();

    /* ── Today revenue ── */
    $today = $conn->query("SELECT COALESCE(SUM(amount),0) AS rev
        FROM installment_plan_payments
        WHERE payment_status='paid' AND DATE(COALESCE(paid_at, created_at))=CURDATE()")->fetch_assoc();

    /* ── 7-day revenue chart ── */
    $chart = [];
    for ($i = 6; $i >= 0; $i--) {
        $d   = date('Y-m-d', strtotime("-{$i} days"));
        $lbl = date('D d', strtotime("-{$i} days"));
        $s   = $conn->prepare("SELECT COALESCE(SUM(amount),0) AS r
            FROM installment_plan_payments
            WHERE payment_status='paid' AND DATE(COALESCE(paid_at, created_at))=?");
        $s->bind_param('s', $d);
        $s->execute();
        $chart[] = ['label' => $lbl, 'value' => (float)$s->get_result()->fetch_assoc()['r']];
        $s->close();
    }

    /* ── Pending verifications ── */
    $pv = $conn->query("SELECT COUNT(*) AS n FROM installment_plan_payments
        WHERE payment_status = 'awaiting_verification'
        OR (payment_status = 'pending' AND (selcom_order_id IS NOT NULL OR transaction_reference IS NOT NULL) AND created_at < DATE_SUB(NOW(), INTERVAL 10 MINUTE))")->fetch_assoc();

    /* ── Recent Plans (5) ── */
    $rPlans = [];
    $rp = $conn->query("SELECT ip.plan_id, ip.product_name, ip.plan_status,
            ip.total_amount, ip.created_at, u.full_name AS cname
        FROM installment_plans ip
        JOIN users u ON u.user_id = ip.user_id
        ORDER BY ip.created_at DESC LIMIT 5");
    while ($r = $rp->fetch_assoc()) $rPlans[] = $r;

    /* ── Recent Payments (5) ── */
    $rPay = [];
    $rp2 = $conn->query("SELECT ipp.payment_id, ipp.amount, ipp.payment_status,
            ipp.created_at, ip.product_name, u.full_name AS cname
        FROM installment_plan_payments ipp
        JOIN installment_plans ip ON ip.plan_id = ipp.plan_id
        JOIN users u ON u.user_id = ip.user_id
        ORDER BY ipp.created_at DESC LIMIT 5");
    while ($r = $rp2->fetch_assoc()) $rPay[] = $r;

    /* ── Recent Users (5) ── */
    $rUsers = [];
    $ru = $conn->query("SELECT u.user_id, u.full_name, u.username, u.email, COALESCE(r.role_slug, u.role) AS role, u.created_at, u.is_active
        FROM users u
        LEFT JOIN roles r ON r.id = u.role_id
        ORDER BY u.created_at DESC LIMIT 5");
    while ($r = $ru->fetch_assoc()) $rUsers[] = $r;

    /* ── Recent Activity (8) ── */
    $rActivity = [];
    $ra = $conn->query("SELECT al.action, al.details, al.timestamp,
            COALESCE(u.full_name, al.username) AS actor
        FROM activity_logs al
        LEFT JOIN users u ON u.user_id = al.user_id
        ORDER BY al.timestamp DESC LIMIT 8");
    if ($ra) while ($r = $ra->fetch_assoc()) $rActivity[] = $r;

    echo json_encode([
        'success' => true,
        'ts'      => date('H:i:s'),
        'stats'   => [
            'users'           => (int)$u['total'],
            'users_active'    => (int)$u['active'],
            'customers'       => (int)$u['customers'],
            'staff'           => (int)$u['staff'],
            'plans'           => (int)$p['total'],
            'plans_active'    => (int)$p['active'],
            'plans_pending'   => (int)$p['pending'],
            'plans_completed' => (int)$p['completed'],
            'plan_value'      => (float)$p['plan_value'],
            'payments'        => (int)$pay['total'],
            'payments_paid'   => (int)$pay['paid'],
            'payments_pend'   => (int)$pay['pending'],
            'payments_failed' => (int)$pay['failed'],
            'revenue'         => (float)$pay['revenue'],
            'today_rev'       => (float)$today['rev'],
            'pend_verify'     => (int)$pv['n'],
        ],
        'chart'    => $chart,
        'plans'    => $rPlans,
        'payments' => $rPay,
        'users'    => $rUsers,
        'activity' => $rActivity,
    ]);
    exit();
}

/* ══════════════════════════════════════════════════════════════════════════════
   HTML PAGE
══════════════════════════════════════════════════════════════════════════════ */
$page_title  = 'Admin Dashboard';
$breadcrumbs = [];

ob_start();
?>
<!-- ═══════════════════════════════════════════════
     STYLES
═══════════════════════════════════════════════ -->
<style>
:root {
    --d-orange: #FF7A00;
    --d-navy:   #001f3f;
    --d-green:  #10b981;
    --d-red:    #ef4444;
    --d-amber:  #f59e0b;
    --d-blue:   #3b82f6;
    --d-purple: #8b5cf6;
    --d-teal:   #0ea5e9;
    --d-slate:  #64748b;
    --d-card:   rgba(255,255,255,0.8);
    --d-border: rgba(0,0,0,0.06);
    --d-radius: 20px;
    --d-shadow: 0 4px 24px rgba(0,0,0,0.06);
}

/* ── Greeting strip ── */
.db-greeting {
    display:flex; align-items:flex-start; justify-content:space-between; flex-wrap:wrap;
    gap:12px; margin-bottom:26px;
}
.db-greeting-text h2 {
    font-size:1.65rem; font-weight:800; color:#1e293b; margin:0; letter-spacing:-.4px;
}
.db-greeting-text p { color:var(--d-slate); font-size:.93rem; margin:4px 0 0; }
.db-header-actions { display: flex; align-items: center; gap: 10px; flex-wrap: wrap; }
.db-logout-btn { display: inline-flex; align-items: center; gap: 6px; padding: 6px 14px; border-radius: 20px; background: rgba(239,68,68,0.1); color: #ef4444; font-size: 0.8rem; font-weight: 700; text-decoration: none; transition: 0.2s; border: 1px solid rgba(239,68,68,0.2); }
.db-logout-btn:hover { background: rgba(239,68,68,0.2); }
.db-live-dot {
    display:inline-flex; align-items:center; gap:7px;
    background:rgba(16,185,129,.1); color:#059669;
    padding:5px 14px; border-radius:20px; font-size:.78rem; font-weight:700;
}
.db-live-dot::before {
    content:''; width:8px; height:8px; border-radius:50%; background:#10b981;
    animation:pulse-dot 1.4s ease infinite;
}
@keyframes pulse-dot { 0%,100%{opacity:1;transform:scale(1)} 50%{opacity:.5;transform:scale(1.4)} }

/* ── Alert banners ── */
.db-alerts { display:flex; flex-direction:column; gap:10px; margin-bottom:20px; }
.db-alert {
    display:flex; align-items:center; gap:12px; padding:13px 18px;
    border-radius:14px; font-size:.88rem; font-weight:600;
    transition:.3s; cursor:pointer;
}
.db-alert.warn { background:rgba(245,158,11,.1); border:1px solid rgba(245,158,11,.25); color:#b45309; }
.db-alert.info { background:rgba(59,130,246,.1);  border:1px solid rgba(59,130,246,.25); color:#1d4ed8; }
.db-alert:hover { transform:translateX(4px); }
.db-alert a { color:inherit; text-decoration:underline; }
#dbAlerts:empty { display:none; }

/* ── KPI grid ── */
.db-kpi-grid {
    display:grid;
    grid-template-columns: repeat(auto-fit, minmax(180px,1fr));
    gap:16px; margin-bottom:26px;
}
.db-kpi {
    background:var(--d-card); backdrop-filter:blur(16px);
    border:1px solid rgba(255,255,255,.85); border-radius:var(--d-radius);
    box-shadow:var(--d-shadow); padding:20px 22px;
    cursor:pointer; transition:.25s; position:relative; overflow:hidden;
    text-decoration:none; display:block; color:inherit;
}
.db-kpi::after {
    content:''; position:absolute; inset:0; opacity:0;
    background:var(--d-orange); transition:.25s;
}
.db-kpi:hover { transform:translateY(-4px); box-shadow:0 14px 40px rgba(0,0,0,.1); }
.db-kpi:hover::after { opacity:.025; }
.db-kpi-header { display:flex; justify-content:space-between; align-items:flex-start; margin-bottom:14px; }
.db-kpi-icon {
    width:46px; height:46px; border-radius:14px;
    display:flex; align-items:center; justify-content:center;
    font-size:1.2rem; color:#fff; flex-shrink:0;
}
.db-kpi-badge {
    font-size:.72rem; font-weight:700; padding:3px 9px;
    border-radius:12px; white-space:nowrap;
}
.kpi-up   { background:rgba(16,185,129,.12); color:#059669; }
.kpi-down { background:rgba(239,68,68,.12);   color:#dc2626; }
.kpi-warn { background:rgba(245,158,11,.12);  color:#b45309; }
.db-kpi-val {
    font-size:1.85rem; font-weight:800; color:#1e293b;
    line-height:1; letter-spacing:-.5px;
    display:flex; align-items:baseline; gap:4px;
}
.db-kpi-val .kpi-unit { font-size:.9rem; font-weight:600; color:var(--d-slate); }
.db-kpi-label { font-size:.78rem; color:var(--d-slate); font-weight:600;
    text-transform:uppercase; letter-spacing:.4px; margin-top:5px; }
.db-kpi-sub { font-size:.78rem; color:var(--d-slate); margin-top:3px; }

/* ── Quick actions ── */
.db-actions {
    display:grid;
    grid-template-columns: repeat(auto-fill, minmax(120px,1fr));
    gap:12px; margin-bottom:26px;
}
.db-action {
    background:var(--d-card); backdrop-filter:blur(16px);
    border:1px solid rgba(255,255,255,.85); border-radius:16px;
    box-shadow:var(--d-shadow); padding:16px 12px;
    display:flex; flex-direction:column; align-items:center; gap:10px;
    text-decoration:none; color:#1e293b; transition:.2s; cursor:pointer;
}
.db-action:hover { transform:translateY(-3px); border-color:var(--d-orange);
    box-shadow:0 10px 30px rgba(255,122,0,.15); }
.db-action-icon {
    width:44px; height:44px; border-radius:13px;
    display:flex; align-items:center; justify-content:center;
    font-size:1.15rem; color:#fff;
}
.db-action span { font-size:.8rem; font-weight:700; text-align:center; color:#334155; }

/* ── Two-column layout ── */
.db-grid {
    display:grid;
    grid-template-columns: 1.55fr 1fr;
    gap:22px;
}
@media(max-width:1100px) { .db-grid { grid-template-columns:1fr; } }

/* ── Section card ── */
.db-section {
    background:var(--d-card); backdrop-filter:blur(16px);
    border:1px solid rgba(255,255,255,.85); border-radius:var(--d-radius);
    box-shadow:var(--d-shadow); overflow:hidden; margin-bottom:22px;
}
.db-section:last-child { margin-bottom:0; }
.db-section-head {
    display:flex; align-items:center; justify-content:space-between;
    padding:16px 20px; border-bottom:1px solid var(--d-border);
}
.db-section-title { font-weight:800; font-size:1rem; display:flex; align-items:center; gap:9px; }
.db-section-title i { color:var(--d-orange); }
.db-see-all {
    font-size:.8rem; font-weight:700; color:var(--d-orange);
    text-decoration:none; display:flex; align-items:center; gap:5px;
    transition:.2s; white-space:nowrap;
}
.db-see-all:hover { opacity:.75; }

/* ── Revenue Chart ── */
#revenueChart { width:100%; max-height:220px; }

/* ── Tables ── */
.db-table { width:100%; border-collapse:collapse; }
.db-table th {
    font-size:.72rem; font-weight:700; text-transform:uppercase; letter-spacing:.5px;
    color:var(--d-slate); padding:10px 16px; border-bottom:1px solid var(--d-border);
    text-align:left;
}
.db-table td {
    padding:12px 16px; border-bottom:1px solid var(--d-border);
    font-size:.88rem; color:#334155;
}
.db-table tr:last-child td { border-bottom:none; }
.db-table tr { cursor:pointer; transition:.18s; }
.db-table tr:hover td { background:rgba(255,122,0,.04); }
.db-table td strong { color:#1e293b; }

/* ── Status badges (table) ── */
.sb {
    display:inline-flex; align-items:center; padding:3px 10px;
    border-radius:20px; font-size:.72rem; font-weight:700;
    text-transform:uppercase; letter-spacing:.3px;
}
.sb-green  { background:rgba(16,185,129,.12); color:#059669; }
.sb-amber  { background:rgba(245,158,11,.12);  color:#b45309; }
.sb-red    { background:rgba(239,68,68,.12);   color:#dc2626; }
.sb-blue   { background:rgba(59,130,246,.12);  color:#1d4ed8; }
.sb-gray   { background:rgba(100,116,139,.1);  color:#475569; }
.sb-orange { background:rgba(255,122,0,.12);   color:#c05300; }

/* ── Activity feed ── */
.db-activity { display:flex; flex-direction:column; }
.db-act-item {
    display:flex; align-items:flex-start; gap:11px;
    padding:11px 18px; border-bottom:1px solid var(--d-border); transition:.18s;
}
.db-act-item:last-child { border-bottom:none; }
.db-act-item:hover { background:rgba(255,122,0,.03); }
.db-act-ico {
    width:34px; height:34px; border-radius:10px; flex-shrink:0;
    display:flex; align-items:center; justify-content:center; font-size:.85rem; color:#fff;
}
.db-act-body { flex:1; min-width:0; }
.db-act-text { font-size:.85rem; color:#334155; font-weight:500; }
.db-act-text strong { color:#1e293b; }
.db-act-time { font-size:.75rem; color:var(--d-slate); margin-top:2px; }

/* ── Recent users ── */
.db-user-item {
    display:flex; align-items:center; gap:12px;
    padding:11px 18px; border-bottom:1px solid var(--d-border); transition:.18s; cursor:pointer;
}
.db-user-item:last-child { border-bottom:none; }
.db-user-item:hover { background:rgba(255,122,0,.04); }
.db-user-avatar {
    width:38px; height:38px; border-radius:50%; flex-shrink:0;
    display:flex; align-items:center; justify-content:center;
    font-size:.95rem; font-weight:800; color:#fff;
}
.db-user-info { flex:1; min-width:0; }
.db-user-name { font-weight:700; font-size:.88rem; color:#1e293b;
    white-space:nowrap; overflow:hidden; text-overflow:ellipsis; }
.db-user-email { font-size:.76rem; color:var(--d-slate); }

/* ── Empty state ── */
.db-empty { text-align:center; padding:36px 20px; color:var(--d-slate); }
.db-empty i { font-size:2.2rem; opacity:.3; margin-bottom:10px; display:block; }
.db-empty p { font-size:.88rem; font-weight:600; }

/* ── Shimmer ── */
.db-shimmer {
    background:linear-gradient(90deg,#f1f5f9 25%,#e2e8f0 50%,#f1f5f9 75%);
    background-size:200% 100%; animation:dbShim 1.5s infinite;
    border-radius:14px;
}
@keyframes dbShim { from{background-position:200% 0} to{background-position:-200% 0} }

/* ── Refresh timestamp ── */
#dbRefreshTs { font-size:.75rem; color:var(--d-slate); }

/* Responsive mobile */
@media(max-width:600px) {
    .db-kpi-grid { grid-template-columns:repeat(2,1fr); }
    .db-kpi-val { font-size:1.5rem; }
    .db-greeting-text h2 { font-size:1.3rem; }
}
</style>

<!-- ═══════════════════════════════════════════
     GREETING
═══════════════════════════════════════════ -->
<div class="db-greeting">
    <div class="db-greeting-text">
        <h2>Good <?= date('H') < 12 ? 'Morning' : (date('H') < 17 ? 'Afternoon' : 'Evening') ?>, <?= $userName ?> 👋</h2>
        <p>Here's your system overview. Last updated: <span id="dbRefreshTs">—</span></p>
    </div>
    <span class="db-live-dot">Live Data</span>
</div>

<!-- ═══════════════════════════════════════════
     ALERTS (dynamic)
═══════════════════════════════════════════ -->
<div id="dbAlerts" class="db-alerts"></div>

<!-- ═══════════════════════════════════════════
     KPI CARDS
═══════════════════════════════════════════ -->
<div class="db-kpi-grid" id="dbKpis">
    <!-- shimmer placeholders -->
    <?php for($i=0;$i<6;$i++): ?>
    <div class="db-shimmer" style="height:120px"></div>
    <?php endfor; ?>
</div>

<!-- ═══════════════════════════════════════════
     QUICK ACTIONS
═══════════════════════════════════════════ -->
<div class="db-actions">
    <?php
    $actions = [
        ['../installments/add.php',      'fa-plus-circle',      'linear-gradient(135deg,#FF7A00,#ffb347)', 'New Plan'],
        ['../users/',                    'fa-users',            'linear-gradient(135deg,#3b82f6,#1d4ed8)', 'Users'],
        ['../payments/',                 'fa-credit-card',      'linear-gradient(135deg,#10b981,#059669)', 'Payments'],
        ['../reports/',                  'fa-chart-bar',        'linear-gradient(135deg,#0ea5e9,#0369a1)', 'Reports'],
        ['../settings/',                 'fa-cog',             'linear-gradient(135deg,#f59e0b,#d97706)', 'Settings'],
        ['../operations/logs.php',       'fa-file-alt',        'linear-gradient(135deg,#64748b,#334155)', 'Logs'],
        ['../installments/',             'fa-file-invoice-dollar','linear-gradient(135deg,#ef4444,#b91c1c)', 'Plans'],
    ];
    foreach ($actions as [$url, $icon, $grad, $label]):
    ?>
    <a href="<?= $url ?>" class="db-action">
        <div class="db-action-icon" style="background:<?= $grad ?>">
            <i class="fas <?= $icon ?>"></i>
        </div>
        <span><?= $label ?></span>
    </a>
    <?php endforeach; ?>
</div>

<!-- ═══════════════════════════════════════════
     MAIN GRID
═══════════════════════════════════════════ -->
<div class="db-grid">

    <!-- LEFT COLUMN -->
    <div>
        <!-- Revenue Chart -->
        <div class="db-section">
            <div class="db-section-head">
                <div class="db-section-title"><i class="fas fa-chart-area"></i> Revenue — Last 7 Days</div>
                <a href="../reports/" class="db-see-all">Full Report <i class="fas fa-arrow-right"></i></a>
            </div>
            <div style="padding:16px 20px;">
                <canvas id="revenueChart"></canvas>
            </div>
        </div>

        <!-- Recent Plans -->
        <div class="db-section">
            <div class="db-section-head">
                <div class="db-section-title"><i class="fas fa-file-invoice-dollar"></i> Recent Plans</div>
                <a href="../installments/" class="db-see-all">View All <i class="fas fa-arrow-right"></i></a>
            </div>
            <div id="dbPlansWrap">
                <div class="db-empty"><i class="fas fa-spinner fa-spin"></i><p>Loading…</p></div>
            </div>
        </div>

        <!-- Recent Payments -->
        <div class="db-section">
            <div class="db-section-head">
                <div class="db-section-title"><i class="fas fa-history"></i> Recent Payments</div>
                <a href="../payments/" class="db-see-all">View All <i class="fas fa-arrow-right"></i></a>
            </div>
            <div id="dbPaymentsWrap">
                <div class="db-empty"><i class="fas fa-spinner fa-spin"></i><p>Loading…</p></div>
            </div>
        </div>
    </div>

    <!-- RIGHT COLUMN -->
    <div>
        <!-- Recent Activity -->
        <div class="db-section">
            <div class="db-section-head">
                <div class="db-section-title"><i class="fas fa-stream"></i> Recent Activity</div>
                <a href="../operations/logs.php" class="db-see-all">All Logs <i class="fas fa-arrow-right"></i></a>
            </div>
            <div class="db-activity" id="dbActivityWrap">
                <div class="db-empty"><i class="fas fa-spinner fa-spin"></i><p>Loading…</p></div>
            </div>
        </div>

        <!-- Recent Users -->
        <div class="db-section">
            <div class="db-section-head">
                <div class="db-section-title"><i class="fas fa-user-plus"></i> New Users</div>
                <a href="../users/" class="db-see-all">Manage <i class="fas fa-arrow-right"></i></a>
            </div>
            <div id="dbUsersWrap">
                <div class="db-empty"><i class="fas fa-spinner fa-spin"></i><p>Loading…</p></div>
            </div>
        </div>
    </div>
</div>

<!-- Chart.js -->
<script src="https://cdnjs.cloudflare.com/ajax/libs/Chart.js/4.4.1/chart.umd.min.js"></script>

<script>
(function() {
    /* ── helpers ── */
    const $ = id => document.getElementById(id);
    const esc = s => (s ?? '').toString()
        .replace(/&/g,'&amp;')
        .replace(/</g,'&lt;')
        .replace(/>/g,'&gt;')
        .replace(/"/g,'&quot;')
        .replace(/'/g,'&#39;');
    const fmt = n => Number(n||0).toLocaleString();
    const fmtM = n => { n=Number(n||0); return n>=1e6?(n/1e6).toFixed(1)+'M':n>=1e3?(n/1e3).toFixed(0)+'K':n.toFixed(0); };
    const fmtDate = d => { if(!d) return '—'; const dt=new Date(d); return dt.toLocaleDateString('en-GB',{day:'2-digit',month:'short'})+' '+dt.toLocaleTimeString('en-GB',{hour:'2-digit',minute:'2-digit'}); };

    const avatarColors = [
        'linear-gradient(135deg,#FF7A00,#ffb347)',
        'linear-gradient(135deg,#3b82f6,#1d4ed8)',
        'linear-gradient(135deg,#10b981,#059669)',
        'linear-gradient(135deg,#8b5cf6,#6d28d9)',
        'linear-gradient(135deg,#f59e0b,#d97706)',
        'linear-gradient(135deg,#ef4444,#b91c1c)',
    ];
    function avatarBg(str) {
        let h=0; for(let c of (str||'A')) h=(h*31+c.charCodeAt(0))>>>0;
        return avatarColors[h % avatarColors.length];
    }

    /* ── Status badge ── */
    function statusBadge(status) {
        const key = (status || '').toString().toLowerCase();
        const m = {
            active:'sb-green', paid:'sb-green', completed:'sb-blue',
            pending:'sb-amber', pending_review:'sb-amber', awaiting_verification:'sb-orange', near_expiry:'sb-amber',
            failed:'sb-red', canceled:'sb-red', cancelled:'sb-red', expired:'sb-red',
            refunded:'sb-gray', inactive:'sb-gray', suspended:'sb-gray',
            admin:'sb-red', staff:'sb-amber', customer:'sb-blue', user:'sb-gray'
        };
        const cls = m[key] || 'sb-gray';
        return `<span class="sb ${cls}">${esc(key.replace(/_/g,' '))}</span>`;
    }

    /* ── Revenue chart ── */
    let chart = null;
    function drawChart(data) {
        const ctx = document.getElementById('revenueChart').getContext('2d');
        const labels = data.map(d => d.label);
        const values = data.map(d => d.value);
        if (chart) { chart.data.labels = labels; chart.data.datasets[0].data = values; chart.update('active'); return; }
        chart = new Chart(ctx, {
            type: 'bar',
            data: {
                labels,
                datasets: [{
                    label: 'Revenue (Tsh)',
                    data: values,
                    backgroundColor: 'rgba(255,122,0,0.15)',
                    borderColor: '#FF7A00',
                    borderWidth: 2,
                    borderRadius: 8,
                    borderSkipped: false,
                    hoverBackgroundColor: 'rgba(255,122,0,0.3)',
                }]
            },
            options: {
                responsive:true, maintainAspectRatio:true,
                plugins: {
                    legend:{display:false},
                    tooltip:{
                        callbacks:{
                            label: ctx => 'Tsh ' + fmt(ctx.raw)
                        }
                    }
                },
                scales: {
                    y: {
                        beginAtZero:true, grid:{color:'rgba(0,0,0,0.04)'},
                        ticks:{ callback: v => 'Tsh '+fmtM(v), font:{size:11} }
                    },
                    x: { grid:{display:false}, ticks:{font:{size:11}} }
                }
            }
        });
    }

    /* ── KPI cards ── */
    function renderKpis(s) {
        const kpis = [
            {
                href:'../users/',
                icon:'fas fa-users',
                grad:'linear-gradient(135deg,#3b82f6,#1d4ed8)',
                val: fmt(s.users),
                label:'Total Users',
                sub:`${fmt(s.customers)} customers · ${fmt(s.staff)} staff`,
                badge: s.users_active < s.users ? {txt:`${fmt(s.users_active)} active`,cls:'kpi-up'} : null,
            },
            {
                href:'../installments/',
                icon:'fas fa-file-invoice-dollar',
                grad:'linear-gradient(135deg,#10b981,#059669)',
                val: fmt(s.plans_active),
                label:'Active Plans',
                sub:`${fmt(s.plans)} total · ${fmt(s.plans_pending)} pending`,
                badge: s.plans_pending > 0 ? {txt:`${fmt(s.plans_pending)} pending`,cls:'kpi-warn'} : null,
            },
            {
                href:'../payments/',
                icon:'fas fa-money-bill-wave',
                grad:'linear-gradient(135deg,#FF7A00,#ffb347)',
                val: 'Tsh ' + fmtM(s.revenue),
                label:'Total Revenue',
                sub:`Today: Tsh ${fmtM(s.today_rev)}`,
                badge: s.today_rev > 0 ? {txt:'↑ Today',cls:'kpi-up'} : null,
            },
            {
                href:'../payments/',
                icon:'fas fa-calendar-day',
                grad:'linear-gradient(135deg,#0ea5e9,#0369a1)',
                val: 'Tsh ' + fmtM(s.today_rev),
                label:"Today's Revenue",
                sub:`${fmt(s.payments_paid)} payments completed`,
                badge: null,
            },
            {
                href:'../payments/',
                icon:'fas fa-clock',
                grad:'linear-gradient(135deg,#f59e0b,#d97706)',
                val: fmt(s.payments_pend),
                label:'Pending Payments',
                sub:`${fmt(s.payments_failed)} failed · ${fmt(s.pend_verify)} need verify`,
                badge: s.payments_pend > 0 ? {txt:'Action needed',cls:'kpi-warn'} : {txt:'All clear',cls:'kpi-up'},
            },
        ];

        $('dbKpis').innerHTML = kpis.map(k => `
            <a href="${k.href}" class="db-kpi">
                <div class="db-kpi-header">
                    <div class="db-kpi-icon" style="background:${k.grad}"><i class="${k.icon}"></i></div>
                    ${k.badge ? `<span class="db-kpi-badge ${k.badge.cls}">${k.badge.txt}</span>` : '<span></span>'}
                </div>
                <div class="db-kpi-val">${esc(k.val)}</div>
                <div class="db-kpi-label">${esc(k.label)}</div>
                <div class="db-kpi-sub">${esc(k.sub)}</div>
            </a>
        `).join('');
    }

    /* ── Alerts ── */
    function renderAlerts(s) {
        let html = '';
        if (s.pend_verify > 0)
            html += `<div class="db-alert info" onclick="location.href='../payments/'">
                <i class="fas fa-clock"></i>
                <span><strong>${fmt(s.pend_verify)}</strong> payment${s.pend_verify>1?'s':''} awaiting verification —
                <a href="../payments/">Check now</a></span>
            </div>`;
        $('dbAlerts').innerHTML = html;
    }

    /* ── Plans table ── */
    function renderPlans(plans) {
        if (!plans.length) { $('dbPlansWrap').innerHTML = `<div class="db-empty"><i class="fas fa-file-invoice"></i><p>No plans yet</p></div>`; return; }
        $('dbPlansWrap').innerHTML = `<div style="overflow-x:auto"><table class="db-table">
            <thead><tr><th>Customer</th><th>Product</th><th>Status</th><th>Amount</th></tr></thead>
            <tbody>${plans.map(p=>`<tr onclick="location.href='../installments/'">
                <td><strong>${esc(p.cname)}</strong></td>
                <td>${esc(p.product_name)}</td>
                <td>${statusBadge(p.plan_status)}</td>
                <td>Tsh ${fmt(p.total_amount)}</td>
            </tr>`).join('')}</tbody>
        </table></div>`;
    }

    /* ── Payments table ── */
    function renderPayments(pays) {
        if (!pays.length) { $('dbPaymentsWrap').innerHTML = `<div class="db-empty"><i class="fas fa-receipt"></i><p>No payments yet</p></div>`; return; }
        $('dbPaymentsWrap').innerHTML = `<div style="overflow-x:auto"><table class="db-table">
            <thead><tr><th>Customer</th><th>Product</th><th>Amount</th><th>Status</th><th>Date</th></tr></thead>
            <tbody>${pays.map(p=>`<tr onclick="location.href='../payments/'">
                <td><strong>${esc(p.cname)}</strong></td>
                <td>${esc(p.product_name)}</td>
                <td>Tsh ${fmt(p.amount)}</td>
                <td>${statusBadge(p.payment_status)}</td>
                <td style="white-space:nowrap">${fmtDate(p.created_at)}</td>
            </tr>`).join('')}</tbody>
        </table></div>`;
    }

    /* ── Activity feed ── */
    const actIcon = a => ({
        'Login':'fa-sign-in-alt','Logout':'fa-sign-out-alt',
        'Payment':'fa-money-bill','Plan Created':'fa-file-invoice',
        'User Created':'fa-user-plus',
        'User Updated':'fa-user-edit','User Deleted':'fa-user-minus',
    }[a] || 'fa-circle');
    const actBg = a => ({
        'Login':'#3b82f6','Logout':'#64748b','Payment':'#10b981',
        'Plan Created':'#FF7A00',
        'User Created':'#0ea5e9','User Updated':'#f59e0b','User Deleted':'#ef4444',
    }[a] || '#94a3b8');

    function renderActivity(acts) {
        if (!acts.length) { $('dbActivityWrap').innerHTML = `<div class="db-empty"><i class="fas fa-stream"></i><p>No activity yet</p></div>`; return; }
        $('dbActivityWrap').innerHTML = acts.map(a=>`
            
            <div class="db-act-item">
                <div class="db-act-ico" style="background:${actBg(a.action)}">
                    <i class="fas ${actIcon(a.action)}"></i>
                </div>
                <div class="db-act-body">
                    <div class="db-act-text"><strong>${esc(a.actor)}</strong> · ${esc(a.action)}</div>
                    <div class="db-act-time">${fmtDate(a.timestamp)}</div>
                </div>
            </div>`).join('');
    }

    /* ── Recent Users ── */
    function renderUsers(users) {
        if (!users.length) { $('dbUsersWrap').innerHTML = `<div class="db-empty"><i class="fas fa-users"></i><p>No users yet</p></div>`; return; }
        $('dbUsersWrap').innerHTML = users.map(u=>`
            <div class="db-user-item" onclick="location.href='../users/'">
                <div class="db-user-avatar" style="background:${avatarBg(u.username)}">
                    ${esc((u.full_name||u.username||'U').charAt(0).toUpperCase())}
                </div>
                <div class="db-user-info">
                    <div class="db-user-name">${esc(u.full_name||u.username)}</div>
                    <div class="db-user-email">${esc(u.email)}</div>
                </div>
                ${statusBadge(u.role)}
            </div>`).join('');
    }

    /* ═══════════════════════════════════════════
       MAIN FETCH
    ═══════════════════════════════════════════ */
    function fetchStats() {
        fetch('?action=getStats')
            .then(r => r.json())
            .then(d => {
                if (!d.success) return;
                renderKpis(d.stats);
                renderAlerts(d.stats);
                drawChart(d.chart);
                renderPlans(d.plans);
                renderPayments(d.payments);
                renderActivity(d.activity);
                renderUsers(d.users);
                $('dbRefreshTs').textContent = d.ts;
            })
            .catch(() => {});
    }

    fetchStats();
    setInterval(fetchStats, 30000); /* auto-refresh every 30 seconds */
})();
</script>

<?php
$content = ob_get_clean();
include CORE_PATH . 'layouts/admin.php';
?>
