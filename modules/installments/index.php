<?php
/**
 * Installments Module - Main View
 */

require_once '../../core/config.php';

use Core\Middleware\AuthMiddleware;
use Core\Services\RBACService;

AuthMiddleware::requireAuth();

// Secure access - allow both admin view and customer view
if (!RBACService::hasPermission('view_installments') && !RBACService::hasPermission('view_installment')) {
    header("Location: " . BASE_URL . "modules/dashboard/");
    exit();
}

$page_title = "Installment Tracker";
$current_page = 'installments';

$extra_css = [
    BASE_URL . "modules/installments/assets/css/installments.css"
];
$extra_js = [
    BASE_URL . "modules/installments/assets/js/list.js?v=" . SYSTEM_VERSION
];

// Capture content
ob_start();
?>

<style>
/* ===== Modern Installments UI ===== */
.inst-hero {
    background: linear-gradient(135deg, #0F172A 0%, #1E293B 100%);
    border-radius: 24px;
    padding: 28px;
    color: #fff;
    margin-bottom: 20px;
    position: relative;
    overflow: hidden;
    box-shadow: 0 10px 30px rgba(15,23,42,0.15);
}
.inst-hero::before {
    content: '';
    position: absolute;
    top: -50%; right: -20%;
    width: 400px; height: 400px;
    background: radial-gradient(circle, rgba(255,122,0,0.25) 0%, transparent 70%);
    pointer-events: none;
}
.inst-hero h1 {
    font-size: 13px;
    font-weight: 700;
    text-transform: uppercase;
    letter-spacing: 1.5px;
    color: #FF7A00;
    margin: 0 0 6px 0;
}
.inst-hero .balance {
    font-size: 36px;
    font-weight: 800;
    margin: 8px 0 4px;
    letter-spacing: -1px;
}
.inst-hero .balance-label {
    font-size: 13px;
    opacity: 0.7;
    font-weight: 500;
}
.inst-hero .stats-row {
    display: flex;
    gap: 24px;
    margin-top: 20px;
    padding-top: 20px;
    border-top: 1px solid rgba(255,255,255,0.1);
    flex-wrap: wrap;
}
.inst-hero .stat {
    flex: 1;
    min-width: 100px;
}
.inst-hero .stat .num {
    font-size: 22px;
    font-weight: 800;
    margin-bottom: 4px;
}
.inst-hero .stat .lbl {
    font-size: 11px;
    text-transform: uppercase;
    letter-spacing: 0.8px;
    opacity: 0.6;
    font-weight: 600;
}

/* Carrier Strip */
.carrier-strip {
    background: #fff;
    border: 1px solid #E2E8F0;
    border-radius: 18px;
    padding: 14px 18px;
    display: flex;
    align-items: center;
    gap: 14px;
    margin-bottom: 20px;
    flex-wrap: wrap;
}
.carrier-strip .label {
    font-size: 11px;
    font-weight: 700;
    text-transform: uppercase;
    letter-spacing: 0.6px;
    color: #64748B;
    margin-right: 4px;
}
.carrier-strip img {
    height: 24px;
    object-fit: contain;
}
.carrier-strip .divider {
    width: 1px; height: 22px; background: #E2E8F0;
}

/* Action bar */
.action-bar {
    display: flex;
    justify-content: space-between;
    align-items: center;
    margin: 20px 0 14px;
    gap: 10px;
    flex-wrap: wrap;
}
.action-bar h3 {
    margin: 0;
    font-size: 18px;
    font-weight: 800;
    color: #0F172A;
}
.action-bar .btn-new {
    background: #FF7A00;
    color: #fff;
    padding: 10px 18px;
    border-radius: 12px;
    text-decoration: none;
    font-weight: 700;
    font-size: 13px;
    display: inline-flex;
    align-items: center;
    gap: 8px;
    border: none;
    cursor: pointer;
    transition: 0.2s;
    box-shadow: 0 4px 12px rgba(255,122,0,0.25);
}
.action-bar .btn-new:hover { transform: translateY(-1px); box-shadow: 0 6px 16px rgba(255,122,0,0.35); }
.action-bar .btn-icon {
    background: #fff;
    border: 1px solid #E2E8F0;
    width: 40px; height: 40px;
    border-radius: 12px;
    display: inline-flex;
    align-items: center; justify-content: center;
    color: #475569;
    cursor: pointer;
    transition: 0.2s;
}
.action-bar .btn-icon:hover { background: #F8FAFC; border-color: #FF7A00; color: #FF7A00; }

/* Plan cards grid */
.plans-grid {
    display: grid;
    grid-template-columns: repeat(auto-fill, minmax(340px, 1fr));
    gap: 16px;
}
@media (max-width: 480px) {
    .plans-grid { grid-template-columns: 1fr; gap: 14px; }
    .inst-hero { padding: 22px; border-radius: 20px; }
    .inst-hero .balance { font-size: 30px; }
}
.plan-card {
    background: #fff;
    border: 1px solid #E2E8F0;
    border-radius: 20px;
    padding: 18px;
    transition: 0.25s;
    box-shadow: 0 1px 3px rgba(0,0,0,0.04);
    display: flex;
    flex-direction: column;
    gap: 12px;
}
.plan-card:hover {
    border-color: #CBD5E1;
    box-shadow: 0 6px 18px rgba(15,23,42,0.08);
    transform: translateY(-2px);
}
.plan-card .head {
    display: flex;
    justify-content: space-between;
    align-items: flex-start;
    gap: 10px;
}
.plan-card .product {
    font-size: 16px;
    font-weight: 800;
    color: #0F172A;
    line-height: 1.3;
    margin: 0;
}
.plan-card .pid { font-size: 11px; color: #94A3B8; font-weight: 600; }
.plan-card .pill {
    font-size: 10px;
    text-transform: uppercase;
    letter-spacing: 0.6px;
    font-weight: 800;
    padding: 5px 10px;
    border-radius: 20px;
    white-space: nowrap;
}
.pill-active { background: #DCFCE7; color: #15803D; }
.pill-pending { background: #FEF3C7; color: #B45309; }
.pill-completed { background: #DBEAFE; color: #1D4ED8; }
.pill-canceled, .pill-rejected { background: #FEE2E2; color: #B91C1C; }
.pill-near_expiry, .pill-expired { background: #FED7AA; color: #C2410C; }

.plan-card .progress-track {
    height: 8px;
    background: #F1F5F9;
    border-radius: 4px;
    overflow: hidden;
}
.plan-card .progress-fill {
    height: 100%;
    background: linear-gradient(90deg, #10B981, #FF7A00);
    border-radius: 4px;
    transition: width 1s ease;
}
.plan-card .progress-meta {
    display: flex;
    justify-content: space-between;
    font-size: 12px;
    color: #64748B;
    font-weight: 600;
}

.plan-card .amounts {
    display: grid;
    grid-template-columns: 1fr 1fr;
    gap: 8px;
    background: #F8FAFC;
    padding: 12px;
    border-radius: 12px;
}
.plan-card .amt {
    display: flex;
    flex-direction: column;
}
.plan-card .amt .lbl {
    font-size: 10px;
    text-transform: uppercase;
    letter-spacing: 0.5px;
    color: #64748B;
    font-weight: 700;
    margin-bottom: 3px;
}
.plan-card .amt .val {
    font-size: 15px;
    font-weight: 800;
    color: #0F172A;
}
.plan-card .amt .val.remaining { color: #FF7A00; }
.plan-card .amt .val.paid { color: #10B981; }

.plan-card .actions {
    display: flex;
    gap: 8px;
    margin-top: 4px;
}
.plan-card .btn-pay {
    flex: 1;
    background: linear-gradient(135deg, #10B981, #059669);
    color: #fff;
    border: none;
    padding: 12px 14px;
    border-radius: 12px;
    font-weight: 800;
    font-size: 13px;
    cursor: pointer;
    transition: 0.2s;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    gap: 8px;
    box-shadow: 0 4px 12px rgba(16,185,129,0.3);
    text-decoration: none;
}
.plan-card .btn-pay:hover { transform: translateY(-1px); box-shadow: 0 6px 16px rgba(16,185,129,0.4); }
.plan-card .btn-pay.full-width { width: 100%; }
.plan-card .btn-mini {
    background: #fff;
    border: 1px solid #E2E8F0;
    width: 42px; height: 42px;
    border-radius: 12px;
    color: #475569;
    cursor: pointer;
    transition: 0.2s;
    display: inline-flex;
    align-items: center;
    justify-content: center;
}
.plan-card .btn-mini:hover { background: #F8FAFC; border-color: #FF7A00; color: #FF7A00; }
.plan-card .btn-mini.danger:hover { border-color: #EF4444; color: #EF4444; }
.plan-card .paid-off-badge {
    width: 100%;
    background: #DCFCE7;
    color: #15803D;
    padding: 12px;
    border-radius: 12px;
    text-align: center;
    font-weight: 700;
    font-size: 13px;
    display: flex;
    align-items: center;
    justify-content: center;
    gap: 8px;
}

.empty-state {
    text-align: center;
    padding: 60px 20px;
    background: #fff;
    border: 1px dashed #CBD5E1;
    border-radius: 20px;
}
.empty-state i { font-size: 48px; color: #CBD5E1; margin-bottom: 16px; }
.empty-state h3 { font-size: 18px; color: #0F172A; margin: 0 0 8px; font-weight: 800; }
.empty-state p { color: #64748B; margin: 0 0 20px; font-size: 14px; }

/* Hide old table on small screens, show only cards */
.table-container { display: none; }
@media (min-width: 1100px) {
    .table-container.show-table { display: block; }
}
</style>

<div class="inst-hero">
    <h1><i class="fas fa-wallet"></i> My Installment Plans</h1>
    <div class="balance" id="kOutstanding">0 Tsh</div>
    <div class="balance-label">Total outstanding balance</div>
    <div class="stats-row">
        <div class="stat"><div class="num" id="kActivePlans">0</div><div class="lbl">Active</div></div>
        <div class="stat"><div class="num" id="kTotalPlans">0</div><div class="lbl">Total Plans</div></div>
        <div class="stat"><div class="num" id="kCollected" style="color:#10B981;">0</div><div class="lbl">Paid</div></div>
    </div>
</div>

<div class="carrier-strip">
    <span class="label"><i class="fas fa-shield-halved" style="color:#10B981;"></i> Pay With</span>
    <img src="<?php echo BASE_URL; ?>assets/carriersicon/mpesa.png" alt="M-Pesa">
    <img src="<?php echo BASE_URL; ?>assets/carriersicon/mixx.png" alt="Mixx by Yas">
    <img src="<?php echo BASE_URL; ?>assets/carriersicon/Halopesa.png" alt="HaloPesa">
    <img src="<?php echo BASE_URL; ?>assets/carriersicon/airtel.png" alt="Airtel Money">
    <span class="divider"></span>
    <img src="<?php echo BASE_URL; ?>assets/carriersicon/selcom%20pay.png" alt="Selcom">
</div>

<div class="action-bar">
    <h3>Your Plans</h3>
    <div style="display:flex; gap:8px; align-items:center;">
        <button class="btn-icon" onclick="Installments.loadPlans()" title="Refresh">
            <i class="fas fa-sync-alt"></i>
        </button>
        <?php if (RBACService::hasPermission('apply_installments')): ?>
        <a href="add.php" class="btn-new">
            <i class="fas fa-plus"></i> New Plan
        </a>
        <?php endif; ?>
    </div>
</div>

<div id="plansGrid" class="plans-grid">
    <!-- Skeleton loading cards shown immediately -->
    <div class="plan-card skeleton" style="background: linear-gradient(90deg, #f0f0f0 25%, #e0e0e0 50%, #f0f0f0 75%); background-size: 200% 100%; animation: skeleton-loading 1.5s infinite;">
        <div class="head"><div style="height: 20px; width: 60%; background: #ddd; border-radius: 4px;"></div></div>
        <div style="height: 8px; background: #eee; border-radius: 4px; margin: 10px 0;"></div>
        <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 8px; margin-top: 12px;">
            <div style="height: 40px; background: #eee; border-radius: 8px;"></div>
            <div style="height: 40px; background: #eee; border-radius: 8px;"></div>
        </div>
    </div>
    <div class="plan-card skeleton" style="background: linear-gradient(90deg, #f0f0f0 25%, #e0e0e0 50%, #f0f0f0 75%); background-size: 200% 100%; animation: skeleton-loading 1.5s infinite;">
        <div class="head"><div style="height: 20px; width: 70%; background: #ddd; border-radius: 4px;"></div></div>
        <div style="height: 8px; background: #eee; border-radius: 4px; margin: 10px 0;"></div>
        <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 8px; margin-top: 12px;">
            <div style="height: 40px; background: #eee; border-radius: 8px;"></div>
            <div style="height: 40px; background: #eee; border-radius: 8px;"></div>
        </div>
    </div>
</div>

<style>
@keyframes skeleton-loading {
    0% { background-position: 200% 0; }
    100% { background-position: -200% 0; }
}
.skeleton { opacity: 0.7; }
</style>



<?php
$content = ob_get_clean();

// Inline script to initialize the page - runs after footer_scripts.php loads list.js
$inline_js = "
    document.addEventListener('DOMContentLoaded', function() {
        // Set admin status
        Installments.isAdmin = " . (RBACService::hasPermission('view_dashboard_admin') ? 'true' : 'false') . ";
        // Start loading immediately (loading state is already shown)
        Installments.loadPlans();
    });
";

// Include Layout
include CORE_PATH . 'layouts/admin.php';
?>
