<?php
/**
 * Make Payment - Clean Mobile-First Payment Page
 * Can be accessed from installments with ?plan_id=X
 */
require_once '../../core/config.php';

use Core\Middleware\AuthMiddleware;
use Core\Middleware\OwnershipValidator;

AuthMiddleware::requireAuth();

$planId = (int)($_GET['plan_id'] ?? 0);
$username = $_SESSION['username'];
$userId = (int)$_SESSION['user_id'];
$fullName = $_SESSION['full_name'] ?? $username;
$isElevated = OwnershipValidator::isElevated();

// Get plan details if plan_id provided
$plan = null;
$remaining = 0.0;
$minAllowed = 1.0;
$defaultPayAmount = 0.0;
$isCanceled = false;
$depositShortfall = 0.0;
if ($planId > 0) {
    $conn = getDBConnection();
    $sql = "
        SELECT p.*,
               COALESCE(NULLIF(p.product_name, ''), pr.product_name) AS product_name,
               (SELECT COALESCE(SUM(pay.amount - COALESCE(pay.refunded_amount, 0)), 0)
                FROM installment_plan_payments pay
                WHERE pay.plan_id = p.plan_id AND pay.payment_status = 'paid') AS paid_amount
        FROM installment_plans p
        LEFT JOIN products pr ON p.product_id = pr.product_id
        WHERE p.plan_id = ?
    ";
    if (!$isElevated) {
        $sql .= " AND p.user_id = ?";
    }
    $sql .= " LIMIT 1";

    $stmt = $conn->prepare($sql);
    if ($isElevated) {
        $stmt->bind_param("i", $planId);
    } else {
        $stmt->bind_param("ii", $planId, $userId);
    }
    $stmt->execute();
    $result = $stmt->get_result();
    $plan = $result->fetch_assoc();
    $stmt->close();

    if ($plan) {
        $isCanceled = ($plan['plan_status'] === 'canceled');
        $remaining = max(0.0, round((float)$plan['total_amount'] - (float)$plan['paid_amount'], 2));
        $depositShortfall = max(0.0, round((float)$plan['initial_deposit_amount'] - (float)$plan['paid_amount'], 2));
        $isDepositRequest = (!empty($_GET['deposit']) || ($plan['plan_status'] === 'pending' && $depositShortfall > 0));
        if ($isDepositRequest && $depositShortfall > 0) {
            $defaultPayAmount = min($remaining, $depositShortfall);
            if (!$isElevated) {
                $minAllowed = $defaultPayAmount;
            }
        } else {
            $defaultPayAmount = $remaining;
        }
    }
}

$branding = getSiteBranding();
$siteName = htmlspecialchars($branding['site_name']);
$rawLogo = $branding['site_logo'];
$siteLogoUrl = preg_match('#^https?://#i', $rawLogo) ? $rawLogo : (BASE_URL . ltrim($rawLogo, '/'));
$csrfToken = generateCSRFToken();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="csrf-token" content="<?php echo htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8'); ?>">
    <title>Make Payment | <?php echo $siteName; ?></title>
    
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css">
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;600;700;800&family=Outfit:wght@600;700;800&display=swap" rel="stylesheet">
    <script src="https://code.jquery.com/jquery-3.7.1.min.js"></script>
    <script>$.ajaxSetup({ headers: { 'X-CSRF-Token': '<?php echo htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8'); ?>' } });</script>
    <script src="<?php echo BASE_URL; ?>assets/vendor/sweetalert2/sweetalert2.all.min.js"></script>
    
    <style>
        :root {
            --brand-orange: #FF7A00;
            --brand-navy: #0F172A;
            --brand-bg: #F8FAFC;
            --card-bg: #FFFFFF;
            --text-main: #1E293B;
            --text-secondary: #64748B;
            --border: #E2E8F0;
            --radius-lg: 24px;
            --radius-md: 16px;
        }

        * { margin: 0; padding: 0; box-sizing: border-box; }
        
        body {
            background-color: var(--brand-bg);
            background-image: radial-gradient(circle at top right, rgba(255,122,0,0.05), transparent),
                              radial-gradient(circle at bottom left, rgba(15,23,42,0.05), transparent);
            min-height: 100vh;
            color: var(--text-main);
            font-family: 'Inter', sans-serif;
            display: flex;
            flex-direction: column;
            align-items: center;
            justify-content: center;
            padding: 20px;
        }

        .payment-wrapper {
            width: 100%;
            max-width: 900px;
            display: flex;
            flex-direction: column;
            gap: 20px;
        }

        .payment-header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            padding: 0 8px;
        }
        .payment-header img { height: 32px; filter: drop-shadow(0 2px 4px rgba(0,0,0,0.05)); }
        
        .back-btn {
            background: white;
            border: 1px solid var(--border);
            padding: 8px 16px;
            border-radius: 10px;
            color: var(--text-secondary);
            text-decoration: none;
            font-size: 12px;
            font-weight: 700;
            display: flex;
            align-items: center;
            gap: 8px;
            transition: all 0.2s cubic-bezier(0.4, 0, 0.2, 1);
        }

        .payment-card {
            background: var(--card-bg);
            border: 1px solid var(--border);
            border-radius: var(--radius-lg);
            box-shadow: 0 20px 25px -5px rgba(0,0,0,0.05);
            position: relative;
            overflow: hidden;
            padding: 0;
        }

        .payment-form-grid {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 0;
        }

        .payment-card::before {
            content: '';
            position: absolute;
            top: 0; left: 0; right: 0; height: 6px;
            background: linear-gradient(90deg, var(--brand-orange), #FFB169);
        }

        .payment-col { padding: 40px; }
        .payment-col-left { border-right: 1px solid var(--border); background: #ffffff; }
        .payment-col-right { background: #F8FAFC; }

        @media (max-width: 768px) {
            .payment-form-grid { grid-template-columns: 1fr; }
            .payment-col-left { border-right: none; border-bottom: 1px solid var(--border); }
            .payment-col { padding: 24px; }
            body { justify-content: flex-start; padding-top: 20px; }
        }

        .plan-info {
            background: #F8FAFC;
            padding: 24px;
            border-radius: var(--radius-md);
            margin-bottom: 30px;
            border: 1px solid var(--border);
        }
        .plan-info h3 {
            font-size: 11px;
            color: var(--text-secondary);
            margin-bottom: 12px;
            font-weight: 800;
            text-transform: uppercase;
            letter-spacing: 1px;
            display: flex;
            align-items: center;
            gap: 6px;
        }
        .plan-info .product-name {
            font-family: 'Outfit', sans-serif;
            font-size: 20px;
            font-weight: 800;
            color: var(--brand-navy);
            margin-bottom: 16px;
            line-height: 1.2;
        }
        .plan-info .amount-row {
            display: flex;
            justify-content: space-between;
            align-items: center;
            padding: 14px 0;
            border-top: 1px dashed var(--border);
        }
        .plan-info .amount-row:first-of-type { border-top: none; padding-top: 0; }
        .plan-info .label { font-size: 13px; color: var(--text-secondary); font-weight: 600; }
        .plan-info .value { font-size: 15px; font-weight: 800; color: var(--brand-navy); }
        .plan-info .remaining { color: var(--brand-orange); font-size: 22px; font-family: 'Outfit', sans-serif; }

        .form-section {
            margin-bottom: 28px;
        }
        .form-section label {
            display: block;
            font-size: 11px;
            font-weight: 800;
            color: var(--text-secondary);
            margin-bottom: 10px;
            text-transform: uppercase;
            letter-spacing: 1px;
        }
        .form-input {
            width: 100%;
            background: #FFFFFF;
            border: 2px solid var(--border);
            padding: 16px 20px;
            border-radius: 14px;
            color: var(--brand-navy);
            font-family: inherit;
            font-size: 16px;
            font-weight: 700;
            transition: all 0.2s;
        }
        .form-input:focus {
            border-color: var(--brand-orange);
            outline: none;
            box-shadow: 0 0 0 4px rgba(255,122,0,0.08);
        }

        .payment-methods {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 12px;
            margin-bottom: 16px;
        }
        @media (max-width: 400px) {
            .payment-methods { grid-template-columns: 1fr; }
        }

        .method-option {
            display: flex;
            flex-direction: column;
            align-items: center;
            justify-content: center;
            text-align: center;
            padding: 20px;
            border: 2px solid var(--border);
            border-radius: var(--radius-md);
            cursor: pointer;
            transition: all 0.2s;
            background: white;
            position: relative;
            gap: 12px;
        }
        .method-option:hover { border-color: var(--brand-orange); background: #FFFBF7; }
        .method-option.active { 
            border-color: var(--brand-orange); 
            background: rgba(255,122,0,0.04); 
            box-shadow: 0 4px 12px rgba(255,122,0,0.05);
        }
        
        .method-option input[type="radio"] {
            position: absolute;
            opacity: 0;
        }

        .method-icon-wrap {
            width: 44px;
            height: 44px;
            border-radius: 50%;
            background: #F1F5F9;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 18px;
            color: var(--text-secondary);
            transition: 0.2s;
        }
        .method-option.active .method-icon-wrap { background: var(--brand-orange); color: white; }

        .method-title {
            font-weight: 800;
            color: var(--brand-navy);
            font-size: 14px;
        }
        .method-desc {
            font-size: 11px;
            color: var(--text-secondary);
            line-height: 1.4;
        }

        .carriers-section {
            background: #F8FAFC;
            padding: 16px;
            border-radius: var(--radius-md);
            border: 1px solid var(--border);
            margin-bottom: 20px;
        }
        .carriers-label {
            font-size: 10px;
            font-weight: 800;
            color: var(--text-secondary);
            margin-bottom: 12px;
            text-transform: uppercase;
            letter-spacing: 1px;
            text-align: center;
        }
        .carriers-grid {
            display: flex;
            gap: 15px;
            align-items: center;
            justify-content: center;
            flex-wrap: wrap;
        }
        .carriers-grid img { height: 28px; object-fit: contain; filter: drop-shadow(0 2px 4px rgba(0,0,0,0.05)); }
        .carriers-grid img:hover { transform: scale(1.1); }

        .phone-section { display: none; margin-bottom: 20px; }
        .phone-section.active { display: block; }

        .btn-pay {
            width: 100%;
            background: var(--brand-navy);
            color: #fff;
            border: none;
            padding: 20px;
            border-radius: var(--radius-md);
            font-size: 14px;
            font-weight: 800;
            text-transform: uppercase;
            letter-spacing: 1.5px;
            cursor: pointer;
            transition: all 0.3s cubic-bezier(0.4, 0, 0.2, 1);
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 12px;
        }
        .btn-pay:hover {
            background: #1e293b;
            transform: translateY(-2px);
            box-shadow: 0 10px 25px rgba(15,23,42,0.15);
        }
        .btn-pay:active { transform: scale(0.98); }

        .quick-amounts {
            display: flex;
            gap: 8px;
            margin-top: 14px;
            flex-wrap: wrap;
        }
        .quick-amount {
            padding: 8px 16px;
            background: white;
            border: 1px solid var(--border);
            border-radius: 10px;
            font-size: 12px;
            font-weight: 700;
            color: var(--text-secondary);
            cursor: pointer;
            transition: 0.2s;
        }
        .quick-amount:hover {
            border-color: var(--brand-orange);
            color: var(--brand-orange);
            background: #FFFBF7;
        }
    </style>
</head>
<body>
    <div class="payment-wrapper">
        <div class="payment-header">
            <img src="<?php echo htmlspecialchars($siteLogoUrl, ENT_QUOTES, 'UTF-8'); ?>" alt="<?php echo $siteName; ?>">
            <a href="<?php echo $planId > 0 ? '../installments/' : './'; ?>" class="back-btn">
                <i class="fas fa-arrow-left"></i> Back
            </a>
        </div>

        <div class="payment-card">
            <?php if ($planId <= 0 || !$plan): ?>
            <div class="payment-col" style="text-align:center; padding: 60px 30px;">
                <i class="fas fa-exclamation-circle" style="font-size: 48px; color: var(--brand-orange); margin-bottom: 16px;"></i>
                <h2 style="font-size: 20px; color: var(--brand-navy); margin-bottom: 8px;">
                    <?php echo $planId <= 0 ? 'No Installment Plan Selected' : 'Installment Plan Not Found'; ?>
                </h2>
                <p style="color: var(--text-secondary); font-size: 14px; margin-bottom: 24px;">
                    <?php echo $planId <= 0 ? 'Please select an installment plan before making a payment.' : 'The requested installment plan could not be found or you do not have access to it.'; ?>
                </p>
                <a href="<?php echo $planId > 0 ? '../installments/' : './'; ?>" class="back-btn" style="display:inline-flex;">
                    <i class="fas fa-arrow-left"></i> Back to Plans
                </a>
            </div>
            <?php elseif ($isCanceled): ?>
            <div class="payment-col" style="text-align:center; padding: 60px 30px;">
                <i class="fas fa-ban" style="font-size: 48px; color: #EF4444; margin-bottom: 16px;"></i>
                <h2 style="font-size: 20px; color: var(--brand-navy); margin-bottom: 8px;">Plan Canceled</h2>
                <p style="color: var(--text-secondary); font-size: 14px; margin-bottom: 24px;">
                    Payments are disabled for canceled plans (<?php echo htmlspecialchars($plan['product_name']); ?>).
                </p>
                <a href="../installments/" class="back-btn" style="display:inline-flex;">
                    <i class="fas fa-arrow-left"></i> Back to Plans
                </a>
            </div>
            <?php elseif ($remaining <= 0): ?>
            <div class="payment-col" style="text-align:center; padding: 60px 30px;">
                <i class="fas fa-check-circle" style="font-size: 48px; color: #10B981; margin-bottom: 16px;"></i>
                <h2 style="font-size: 20px; color: var(--brand-navy); margin-bottom: 8px;">Plan Fully Paid</h2>
                <p style="color: var(--text-secondary); font-size: 14px; margin-bottom: 24px;">
                    <?php echo htmlspecialchars($plan['product_name']); ?> has no remaining balance.
                </p>
                <a href="../installments/" class="back-btn" style="display:inline-flex;">
                    <i class="fas fa-arrow-left"></i> Back to Plans
                </a>
            </div>
            <?php else: ?>
            <form id="paymentForm">
                <input type="hidden" name="plan_id" value="<?php echo $planId; ?>">
                
                <div class="payment-form-grid">
                    <!-- Left Column: Primary Actions -->
                    <div class="payment-col payment-col-left">
                        <div class="phone-section active" id="phoneSection" style="margin-bottom: 24px;">
                            <label>Mobile Number *</label>
                            <input type="tel" name="phone" id="phone" class="form-input" 
                                   placeholder="e.g. 07XXXXXXXX">
                            <small style="display:block;margin-top:8px;color:var(--text-secondary);font-size:11px;">
                                Receive payment request on this number.
                            </small>
                        </div>

                        <div class="form-section" style="margin-bottom: 0;">
                            <label>Amount to Pay (Tsh) *</label>
                            <input type="number" name="amount" id="amount" class="form-input" 
                                   placeholder="<?php echo $minAllowed > 1 ? 'Enter amount (min ' . number_format($minAllowed) . ' TSH)' : 'Enter amount you want to pay (e.g. 50,000)'; ?>" 
                                   value="" 
                                   min="<?php echo $minAllowed; ?>" max="<?php echo $remaining; ?>" step="any" required>
                            <div style="font-size: 11px; color: var(--text-secondary); margin-top: 6px; font-weight: 500;">
                                <i class="fas fa-info-circle" style="color: var(--brand-orange); margin-right: 4px;"></i>
                                <?php if ($minAllowed > 1): ?>
                                Minimum initial deposit required is <strong><?php echo number_format($minAllowed); ?> TSH</strong> (up to remaining <?php echo number_format($remaining); ?> TSH).
                                <?php else: ?>
                                You can pay <strong>any custom amount</strong> up to your remaining balance.
                                <?php endif; ?>
                            </div>
                            <?php if ($remaining > 0): ?>
                            <div class="quick-amounts">
                                <?php if ($depositShortfall > 0 && $depositShortfall < $remaining): ?>
                                <div class="quick-amount" onclick="setAmount(<?php echo $depositShortfall; ?>)">
                                    Deposit (<?php echo number_format($depositShortfall); ?> TSH)
                                </div>
                                <?php endif; ?>
                                <div class="quick-amount" onclick="setAmount(<?php echo $remaining; ?>)">
                                    <i class="fas fa-bolt"></i> Full (<?php echo number_format($remaining); ?> TSH)
                                </div>
                                <?php if ($remaining > 10000 && ($remaining / 2) >= $minAllowed): ?>
                                <div class="quick-amount" onclick="setAmount(<?php echo floor($remaining / 2); ?>)">
                                    Half (<?php echo number_format(floor($remaining / 2)); ?> TSH)
                                </div>
                                <?php endif; ?>
                            </div>
                            <?php endif; ?>
                        </div>

                        <button type="submit" class="btn-pay" style="margin-top: 24px; margin-bottom: 20px;">
                            <i class="fas fa-shield-alt"></i> Confirm & Pay Now
                        </button>
                            
                        <!-- Premium Anti-Fraud Safety Alert -->
                        <div style="padding: 12px; background: rgba(16,185,129,0.06); border-radius: 12px; border: 1px solid rgba(16,185,129,0.12); display: flex; gap: 10px; align-items: flex-start;">
                            <i class="fas fa-shield-halved" style="color: #10B981; font-size: 16px; margin-top: 2px;"></i>
                            <div style="font-size: 11px; line-height: 1.5; color: #065F46; font-weight: 500;">
                                <strong>Anti-Fraud Shield Protection</strong><br>
                                To satisfy strict anti-money laundering (AML) and anti-fraud regulations, payments exceeding the remaining balance are dynamically blocked.
                            </div>
                        </div>
                    </div>

                    <!-- Right Column: Methods & Summary -->
                    <div class="payment-col payment-col-right">
                        <div class="form-section">
                            <label>Payment Method</label>
                            <div class="payment-methods">
                                <label class="method-option active">
                                    <input type="radio" name="payment_method" value="Selcom" checked>
                                    <div class="method-icon-wrap"><i class="fas fa-mobile-alt"></i></div>
                                    <div class="method-title" style="font-size:12px;">Mobile Money</div>
                                </label>
                                
                                <label class="method-option">
                                    <input type="radio" name="payment_method" value="Offline Cash">
                                    <div class="method-icon-wrap"><i class="fas fa-hand-holding-usd"></i></div>
                                    <div class="method-title" style="font-size:12px;">Offline Cash</div>
                                </label>
                            </div>

                            <div class="carriers-section" id="carriersSection" style="padding:12px; margin-bottom: 20px;">
                                <div class="carriers-grid" style="gap:10px;">
                                    <img src="<?php echo BASE_URL; ?>assets/carriersicon/mpesa.png" alt="M-Pesa" style="height:22px;">
                                    <img src="<?php echo BASE_URL; ?>assets/carriersicon/mixx.png" alt="Tigo" style="height:22px;">
                                    <img src="<?php echo BASE_URL; ?>assets/carriersicon/Halopesa.png" alt="HaloPesa" style="height:22px;">
                                    <img src="<?php echo BASE_URL; ?>assets/carriersicon/airtel.png" alt="Airtel" style="height:22px;">
                                </div>
                            </div>
                        </div>

                        <?php if ($plan): ?>
                        <div class="plan-info" style="margin-bottom: 0; padding: 16px; background: rgba(255,122,0,0.05); border-color: rgba(255,122,0,0.1);">
                            <h3 style="margin-bottom:8px;"><i class="fas fa-box"></i> Summary</h3>
                            <div class="product-name" style="font-size:16px; margin-bottom:8px;"><?php echo htmlspecialchars($plan['product_name']); ?></div>
                            <?php if (!empty($plan['discount_amount']) && (float)$plan['discount_amount'] > 0):
                                $origAmt = (isset($plan['original_amount']) && $plan['original_amount'] !== null)
                                    ? (float)$plan['original_amount']
                                    : ((float)$plan['total_amount'] + (float)$plan['discount_amount']);
                            ?>
                            <div class="amount-row" style="padding:6px 0; border-top:1px solid rgba(255,122,0,0.1); font-size:12px;">
                                <span class="label" style="font-size:11px;">Original</span>
                                <span style="color:#64748B; text-decoration:line-through; font-weight:600;"><?php echo number_format($origAmt); ?> <small>Tsh</small></span>
                            </div>
                            <div class="amount-row" style="padding:6px 0; border-top:1px solid rgba(255,122,0,0.08); font-size:12px;">
                                <span class="label" style="font-size:11px; color:#059669;">Discount</span>
                                <span style="color:#059669; font-weight:700;">−<?php echo number_format((float)$plan['discount_amount']); ?> <small>Tsh</small></span>
                            </div>
                            <div class="amount-row" style="padding:6px 0; border-top:1px solid rgba(255,122,0,0.08); font-size:12px;">
                                <span class="label" style="font-size:11px;">Agreed Total</span>
                                <span style="color:#0F172A; font-weight:700;"><?php echo number_format((float)$plan['total_amount']); ?> <small>Tsh</small></span>
                            </div>
                            <?php endif; ?>
                            <div class="amount-row" style="padding:8px 0; border-top:1px solid rgba(255,122,0,0.1);">
                                <span class="label" style="font-size:11px;">Balance</span>
                                <span class="value remaining" style="font-size:18px;"><?php echo number_format($remaining); ?> <small style="font-size:10px;">Tsh</small></span>
                            </div>
                        </div>
                        <?php endif; ?>
                    </div>
                </div>
            </form>
            <?php endif; ?>
        </div>
    </div>

    <script>
        const API_BASE = '<?php echo BASE_URL; ?>apis/gateway.php';
        const planId = <?php echo $planId; ?>;
        let activePollTimer = null;

        function escHtml(s) {
            return String(s ?? '').replace(/[&<>"']/g, m => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[m]));
        }
        
        function setAmount(amount) {
            $('#amount').val(amount).trigger('focus');
        }

        // Toggle payment method UI
        $('input[name="payment_method"]').on('change', function() {
            const isSelcom = $(this).val() === 'Selcom';
            $('#phoneSection').toggleClass('active', isSelcom);
            $('#carriersSection').toggle(isSelcom);
            $('.method-option').removeClass('active');
            $(this).closest('.method-option').addClass('active');
        });

        // Handle form submission
        $('#paymentForm').on('submit', function(e) {
            e.preventDefault();
            
            const method = $('input[name="payment_method"]:checked').val();
            const amount = $('#amount').val();
            const parsedAmount = parseFloat(amount);
            const phone = $('#phone').val().trim();
            const isSelcom = method === 'Selcom';
            
            if (!amount || isNaN(parsedAmount) || parsedAmount <= 0) {
                Swal.fire({
                    title: 'Enter Amount',
                    text: 'Please enter the amount you want to pay',
                    icon: 'warning',
                    confirmButtonColor: '#FF7A00'
                }).then(() => {
                    $('#amount').trigger('focus');
                });
                return;
            }

            const minAllowed = <?php echo (float)$minAllowed; ?>;
            if (minAllowed > 1 && parsedAmount < minAllowed) {
                Swal.fire({
                    title: 'Minimum Deposit Required',
                    text: 'The minimum initial deposit payment required is ' + Number(minAllowed).toLocaleString() + ' TSH.',
                    icon: 'warning',
                    confirmButtonColor: '#FF7A00'
                }).then(() => {
                    $('#amount').trigger('focus');
                });
                return;
            }

            const remaining = <?php echo (float)$remaining; ?>;
            if (parsedAmount > remaining) {
                Swal.fire({
                    title: 'Amount Exceeded',
                    text: 'The payment amount exceeds the remaining plan balance. The maximum allowed payment is ' + Number(remaining).toLocaleString() + ' TSH.',
                    icon: 'error',
                    confirmButtonColor: '#FF7A00'
                });
                return;
            }
            
            if (isSelcom && !phone) {
                Swal.fire('Error', 'Please enter your mobile money phone number', 'error');
                return;
            }
            
            const postData = {
                plan_id: planId,
                amount: amount,
                payment_method: method
            };
            if (isSelcom && phone) postData.phone = phone;
            
            // Show processing
            Swal.fire({
                title: isSelcom ? 'Sending to your phone...' : 'Recording payment...',
                html: '<i class="fas fa-spinner fa-spin" style="font-size:40px;color:#FF7A00;"></i><p style="margin-top:15px;">Please wait</p>',
                allowOutsideClick: false,
                showConfirmButton: false
            });
            
            $.post(API_BASE + '?module=installments&action=makePayment', postData, function(res) {
                if (res.success && isSelcom) {
                    showPaymentPending(phone, amount, res.order_id);
                } else if (res.success) {
                    Swal.fire({
                        icon: 'success',
                        title: 'Payment Recorded',
                        text: 'Payment recorded and awaiting admin verification.',
                        confirmButtonColor: '#10b981'
                    }).then(() => {
                        window.location.href = planId > 0 ? '../installments/' : './';
                    });
                } else {
                    Swal.fire('Error', res.message || 'Payment failed', 'error');
                }
            }, 'json').fail(function() {
                Swal.fire('Error', 'Network error. Please check your connection and try again.', 'error');
            });
        });

        function showPaymentPending(phone, amount, orderId) {
            let html = '<div style="text-align:left;">';
            html += '<p style="color:#b45309;font-size:15px;margin-bottom:15px;"><i class="fas fa-clock" style="margin-right:8px;"></i><strong>Waiting for Your Mobile Approval (Not Paid Yet)</strong></p>';
            
            html += '<div style="background:#fef3c7;border:1px solid #f59e0b;border-radius:12px;padding:18px;margin:15px 0;">';
            html += '<div style="display:flex;align-items:center;gap:12px;margin-bottom:10px;">';
            html += '<i class="fas fa-mobile-alt" style="color:#d97706;font-size:24px;"></i>';
            html += '<div><strong style="color:#92400e;">Check your phone!</strong><br>';
            html += '<span style="font-size:14px;color:#78350f;">Payment prompt sent to <strong>' + escHtml(phone) + '</strong></span></div>';
            html += '</div>';
            html += '<p style="margin:10px 0 0;font-size:14px;color:#78350f;">Enter your mobile money PIN on your phone to approve this payment.</p>';
            html += '</div>';
            
            html += '<div style="background:#f1f5f9;border:1px solid #cbd5e1;border-radius:12px;padding:15px;margin:15px 0;font-size:13px;color:#334155;">';
            html += '<i class="fas fa-shield-alt" style="color:#0f172a;margin-right:8px;"></i>';
            html += '<strong>Not Paid Yet:</strong> No money has been added to your plan balance. Your balance will update only after Selcom confirms your PIN payment.';
            html += '</div>';
            
            html += '<div style="text-align:center;margin-top:20px;padding:15px;background:#f8fafc;border-radius:10px;">';
            html += '<p style="font-size:13px;color:#64748b;margin:0;">Requested Amount: <strong style="color:#FF7A00;font-size:18px;">' + Number(amount).toLocaleString() + ' Tsh</strong></p>';
            html += '</div>';
            
            html += '</div>';
            
            Swal.fire({
                title: 'Approve on Your Phone (Not Paid Yet)',
                html: html,
                icon: 'warning',
                showConfirmButton: true,
                confirmButtonText: '<i class="fas fa-sync-alt"></i> Check Payment Status',
                showCancelButton: true,
                cancelButtonText: '<i class="fas fa-times"></i> Cancel Unpaid Attempt',
                confirmButtonColor: '#FF7A00',
                cancelButtonColor: '#64748b',
                allowOutsideClick: false,
                width: '500px'
            }).then((result) => {
                if (result.isConfirmed) {
                    checkPaymentStatus(orderId);
                } else {
                    cancelPendingAttempt(orderId);
                }
            });
            
            // Auto-poll for status
            if (orderId) {
                pollPaymentStatus(orderId, 0);
            }
        }

        function cancelPendingAttempt(orderId) {
            if (activePollTimer) {
                clearTimeout(activePollTimer);
                activePollTimer = null;
            }
            if (!orderId) {
                window.location.href = planId > 0 ? '../installments/' : './';
                return;
            }
            Swal.fire({
                title: 'Cancelling attempt...',
                html: '<i class="fas fa-spinner fa-spin" style="font-size:36px;color:#FF7A00;"></i>',
                allowOutsideClick: false,
                showConfirmButton: false
            });
            $.post(API_BASE + '?module=installments&action=cancelPendingPayment', {
                order_id: orderId
            }, function(r) {
                if (r && r.already_paid) {
                    Swal.fire({
                        icon: 'success',
                        title: 'Payment Already Confirmed!',
                        text: r.message || 'Your payment was confirmed by the mobile network and applied to your plan.',
                        confirmButtonColor: '#10b981'
                    }).then(() => {
                        window.location.href = planId > 0 ? '../installments/' : './';
                    });
                } else {
                    Swal.fire({
                        icon: 'info',
                        title: 'Payment Attempt Cancelled',
                        text: (r && r.message) || 'No money was added to your plan balance.',
                        confirmButtonColor: '#FF7A00'
                    }).then(() => {
                        window.location.href = planId > 0 ? '../installments/' : './';
                    });
                }
            }, 'json').fail(function() {
                window.location.href = planId > 0 ? '../installments/' : './';
            });
        }

        function pollPaymentStatus(orderId, attempts) {
            if (activePollTimer) {
                clearTimeout(activePollTimer);
                activePollTimer = null;
            }
            if (attempts > 12) return;
            
            activePollTimer = setTimeout(() => {
                $.post(API_BASE + '?module=installments&action=recheckPayment', {
                    plan_id: planId,
                    order_id: orderId
                }, function(r) {
                    if (r.success && r.payment_state && r.payment_state.is_success) {
                        let html = '<div style="text-align:left;">';
                        html += '<div style="background:#d1fae5;border:1px solid #10b981;border-radius:12px;padding:20px;margin:15px 0;text-align:center;">';
                        html += '<i class="fas fa-check-circle" style="font-size:48px;color:#10b981;margin-bottom:15px;"></i>';
                        html += '<h3 style="color:#059669;margin:10px 0;">Payment Confirmed!</h3>';
                        html += '<p style="font-size:15px;color:#065f46;">Your payment has been automatically verified and processed.</p>';
                        html += '</div>';
                        
                        html += '<div style="background:#fef3c7;border:1px solid #f59e0b;border-radius:12px;padding:15px;margin:15px 0;font-size:14px;">';
                        html += '<i class="fas fa-info-circle" style="color:#f59e0b;margin-right:8px;"></i>';
                        html += '<strong>No admin verification needed!</strong><br>';
                        html += 'Mobile money payments are verified instantly. Your plan balance has been updated.';
                        html += '</div>';
                        html += '</div>';
                        
                        Swal.fire({
                            title: 'Payment Successful',
                            html: html,
                            icon: 'success',
                            confirmButtonText: '<i class="fas fa-list"></i> View My Plans',
                            confirmButtonColor: '#10b981',
                            allowOutsideClick: false
                        }).then(() => {
                            window.location.href = planId > 0 ? '../installments/' : './';
                        });
                    } else if (r.success && r.payment_state && r.payment_state.is_failed) {
                        Swal.fire({
                            icon: 'error',
                            title: 'Payment Failed',
                            text: 'Your mobile money payment failed or was cancelled. No funds were recorded.',
                            confirmButtonColor: '#ef4444'
                        }).then(() => {
                            window.location.href = planId > 0 ? '../installments/' : './';
                        });
                    } else if (attempts < 12) {
                        pollPaymentStatus(orderId, attempts + 1);
                    }
                }, 'json');
            }, 5000);
        }

        function checkPaymentStatus(orderId) {
            if (activePollTimer) {
                clearTimeout(activePollTimer);
                activePollTimer = null;
            }
            Swal.fire({
                title: 'Checking...',
                html: '<i class="fas fa-spinner fa-spin" style="font-size:40px;color:#FF7A00;"></i>',
                allowOutsideClick: false,
                showConfirmButton: false
            });

            if (!orderId) {
                window.location.href = planId > 0 ? '../installments/' : './';
                return;
            }

            $.post(API_BASE + '?module=installments&action=recheckPayment', {
                plan_id: planId,
                order_id: orderId
            }, function(r) {
                if (r.success && r.payment_state && r.payment_state.is_success) {
                    Swal.fire({
                        icon: 'success',
                        title: 'Payment Confirmed!',
                        text: 'Your mobile payment has been verified and applied to your plan.',
                        confirmButtonText: 'View My Plans',
                        confirmButtonColor: '#10b981'
                    }).then(() => {
                        window.location.href = planId > 0 ? '../installments/' : './';
                    });
                } else if (r.success && r.payment_state && r.payment_state.is_failed) {
                    Swal.fire({
                        icon: 'error',
                        title: 'Payment Failed / Cancelled',
                        text: 'Your mobile money payment failed or was cancelled. 0 Tsh was added to your balance.',
                        confirmButtonColor: '#ef4444'
                    }).then(() => {
                        window.location.href = planId > 0 ? '../installments/' : './';
                    });
                } else {
                    Swal.fire({
                        icon: 'warning',
                        title: 'Payment Not Received Yet',
                        html: '<p>The mobile network has <strong>NOT</strong> confirmed payment yet.</p><p style="color:#64748b;font-size:13px;"><strong>0 Tsh</strong> has been added to your plan balance. Approve the PIN prompt on your phone, then click Check Again — or cancel this unpaid attempt.</p>',
                        showConfirmButton: true,
                        confirmButtonText: '<i class="fas fa-sync-alt"></i> Check Again',
                        showCancelButton: true,
                        cancelButtonText: '<i class="fas fa-times"></i> Cancel Unpaid Attempt',
                        confirmButtonColor: '#FF7A00',
                        cancelButtonColor: '#64748b',
                        allowOutsideClick: false
                    }).then((res) => {
                        if (res.isConfirmed) {
                            checkPaymentStatus(orderId);
                        } else {
                            cancelPendingAttempt(orderId);
                        }
                    });
                }
            }, 'json').fail(function() {
                Swal.fire({
                    icon: 'warning',
                    title: 'Status Check Unavailable',
                    text: 'Could not reach payment server right now. 0 Tsh has been added until verified.',
                    confirmButtonColor: '#FF7A00'
                }).then(() => {
                    window.location.href = planId > 0 ? '../installments/' : './';
                });
            });
        }
    </script>
</body>
</html>
