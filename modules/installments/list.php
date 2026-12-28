<?php
require_once '../../core/config.php';

use Core\Middleware\AuthMiddleware;
use Core\Services\RBACService;

AuthMiddleware::requireAuth();
if (!RBACService::hasPermission('view_installments') && !RBACService::hasPermission('view_installment')) {
    header("Location: " . BASE_URL . "modules/dashboard/?error=unauthorized");
    exit();
}

$username = $_SESSION['username'];
$user_id = (int)$_SESSION['user_id'];
$full_name = $_SESSION['full_name'] ?? $username;
$current_page = 'installments';

$page_title = 'Installment Tracker';
$breadcrumbs = ['Dashboard' => '../dashboard/', 'Installments' => null];

$header_actions = '
    <a class="btn btn-outline-primary" href="../products/catalog.php"><i class="fas fa-box"></i> Products</a>
    ' . (RBACService::hasPermission('apply_installments') ? '<a class="btn btn-primary" href="add.php"><i class="fas fa-plus"></i> New Plan</a>' : '') . '
';

// Removed DataTables dependency

ob_start();
?>
<style>
    .kpi-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap: 15px; margin-bottom: 20px; }
    .kpi-card { background: var(--card-bg); border: 1px solid var(--border-color); border-radius: 16px; padding: 20px; }
    .kpi-label { font-size: 0.7rem; font-weight: 800; color: var(--text-muted); text-transform: uppercase; margin-bottom: 5px; }
    .kpi-value { font-size: 1.5rem; font-weight: 900; }
    
    .status-pill { padding: 4px 12px; border-radius: 20px; font-size: 0.7rem; font-weight: 800; text-transform: uppercase; }
    .st-active { background: #d1fae5; color: #065f46; }
    .st-pending { background: #fef3c7; color: #92400e; }
    .st-near_expiry { background: #ffedd5; color: #9a3412; }
    .st-expired { background: #fee2e2; color: #991b1b; }
    .st-completed { background: #dbeafe; color: #1e40af; }
    .st-canceled { background: #f3e8ff; color: #6b21a8; }
    
    .progress-track { height: 8px; background: #f1f5f9; border-radius: 4px; overflow: hidden; margin-top: 5px; }
    .progress-fill { height: 100%; background: linear-gradient(90deg, #10B981, #FF7A00); transition: width 0.5s ease; }
</style>

<div class="kpi-grid">
    <div class="kpi-card">
        <div class="kpi-label">Total Plans</div>
        <div class="kpi-value" id="kTotal">0</div>
    </div>
    <div class="kpi-card">
        <div class="kpi-label">Active</div>
        <div class="kpi-value text-success" id="kActive">0</div>
    </div>
    <div class="kpi-card">
        <div class="kpi-label">Collected</div>
        <div class="kpi-value" id="kCollected">0 Tsh</div>
    </div>
    <div class="kpi-card">
        <div class="kpi-label">Outstanding</div>
        <div class="kpi-value text-warning" id="kOutstanding">0 Tsh</div>
    </div>
</div>

<div class="card">
    <div class="card-body">
        <div class="table-responsive">
            <table id="plansTable" class="display nowrap w-100">
                <thead>
                    <tr>
                        <th>ID</th>
                        <th>Product</th>
                        <th>Status</th>
                        <th>Total</th>
                        <th>Paid</th>
                        <th>Remaining</th>
                        <th>Progress</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody id="plansBody">
                    <!-- Loaded via JS -->
                </tbody>
            </table>
        </div>
    </div>
</div>

<script>
    const API_BASE = '<?php echo BASE_URL; ?>apis/gateway.php';
    const isAdmin = <?php echo RBACService::hasPermission('view_dashboard_admin') ? 'true' : 'false'; ?>;
    let plansCache = [];

    function esc(s) {
        return String(s ?? '').replace(/[&<>"']/g, m => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[m]));
    }

    $(document).ready(function() {
        loadPlans();
    });

    function loadPlans() {
        $.getJSON(API_BASE + '?module=installments&action=list', function(r) {
            if (r.success) {
                plansCache = r.data || [];
                updateStats(plansCache, r.currency || 'Tsh');
                renderTable(plansCache, r.currency || 'Tsh');
            }
        });
    }

    function updateStats(data, curr) {
        $('#kTotal').text(data.length);
        $('#kActive').text(data.filter(p => p.plan_status === 'active').length);
        const collected = data.reduce((a, b) => a + Number(b.paid_total || 0), 0);
        const outstanding = data
            .filter(p => ['active', 'near_expiry', 'expired'].includes(p.plan_status))
            .reduce((a, b) => a + Number(b.remaining_amount || 0), 0);
        $('#kCollected').text(collected.toLocaleString() + ' ' + esc(curr));
        $('#kOutstanding').text(outstanding.toLocaleString() + ' ' + esc(curr));
    }

    function renderTable(data, curr) {
        const tbody = $('#plansBody');
        tbody.empty();
        data.forEach(p => {
            const pct = Math.max(0, Math.min(100, Number(p.progress_percent || 0)));
            const remaining = Number(p.remaining_amount || 0);
            const canPay = ['pending', 'active', 'near_expiry', 'expired'].includes(p.plan_status) && remaining > 0;
            const safeCurr = esc(curr);
            
            let productHtml = '';
            if (p.products && p.products.length > 0) {
                productHtml = p.products.map(prod => 
                    `<div style="font-weight:600;">${esc(prod.product_name)}</div>`
                ).join('');
                if (p.products.length > 1) {
                    productHtml += `<small class="text-muted">${p.products.length} items</small>`;
                }
            } else {
                productHtml = `<div style="font-weight:700;">${esc(p.product_name)}</div>`;
            }
            
            tbody.append(`
                <tr>
                    <td><strong>#${Number(p.plan_id)}</strong></td>
                    <td>
                        ${productHtml}
                        <small class="text-muted">${esc(p.created_by_name || '')}</small>
                    </td>
                    <td><span class="status-pill st-${esc(p.plan_status)}">${esc(p.plan_status)}</span></td>
                    <td>${Number(p.total_amount).toLocaleString()} ${safeCurr}${Number(p.discount_amount || 0) > 0 ? `<div style="font-size:11px;color:#059669;font-weight:600;">−${Number(p.discount_amount).toLocaleString()} ${safeCurr} discount</div>` : ''}</td>
                    <td class="text-success">${Number(p.paid_total).toLocaleString()}</td>
                    <td class="text-warning">${Number(p.remaining_amount).toLocaleString()}</td>
                    <td style="min-width: 120px;">
                        <div class="d-flex justify-content-between"><small>${pct}%</small></div>
                        <div class="progress-track"><div class="progress-fill" style="width:${pct}%"></div></div>
                    </td>
                    <td>
                        <div class="btn-group">
                            <button class="btn btn-sm btn-outline-primary" onclick="viewSchedule(${Number(p.plan_id)})"><i class="fas fa-calendar"></i></button>
                            ${canPay ? `<a href="../payments/make_payment.php?plan_id=${Number(p.plan_id)}" class="btn btn-sm btn-success">Pay</a>` : ''}
                            ${isAdmin ? `<button class="btn btn-sm btn-outline-danger" onclick="adminDelete(${Number(p.plan_id)})"><i class="fas fa-trash"></i></button>` : ''}
                        </div>
                    </td>
                </tr>
            `);
        });
    }

    function viewSchedule(id) {
        const p = plansCache.find(x => Number(x.plan_id) === Number(id));
        if (!p) { Swal.fire('Not found', '', 'error'); return; }
        const curr = 'Tsh';
        let html = `
            <div style="text-align:left; font-size:14px;">
                <div style="display:grid; grid-template-columns: 1fr 1fr; gap:16px; margin-bottom:24px; padding:20px; background:#f8fafc; border-radius:12px; border:1px solid #e2e8f0;">
                    <div>
                        <span style="color:#64748b; font-size:10px; text-transform:uppercase; font-weight:700;">Product</span><br>
                        <b style="color:#111827; font-size:16px;">${esc(p.product_name || '')}</b>
                    </div>
                    <div style="text-align:right;">
                        <span style="color:#64748b; font-size:10px; text-transform:uppercase; font-weight:700;">Reference</span><br>
                        <b style="color:#FF7A00; font-size:16px;">#${Number(p.plan_id)}</b>
                    </div>
                </div>
                <div style="color:#111827; font-size:12px; margin-bottom:12px; text-transform:uppercase; font-weight:700;">Milestones</div>
                <div style="border:1px solid #e2e8f0; border-radius:12px; overflow:hidden;">
                    <table style="width:100%; border-collapse:collapse;">
                        <thead>
                            <tr style="background:#f8fafc;">
                                <th style="padding:12px; text-align:left; font-size:10px; color:#64748b;">Milestone</th>
                                <th style="padding:12px; text-align:right; font-size:10px; color:#64748b;">Amount</th>
                                <th style="padding:12px; text-align:center; font-size:10px; color:#64748b;">Due By</th>
                            </tr>
                        </thead>
                        <tbody>
                            ${(p.schedule || []).map(s => `
                                <tr style="border-top:1px solid #f1f5f9;">
                                    <td style="padding:12px; font-weight:500;">${esc(s.title)}</td>
                                    <td style="padding:12px; text-align:right; font-weight:700; color:#FF7A00;">${curr} ${Number(s.amount).toLocaleString()}</td>
                                    <td style="padding:12px; text-align:center; color:#64748b;">${esc(new Date(s.due_date).toLocaleDateString())}</td>
                                </tr>
                            `).join('')}
                        </tbody>
                    </table>
                </div>
                <div style="margin-top:16px; padding:16px; background:#f8fafc; border-radius:12px; border:1px solid #e2e8f0;">
                    <div style="display:grid; grid-template-columns: 1fr 1fr 1fr; gap:12px; text-align:center;">
                        <div><span style="color:#64748b; font-size:10px; text-transform:uppercase; font-weight:700;">Total</span><br><b>${curr} ${Number(p.total_amount).toLocaleString()}</b></div>
                        <div><span style="color:#10b981; font-size:10px; text-transform:uppercase; font-weight:700;">Paid</span><br><b style="color:#10b981;">${curr} ${Number(p.paid_total || 0).toLocaleString()}</b></div>
                        <div><span style="color:#f59e0b; font-size:10px; text-transform:uppercase; font-weight:700;">Remaining</span><br><b style="color:#f59e0b;">${curr} ${Number(p.remaining_amount || 0).toLocaleString()}</b></div>
                    </div>
                </div>
            </div>
        `;
        Swal.fire({ title: 'Payment Schedule', html: html, width: '520px', confirmButtonColor: '#FF7A00', confirmButtonText: 'Close' });
    }

    function adminDelete(id) {
        if (!confirm('Delete this plan and all its payments?')) return;
        $.post(API_BASE + '?module=installments&action=delete', { plan_id: id }, function(r) {
            if (r.success) { loadPlans(); Swal.fire('Deleted', '', 'success'); }
            else { Swal.fire('Error', r.message || 'Delete failed', 'error'); }
        }, 'json');
    }
</script>

<?php
$content = ob_get_clean();
include CORE_PATH . 'layouts/admin.php';
?>
