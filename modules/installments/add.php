<?php
require_once '../../core/config.php';

use Core\Middleware\AuthMiddleware;

AuthMiddleware::requireAuth();


$username = $_SESSION['username'];
$user_id = (int)$_SESSION['user_id'];
$full_name = $_SESSION['full_name'] ?? $username;
$current_page = 'add_installment';

if (!hasPermission('apply_installments') && !hasPermission('view_installments') && !hasPermission('view_dashboard_admin')) {
    header("Location: ./");
    exit();
}

$isAdmin = hasPermission('view_dashboard_admin');
$service = new \Modules\Installments\InstallmentService();
$maxActivePlans = \Modules\Installments\InstallmentService::MAX_ACTIVE_PLANS;
$activePlanCount = $service->getActivePlanCount($user_id);
$hasReachedPlanLimit = !$service->isEligible($user_id);
if ($hasReachedPlanLimit && $isAdmin) {
    $hasReachedPlanLimit = false; // Admins can create unlimited plans
}

$prefProduct = (int)($_GET['product_id'] ?? 0);
$prefProducts = (string)($_GET['product_ids'] ?? '');
$site_name = getSiteBranding()['site_name'] ?? 'Lipa Pole';
$csrf_token = generateCSRFToken();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="csrf-token" content="<?php echo htmlspecialchars($csrf_token, ENT_QUOTES, 'UTF-8'); ?>">
    <meta http-equiv="Content-Security-Policy" content="script-src 'self' 'unsafe-inline' https://code.jquery.com https://cdn.jsdelivr.net https://cdnjs.cloudflare.com https://fonts.googleapis.com https://translate.google.com https://translate.googleapis.com https://static.cloudflareinsights.com; style-src 'self' 'unsafe-inline' https://cdnjs.cloudflare.com https://fonts.googleapis.com; img-src 'self' data: https:; connect-src 'self' https:;">
    <meta name="cf-analytics" content="false">
    <title>Installment Plan Wizard | <?php echo htmlspecialchars($site_name, ENT_QUOTES, 'UTF-8'); ?></title>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css">
    <link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&family=Outfit:wght@400;500;600;700;800&display=swap">
    <link rel="stylesheet" href="../../assets/css/main.css?v=8.0">
    <style>
        body.dashboard-body.add-installment-page { background: #f8fafc; color: #1e293b; font-family: 'Inter', -apple-system, sans-serif; }
        body.dashboard-body.add-installment-page .main-content,
        body.dashboard-body.add-installment-page .wizard-wrap,
        body.dashboard-body.add-installment-page .panel,
        body.dashboard-body.add-installment-page .kpi,
        body.dashboard-body.add-installment-page .rules-banner {
            background: transparent;
        }

        .wizard-wrap { max-width: 900px; margin: 0 auto; }

        .panel {
            background: #ffffff;
            border: 1px solid #e2e8f0;
            border-radius: 18px;
            padding: 26px;
            margin-bottom: 24px;
            box-shadow: 0 10px 30px rgba(15, 23, 42, 0.06);
        }

        .panel-header {
            display: flex;
            justify-content: space-between;
            flex-wrap: wrap;
            gap: 12px;
            align-items: center;
            margin-bottom: 16px;
        }

        .panel-header h1 {
            margin: 0;
            font-size: 1.9rem;
            color: #1e293b;
            font-weight: 800;
        }

        .panel-header p {
            margin: 4px 0 0;
            color: #475569;
            font-size: 0.95rem;
        }

        .wizard-grid { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 20px; }

        .kpi-grid { 
            display: grid; 
            grid-template-columns: repeat(3, 1fr); 
            gap: 16px; 
            margin-top: 8px; 
        }

        .kpi {
            background: #ffffff;
            border: 1px solid #e2e8f0;
            border-radius: 20px;
            padding: 20px 15px;
            transition: all 0.3s cubic-bezier(0.4, 0, 0.2, 1);
            box-shadow: 0 4px 12px rgba(15, 23, 42, 0.03);
            text-align: center;
            display: flex;
            flex-direction: column;
            justify-content: center;
        }

        .kpi:hover {
            transform: translateY(-4px);
            border-color: var(--brand-orange);
            box-shadow: 0 12px 24px rgba(255, 122, 0, 0.08);
        }

        .kpi-label { 
            font-size: 10px; 
            color: #64748b; 
            text-transform: uppercase; 
            letter-spacing: 1px; 
            font-weight: 800; 
            margin-bottom: 6px;
        }
        
        .kpi-value { 
            font-family: 'Outfit', sans-serif;
            font-size: clamp(1.1rem, 4vw, 1.8rem); 
            font-weight: 900; 
            color: #0f172a; 
            line-height: 1;
        }

        @media (max-width: 600px) {
            .kpi-grid {
                grid-template-columns: 1fr;
                gap: 12px;
            }
            .kpi {
                padding: 18px;
                text-align: left;
                align-items: flex-start;
            }
            .kpi-value {
                font-size: 1.6rem;
            }
        }

        .rules-banner {
            background: #fffbf2;
            border-left: 4px solid #FF7A00;
            padding: 18px;
            border-radius: 14px;
            color: #1e293b;
            line-height: 1.6;
        }
        .rules-banner strong { color: #0f172a; }

        .form-label { color: #1e293b; font-size: 14px; font-weight: 600; margin-bottom: 8px; display: block; }
        .form-control {
            width: 100%;
            padding: 14px 16px;
            background: #ffffff;
            border: 1px solid #e2e8f0;
            border-radius: 12px;
            color: #1e293b;
            font-size: 0.95rem;
            transition: border-color 0.2s, box-shadow 0.2s;
        }
        .form-control:focus {
            border-color: #FF7A00;
            outline: none;
            box-shadow: 0 0 0 4px rgba(255, 122, 0, 0.12);
        }

        .toolbar {
            display: flex;
            flex-wrap: wrap;
            gap: 12px;
            justify-content: flex-end;
            margin-top: 12px;
        }

        .add-installment-page .btn-primary {
            background: #FF7A00;
            color: #ffffff;
            border: none;
        }
        .add-installment-page .btn-primary:hover {
            background: #e86a00;
        }
        .add-installment-page .btn-secondary {
            background: #f1f5f9;
            color: #1e293b;
            border: 1px solid #cbd5e1;
        }
        .add-installment-page .btn-secondary:hover {
            background: #e2e8f0;
        }

        .breadcrumb a,
        .breadcrumb span {
            color: #1e293b;
        }
        .breadcrumb .breadcrumb-sep {
            color: #64748b;
        }

        @media (max-width: 768px) {
            .wizard-grid { grid-template-columns: 1fr; }
            .panel-header { flex-direction: column; align-items: flex-start; }
            .toolbar { justify-content: stretch; }
        }
    </style>
</head>
<body class="dashboard-body add-installment-page">
<?php include '../system/mobile-menu.php'; ?>
<div class="app-container">
    <?php include '../system/sidebar.php'; ?>
    <div class="main-content">
        <div class="breadcrumb">
            <a href="../products/catalog.php"><i class="fas fa-box"></i> Products</a>
            <span class="breadcrumb-sep">/</span>
            <span>Installment Wizard</span>
        </div>

        <div class="header" style="margin-bottom:30px;">
            <div>
                <h1 style="font-size: 1.8rem;"><i class="fas fa-file-invoice-dollar" style="color:#FF7A00;margin-right:12px;"></i>Installment Plan Wizard</h1>
                <p style="color:#64748b;font-size:0.95rem;margin-top:6px;">Create a new 3-month flexible installment plan for your members.</p>
            </div>
            <a href="index.php" class="btn btn-secondary" style="border-radius:12px;"><i class="fas fa-list"></i> View All Plans</a>
        </div>

        <div class="wizard-wrap">
            <div class="panel">
                <?php if ($hasReachedPlanLimit): ?>
                <div class="rules-banner" style="background:#fee2e2; border-left-color:#ef4444; color:#991b1b;">
                    <i class="fas fa-exclamation-triangle" style="margin-right:8px;color:#ef4444;"></i>
                    <strong>Action Required:</strong> You currently have <strong><?php echo (int)$activePlanCount; ?> of <?php echo (int)$maxActivePlans; ?></strong> active installment plans. Our policy allows up to <strong><?php echo (int)$maxActivePlans; ?> active plans at a time</strong>. Please complete or settle an existing plan before starting a new one.
                </div>
                <?php else: ?>
                <div class="rules-banner">
                    <i class="fas fa-info-circle" style="margin-right:8px;color:#FF7A00;"></i>
                    <strong>Standard Policy:</strong> 30% initial deposit at plan creation, remaining balance to be cleared within 3 months. Clients may hold up to <strong><?php echo (int)$maxActivePlans; ?> active plans</strong> at a time<?php if (!hasPermission('view_dashboard_admin')): ?> (currently using <strong><?php echo (int)$activePlanCount; ?> of <?php echo (int)$maxActivePlans; ?></strong>)<?php endif; ?>. Cancellation refund applies a 15% administrative penalty.
                </div>
                <?php endif; ?>
            </div>

            <div class="panel">
                <div class="wizard-grid">
                    <div style="grid-column: span 2;">
                        <label class="form-label">Select Products (Multiple)</label>
                        <div class="search-box" style="margin-bottom: 12px; position: relative;">
                            <i class="fas fa-search" style="position: absolute; left: 14px; top: 50%; transform: translateY(-50%); color: #64748b;"></i>
                            <input type="text" id="productSearch" class="form-control" placeholder="Search equipment..." onkeyup="filterProducts()" style="padding-left: 40px; border-radius: 12px; background: #f8fafc;">
                        </div>
                        <div id="productsList" style="max-height: 200px; overflow-y: auto; border: 1px solid #e2e8f0; border-radius: 12px; padding: 12px; background: #f8fafc;">
                            <!-- Products loaded via JS -->
                        </div>
                        <small class="text-muted" style="margin-top: 8px; display: block;">Select one or more products for your installment plan</small>
                    </div>
                    <?php if ($isAdmin): ?>
                    <div style="grid-column: span 2;">
                        <label class="form-label">Assign to Member</label>
                        <input type="text" id="userSearch" class="form-control" placeholder="Search member by name, username, or phone..." style="margin-bottom:8px; background:#f8fafc;">
                        <select id="user_id" class="form-control"></select>
                    </div>
                    <div style="grid-column: span 2; background:#f0fdf4; border:1px solid #bbf7d0; border-radius:14px; padding:16px;">
                        <div style="font-size:13px; font-weight:700; color:#166534; margin-bottom:10px;">
                            <i class="fas fa-tag" style="margin-right:6px;"></i>Admin Discount (Fixed Currency &mdash; Optional)
                        </div>
                        <div class="wizard-grid">
                            <div>
                                <label class="form-label" style="color:#166534; font-size:13px;">Additional Entire-Plan Discount (<span class="js-curr">Tsh</span>)</label>
                                <input type="number" id="plan_discount" class="form-control" min="0" step="100" placeholder="0" style="border-color:#86efac;">
                            </div>
                            <div>
                                <label class="form-label" style="color:#166534; font-size:13px;">Discount Note / Reason (Optional)</label>
                                <input type="text" id="discount_reason" class="form-control" maxlength="255" placeholder="e.g. Agreed loyal customer discount" style="border-color:#86efac;">
                            </div>
                        </div>
                        <small style="display:block; margin-top:8px; color:#15803d;">Apply a fixed <span class="js-curr">Tsh</span> discount per product above, on the entire plan here, or both. Catalog prices from the parent website are not modified.</small>
                    </div>
                    <?php endif; ?>
                </div>
                <div class="wizard-grid" style="margin-top:16px;">
                    <div>
                        <label class="form-label">Initial Deposit Method</label>
                        <select id="deposit_method" class="form-control">
                            <option value="Selcom" selected>Mobile Pay</option>
                            <option value="Offline Cash">Manual [Offline Cash]</option>
                        </select>
                    </div>
                    <div>
                        <label class="form-label">Mobile Pay Phone Number</label>
                        <input id="deposit_phone" type="text" class="form-control" placeholder="07XXXXXXXX / 2557XXXXXXXX">
                    </div>
                </div>
            </div>

            <div class="panel">
                <div id="discountSummaryBar" style="display:none; background:#ecfdf5; border:1px solid #a7f3d0; border-radius:12px; padding:12px 16px; margin-bottom:14px; font-size:13px; color:#065f46; flex-wrap:wrap; gap:16px; align-items:center; justify-content:space-between;">
                    <span>Original Price: <strong id="kOriginalPrice" style="text-decoration:line-through; color:#64748b;">0 Tsh</strong></span>
                    <span>Total Discount: <strong id="kTotalDiscount" style="color:#059669;">-0 Tsh</strong></span>
                    <span>Final Agreed Price: <strong id="kAgreedPrice" style="color:#0f172a;">0 Tsh</strong></span>
                </div>
                <div id="discountErrorBar" style="display:none; background:#fee2e2; border:1px solid #fca5a5; border-radius:12px; padding:10px 14px; margin-bottom:14px; font-size:13px; color:#991b1b; font-weight:600;"></div>
                <div class="kpi-grid">
                    <div class="kpi">
                        <div class="kpi-label">Total Amount</div>
                        <div class="kpi-value" id="kTotal">—</div>
                    </div>
                    <div class="kpi" style="border-color: rgba(255, 122, 0, 0.2);">
                        <div class="kpi-label">Initial Deposit (30%)</div>
                        <div class="kpi-value" style="color: #FF7A00;" id="kDeposit">—</div>
                    </div>
                    <div class="kpi" style="border-color: rgba(255, 122, 0, 0.2);">
                        <div class="kpi-label">Remaining Balance</div>
                        <div class="kpi-value" style="color: #FF7A00;" id="kRemainingBalance">—</div>
                    </div>
                </div>
            </div>

            <div class="toolbar">
                <a href="../products/catalog.php" class="btn btn-secondary" style="padding:12px 24px;border-radius:12px;">Discard</a>
                <button id="createBtn" class="btn btn-primary" style="padding:12px 30px;border-radius:12px;font-weight:700;" <?php echo ($hasReachedPlanLimit && !hasPermission('view_dashboard_admin')) ? 'disabled' : ''; ?>>
                    <i class="fas fa-check-circle"></i> Confirm & Launch Plan
                </button>
            </div>
        </div>
    </div>
</div>

<script src="https://code.jquery.com/jquery-3.7.1.min.js"></script>
<script src="<?php echo BASE_URL; ?>assets/vendor/sweetalert2/sweetalert2.all.min.js"></script>
<script>
const API_BASE = '<?php echo BASE_URL; ?>apis/gateway.php';
const IS_ADMIN = <?php echo $isAdmin ? 'true' : 'false'; ?>;
const CSRF_TOKEN = <?php echo json_encode($csrf_token, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
$.ajaxSetup({ headers: { 'X-CSRF-Token': CSRF_TOKEN } });
let products = [];
let users = [];
let currency = 'Tsh';
const preProduct = <?php echo $prefProduct; ?>;
const preProducts = <?php echo json_encode($prefProducts, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;

function escHtml(s) {
    return String(s ?? '').replace(/[&<>"']/g, m => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[m]));
}

function showDialog(arg1, arg2, arg3) {
    if (window.Swal && typeof window.Swal.fire === 'function') {
        return window.Swal.fire(arg1, arg2, arg3);
    }
    if (typeof arg1 === 'object' && arg1 !== null) {
        const plainText = arg1.text || String(arg1.html || '').replace(/<[^>]+>/g, ' ').replace(/\s+/g, ' ').trim();
        window.alert((arg1.title ? arg1.title + '\n\n' : '') + plainText);
    } else {
        window.alert((arg1 ? arg1 + '\n\n' : '') + (arg2 || ''));
    }
    return Promise.resolve({ isConfirmed: true });
}

function money(v){ return Number(v || 0).toLocaleString() + ' ' + currency; }

function filterProducts() {
    const query = $('#productSearch').val().toLowerCase();
    $('.product-item').each(function() {
        const name = $(this).find('label span').first().text().toLowerCase();
        if (name.includes(query)) {
            $(this).show();
        } else {
            $(this).hide();
        }
    });
}

function getSelectedProducts() {
    const selected = [];
    $('.product-checkbox:checked').each(function() {
        const productId = $(this).val();
        const product = products.find(p => Number(p.product_id) === Number(productId));
        if (product) {
            selected.push(product);
        }
    });
    return selected;
}

function getDiscountSnapshot() {
    const selected = getSelectedProducts();
    const originalTotal = selected.reduce((sum, p) => sum + Number(p.selling_price), 0);
    const productDiscounts = {};
    let productDiscountTotal = 0;
    let error = '';

    if (IS_ADMIN) {
        $('.product-checkbox:checked').each(function() {
            const pid = parseInt($(this).val(), 10);
            const product = products.find(p => Number(p.product_id) === pid);
            const unitPrice = product ? Number(product.selling_price) : 0;
            const $input = $(`.product-discount-input[data-product-id="${pid}"]`);
            const rawVal = ($input.val() || '').trim();
            const disc = rawVal === '' ? 0 : Number(rawVal);

            if (!Number.isFinite(disc) || disc < 0) {
                error = `Discount for "${product ? product.product_name : 'product'}" cannot be negative.`;
            } else if (disc > unitPrice) {
                error = `Discount for "${product ? product.product_name : 'product'}" cannot exceed ${money(unitPrice)}.`;
            }

            if (disc > 0) {
                productDiscounts[pid] = disc;
                productDiscountTotal += disc;
            }
        });
    }

    const rawPlanDisc = IS_ADMIN ? (($('#plan_discount').val() || '').trim()) : '';
    const planDiscount = rawPlanDisc === '' ? 0 : Number(rawPlanDisc);
    if (!error && IS_ADMIN && (!Number.isFinite(planDiscount) || planDiscount < 0)) {
        error = 'Entire-plan discount cannot be negative.';
    }

    const totalDiscount = +(productDiscountTotal + (Number.isFinite(planDiscount) ? planDiscount : 0)).toFixed(2);
    const finalTotal = +(originalTotal - totalDiscount).toFixed(2);

    if (!error && selected.length > 0 && finalTotal < 1) {
        error = 'Total discount is too high. Final agreed price must be at least 1 ' + currency + '.';
    }

    return {
        selected,
        originalTotal: +originalTotal.toFixed(2),
        productDiscounts,
        productDiscountTotal: +productDiscountTotal.toFixed(2),
        planDiscount: Number.isFinite(planDiscount) ? +planDiscount.toFixed(2) : 0,
        totalDiscount,
        finalTotal,
        error
    };
}

function renderCalc() {
    if (IS_ADMIN) {
        $('.product-checkbox').each(function() {
            const pid = parseInt($(this).val(), 10);
            const checked = $(this).is(':checked');
            const $wrap = $(`.product-discount-wrap[data-product-id="${pid}"]`);
            $wrap.toggle(checked);
            if (!checked) {
                return;
            }
            const product = products.find(p => Number(p.product_id) === pid);
            const unitPrice = product ? Number(product.selling_price) : 0;
            const rawVal = ($(`.product-discount-input[data-product-id="${pid}"]`).val() || '').trim();
            const disc = rawVal === '' ? 0 : Number(rawVal);
            const $preview = $wrap.find('.product-agreed-preview');
            if (Number.isFinite(disc) && disc > 0 && disc <= unitPrice) {
                const agreed = +(unitPrice - disc).toFixed(2);
                $preview.html(`<span style="text-decoration:line-through;color:#64748b;">${escHtml(money(unitPrice))}</span> &rarr; <strong style="color:#059669;">${escHtml(money(agreed))}</strong>`);
            } else if (disc > unitPrice) {
                $preview.html('<span style="color:#dc2626;font-weight:700;">Exceeds price</span>');
            } else {
                $preview.html('');
            }
        });
    }

    const snap = getDiscountSnapshot();
    const displayTotal = Math.max(0, snap.finalTotal);
    const dep = +(displayTotal * 0.30).toFixed(2);
    const rem = +(displayTotal - dep).toFixed(2);
    $('#kTotal').text(money(displayTotal));
    $('#kDeposit').text(money(dep));
    $('#kRemainingBalance').text(money(rem));

    if (IS_ADMIN && snap.totalDiscount > 0 && snap.selected.length > 0) {
        $('#kOriginalPrice').text(money(snap.originalTotal));
        $('#kTotalDiscount').text('-' + money(snap.totalDiscount));
        $('#kAgreedPrice').text(money(displayTotal));
        $('#discountSummaryBar').css('display', 'flex');
    } else {
        $('#discountSummaryBar').hide();
    }

    if (snap.error) {
        $('#discountErrorBar').text(snap.error).show();
    } else {
        $('#discountErrorBar').hide().text('');
    }
}

function loadProducts() {
    $.getJSON(API_BASE + '?module=products&action=list', function(r){
        if (!r.success) return;
        currency = r.currency || 'Tsh';
        $('.js-curr').text(currency);
        products = (r.data || []).filter(x => Number(x.selling_price) > 0 && Number(x.is_in_stock ?? 1) === 1);
        
        let html = '';
        products.forEach(p => {
            const pid = Number(p.product_id);
            const discountRow = IS_ADMIN ? `
                <div class="product-discount-wrap" data-product-id="${pid}" style="display:none; margin:8px 0 2px 30px; align-items:center; gap:8px; flex-wrap:wrap;">
                    <label style="font-size:12px; font-weight:600; color:#166534; margin:0;">Discount (${escHtml(currency)}):</label>
                    <input type="number" min="0" step="100" class="form-control product-discount-input" data-product-id="${pid}" placeholder="0" style="width:140px; padding:6px 10px; font-size:13px; border-color:#86efac;">
                    <span class="product-agreed-preview" style="font-size:12px;"></span>
                </div>
            ` : '';
            html += `
                <div class="product-item" style="padding: 10px; border-bottom: 1px solid #e2e8f0; transition: background 0.2s;">
                    <div style="display: flex; align-items: center;">
                        <input type="checkbox" class="product-checkbox" value="${pid}" id="product_${pid}" style="margin-right: 12px; width: 18px; height: 18px;">
                        <label for="product_${pid}" style="flex: 1; cursor: pointer; display: flex; justify-content: space-between; align-items: center;">
                            <span style="font-weight: 600; color: #1e293b;">${escHtml(p.product_name)}</span>
                            <span style="color: #FF7A00; font-weight: 700;">${escHtml(money(p.selling_price))}</span>
                        </label>
                    </div>
                    ${discountRow}
                </div>
            `;
        });
        $('#productsList').html(html);
        
        if (preProduct) {
            $(`#product_${preProduct}`).prop('checked', true);
        }
        if (preProducts) {
            preProducts.split(',').forEach(id => {
                const pid = parseInt(id.trim(), 10);
                if (pid > 0) $(`#product_${pid}`).prop('checked', true);
            });
        }
        
        // Add click & input handlers
        $('.product-checkbox').on('change', renderCalc);
        if (IS_ADMIN) {
            $('.product-discount-input').on('input change', renderCalc);
            $('#plan_discount').off('input change').on('input change', renderCalc);
        }
        renderCalc();
    });
}

function renderUserOptions(filterText = '') {
    const selectedVal = $('#user_id').val() || '';
    const q = (filterText || '').trim().toLowerCase();
    const filtered = users.filter(u => {
        if (!q) return true;
        const hay = `${u.full_name || ''} ${u.username || ''} ${u.phone || ''} ${u.email || ''} ${u.role_name || u.role || ''}`.toLowerCase();
        return hay.includes(q);
    });

    if (filtered.length === 0) {
        $('#user_id').html('<option value="">No matching members found</option>');
        return;
    }

    let opts = '<option value="">-- Select Member --</option>';
    opts += filtered.map(u => {
        const uid = Number(u.user_id ?? u.id);
        const name = u.full_name || u.username || ('User #' + uid);
        const extra = u.phone ? ` - ${u.phone}` : (u.username ? ` (@${u.username})` : '');
        const role = u.role_name || u.role || 'Customer';
        return `<option value="${uid}">${escHtml(name)}${escHtml(extra)} (${escHtml(role)})</option>`;
    }).join('');
    $('#user_id').html(opts);
    if (selectedVal && filtered.some(u => String(Number(u.user_id ?? u.id)) === String(selectedVal))) {
        $('#user_id').val(selectedVal);
    }
}

function loadUsersForAdmin() {
    <?php if ($isAdmin): ?>
    $.getJSON(API_BASE + '?module=users&action=list', function(r){
        if (!r.success) return;
        const userList = (r.data && r.data.users) ? r.data.users : (Array.isArray(r.data) ? r.data : []);
        users = userList.filter(u => {
            const uid = Number(u.user_id ?? u.id);
            return Number.isInteger(uid) && uid > 0 && Number(u.is_active ?? 1) === 1;
        }).sort((a, b) => {
            const aCust = String(a.role || '').toLowerCase() === 'customer' ? 0 : 1;
            const bCust = String(b.role || '').toLowerCase() === 'customer' ? 0 : 1;
            if (aCust !== bCust) return aCust - bCust;
            return String(a.full_name || a.username || '').localeCompare(String(b.full_name || b.username || ''));
        });
        renderUserOptions($('#userSearch').val() || '');
        $('#userSearch').off('input').on('input', function() {
            renderUserOptions($(this).val());
        });
    });
    <?php endif; ?>
}

$('#createBtn').on('click', function() {
    const snap = getDiscountSnapshot();
    if (snap.selected.length === 0) { showDialog('Error', 'Please select at least one product', 'error'); return; }
    if (snap.error) { showDialog('Invalid Discount', snap.error, 'warning'); return; }

    const productIds = snap.selected.map(p => p.product_id);
    
    const postData = {
        product_ids: productIds,
        total_amount: snap.finalTotal,
        duration_months: 3,
        deposit_method: $('#deposit_method').val(),
        deposit_phone: ($('#deposit_phone').val() || '').trim()
    };
    <?php if ($isAdmin): ?>
    const selectedUserId = parseInt($('#user_id').val(), 10);
    if (!Number.isInteger(selectedUserId) || selectedUserId <= 0) {
        showDialog('Member Required', 'Please select a member for this installment plan.', 'warning');
        return;
    }
    postData.user_id = selectedUserId;
    if (snap.planDiscount > 0) {
        postData.plan_discount = snap.planDiscount;
    }
    if (Object.keys(snap.productDiscounts).length > 0) {
        postData.product_discounts = snap.productDiscounts;
    }
    const discReason = ($('#discount_reason').val() || '').trim();
    if (discReason) {
        postData.discount_reason = discReason;
    }
    <?php endif; ?>
    if (postData.deposit_method === 'Selcom' && !postData.deposit_phone) {
        showDialog('Error', 'Phone number is required for Mobile Pay initial deposit', 'error');
        return;
    }
    
    const btn = $(this);
    btn.prop('disabled', true).html('<i class="fas fa-spinner fa-spin"></i> Processing...');
    
    $.post(API_BASE + '?module=installments&action=create', postData, function(r){
        btn.prop('disabled', false).html('<i class="fas fa-check-circle"></i> Confirm & Launch Plan');
        
        if (!r.success) {
            showDialog('Error', r.message || 'Failed to create plan', 'error');
            return;
        }
        
        // If Selcom payment method selected, redirect to payments module
        if (r.is_selcom && r.redirect_to_payment && r.payment_url) {
            showDialog({
                title: 'Plan Created!',
                html: '<div style="text-align:left;">' +
                      '<p><strong>Plan created successfully!</strong></p>' +
                      '<p>Redirecting you to complete your initial deposit payment...</p>' +
                      '<div style="background:#fef3c7;border:1px solid #f59e0b;border-radius:8px;padding:12px;margin:15px 0;font-size:13px;">' +
                      '<i class="fas fa-info-circle" style="color:#f59e0b;margin-right:8px;"></i>' +
                      '<strong>Note:</strong> Once payment is complete, your plan will be automatically activated.' +
                      '</div></div>',
                icon: 'success',
                timer: 2000,
                timerProgressBar: true,
                showConfirmButton: false,
                allowOutsideClick: false
            }).then(() => {
                window.location.href = r.payment_url;
            });
        } else if (r.is_selcom && !r.redirect_to_payment) {
            // Selcom selected but something went wrong with redirect URL
            showDialog({
                title: 'Plan Created - Payment Pending',
                html: 'Installment plan created. Please complete your deposit payment from the Installments page.',
                icon: 'info',
                confirmButtonText: 'View My Plans'
            }).then(() => {
                window.location.href = 'index.php';
            });
        } else {
            showDialog({
                title: 'Plan Created',
                text: IS_ADMIN
                    ? 'Installment plan created for the selected member.'
                    : 'Your installment plan has been created. Please visit our office to make the initial deposit.',
                icon: 'success',
                confirmButtonText: IS_ADMIN ? 'View All Plans' : 'View My Plans'
            }).then(() => {
                window.location.href = 'index.php';
            });
        }
    }, 'json').fail(function(xhr) {
        btn.prop('disabled', false).html('<i class="fas fa-check-circle"></i> Confirm & Launch Plan');
        showDialog('Error', 'Server error. Please try again.', 'error');
    });
});

$(function(){ loadProducts(); loadUsersForAdmin(); });
</script>
</body>
</html>

