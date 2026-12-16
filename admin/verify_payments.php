<?php
/**
 * Admin Payment Verification Page
 * Allows manual verification of pending Selcom payments
 */

require_once __DIR__ . '/../core/config.php';

use Core\Middleware\AuthMiddleware;

// Require authentication & payments.verify permission
AuthMiddleware::requireAuth();
AuthMiddleware::requirePermission('payments.verify');
$user = $_SESSION;

$db = \Core\Database::getInstance();
$conn = $db->getConnection();

// Get count of pending/failed/awaiting_verification payments across all methods
$stmt = $conn->prepare("SELECT COUNT(*) as count FROM installment_plan_payments WHERE payment_status IN ('pending', 'failed', 'awaiting_verification')");
$stmt->execute();
$pendingCount = (int)($stmt->get_result()->fetch_assoc()['count'] ?? 0);
$stmt->close();

// Get recent webhook logs from database
$webhookLogs = [];
$wlRes = $conn->query("SELECT id, selcom_order_id, status, http_response_code, ip_address, raw_payload, created_at FROM webhook_logs ORDER BY created_at DESC LIMIT 10");
if ($wlRes) {
    $webhookLogs = $wlRes->fetch_all(MYSQLI_ASSOC);
    $wlRes->free();
}

$current_page = 'verify_payments';
$page_title = 'Verify Payments';
$base_url = BASE_URL;

// Capture content for admin layout
ob_start();
?>

<!-- Mobile-First Styles -->
<style>
    :root {
        --verify-primary: #FF7A00;
        --verify-success: #10b981;
        --verify-danger: #ef4444;
        --verify-warning: #f59e0b;
        --verify-bg: #f8fafc;
        --verify-card-bg: #ffffff;
        --verify-border: #e2e8f0;
        --verify-text: #1e293b;
        --verify-text-muted: #64748b;
    }

    .verify-header {
        display: flex;
        align-items: center;
        gap: 12px;
        margin-bottom: 20px;
    }

    .verify-header__icon {
        width: 48px;
        height: 48px;
        background: linear-gradient(135deg, var(--verify-primary), #FF9500);
        border-radius: 12px;
        display: flex;
        align-items: center;
        justify-content: center;
        color: white;
        font-size: 22px;
    }

    .verify-header__title {
        flex: 1;
    }

    .verify-header__title h2 {
        font-size: 20px;
        font-weight: 800;
        margin: 0;
        color: var(--verify-text);
    }

    .verify-header__title p {
        font-size: 13px;
        color: var(--verify-text-muted);
        margin: 4px 0 0 0;
    }

    .verify-card {
        background: var(--verify-card-bg);
        border-radius: 16px;
        padding: 20px;
        box-shadow: 0 1px 3px rgba(0,0,0,0.08);
        border: 1px solid var(--verify-border);
        margin-bottom: 20px;
    }

    .verify-card__header {
        display: flex;
        align-items: center;
        gap: 12px;
        margin-bottom: 16px;
        padding-bottom: 16px;
        border-bottom: 1px solid var(--verify-border);
    }

    .verify-card__icon {
        width: 40px;
        height: 40px;
        border-radius: 10px;
        display: flex;
        align-items: center;
        justify-content: center;
        font-size: 18px;
    }

    .verify-card__icon--info {
        background: #dbeafe;
        color: #1e40af;
    }

    .verify-card__icon--warning {
        background: #fef3c7;
        color: #b45309;
    }

    .verify-card__icon--logs {
        background: #f3f4f6;
        color: #4b5563;
    }

    .verify-card__title {
        font-size: 16px;
        font-weight: 700;
        color: var(--verify-text);
        margin: 0;
    }

    .verify-card__badge {
        margin-left: auto;
        font-size: 12px;
        font-weight: 700;
        padding: 4px 12px;
        border-radius: 20px;
        background: var(--verify-warning);
        color: white;
    }

    .verify-info-grid {
        display: grid;
        gap: 12px;
    }

    .verify-info-item {
        display: flex;
        flex-direction: column;
        gap: 4px;
    }

    .verify-info-item__label {
        font-size: 12px;
        font-weight: 600;
        color: var(--verify-text-muted);
        text-transform: uppercase;
    }

    .verify-info-item__value {
        font-size: 14px;
        color: var(--verify-text);
        font-family: monospace;
        background: #f1f5f9;
        padding: 8px 12px;
        border-radius: 8px;
        word-break: break-all;
    }

    .verify-btn {
        display: inline-flex;
        align-items: center;
        gap: 8px;
        padding: 12px 20px;
        border-radius: 12px;
        font-size: 14px;
        font-weight: 700;
        border: none;
        cursor: pointer;
        transition: all 0.2s;
    }

    .verify-btn--primary {
        background: linear-gradient(135deg, var(--verify-primary), #FF9500);
        color: white;
        box-shadow: 0 4px 12px rgba(255,122,0,0.3);
    }

    .verify-btn--primary:active {
        transform: scale(0.98);
    }

    .verify-table-wrap {
        overflow-x: auto;
        margin: 0 -20px;
        padding: 0 20px;
    }

    .verify-table {
        width: 100%;
        border-collapse: collapse;
        font-size: 13px;
    }

    .verify-table th {
        text-align: left;
        padding: 12px;
        font-weight: 700;
        color: var(--verify-text-muted);
        font-size: 11px;
        text-transform: uppercase;
        background: #f8fafc;
        white-space: nowrap;
    }

    .verify-table td {
        padding: 16px 12px;
        border-top: 1px solid var(--verify-border);
        vertical-align: middle;
    }

    .verify-table tr:hover {
        background: #f8fafc;
    }

    .verify-member {
        display: flex;
        flex-direction: column;
    }

    .verify-member__name {
        font-weight: 700;
        color: var(--verify-text);
    }

    .verify-member__plan {
        font-size: 12px;
        color: var(--verify-text-muted);
    }

    .verify-amount {
        font-weight: 800;
        color: var(--verify-primary);
        font-size: 15px;
    }

    .verify-badge {
        display: inline-flex;
        align-items: center;
        gap: 6px;
        padding: 4px 10px;
        border-radius: 20px;
        font-size: 11px;
        font-weight: 700;
    }

    .verify-badge--pending {
        background: #fef3c7;
        color: #b45309;
    }

    .verify-badge--failed {
        background: #fee2e2;
        color: #dc2626;
    }

    .verify-badge--success {
        background: #d1fae5;
        color: #059669;
    }

    .verify-actions {
        display: flex;
        gap: 8px;
    }

    .verify-btn--sm {
        padding: 8px 12px;
        font-size: 12px;
    }

    .verify-btn--check {
        background: #dbeafe;
        color: #1e40af;
    }

    .verify-btn--verify {
        background: linear-gradient(135deg, var(--verify-success), #059669);
        color: white;
    }

    .verify-logs {
        background: #1e293b;
        color: #e2e8f0;
        padding: 16px;
        border-radius: 12px;
        font-family: monospace;
        font-size: 11px;
        max-height: 300px;
        overflow: auto;
        white-space: pre-wrap;
        word-break: break-all;
    }

    .verify-empty {
        text-align: center;
        padding: 40px 20px;
        color: var(--verify-text-muted);
    }

    .verify-empty i {
        font-size: 40px;
        margin-bottom: 12px;
        opacity: 0.5;
    }

    @media (min-width: 768px) {
        .verify-info-grid {
            grid-template-columns: repeat(2, 1fr);
        }

        .verify-table th,
        .verify-table td {
            padding: 16px;
        }
    }
</style>

<div class="verify-header">
    <div class="verify-header__icon">
        <i class="fas fa-check-circle"></i>
    </div>
    <div class="verify-header__title">
        <h2>Verify Payments</h2>
        <p>Manually verify Selcom payments when webhook fails</p>
    </div>
</div>

<!-- Webhook Info Card -->
<div class="verify-card">
    <div class="verify-card__header">
        <div class="verify-card__icon verify-card__icon--info">
            <i class="fas fa-info-circle"></i>
        </div>
        <h3 class="verify-card__title">Webhook Configuration</h3>
    </div>
    <div class="verify-info-grid">
        <div class="verify-info-item">
            <span class="verify-info-item__label">Webhook URL</span>
            <code class="verify-info-item__value"><?php echo htmlspecialchars($base_url . 'webhook/selcom.php', ENT_QUOTES, 'UTF-8'); ?></code>
        </div>
        <div class="verify-info-item">
            <span class="verify-info-item__label">Transaction Monitor</span>
            <code class="verify-info-item__value"><?php echo htmlspecialchars($base_url . 'admin/transactions.php', ENT_QUOTES, 'UTF-8'); ?></code>
        </div>
    </div>
    <p style="margin: 12px 0 0 0; font-size: 12px; color: var(--verify-text-muted);">
        <i class="fas fa-lightbulb"></i> Add webhook URL to Selcom dashboard for auto-verification
    </p>
</div>

<!-- Pending Payments Card -->
<div class="verify-card">
    <div class="verify-card__header">
        <div class="verify-card__icon verify-card__icon--warning">
            <i class="fas fa-clock"></i>
        </div>
        <h3 class="verify-card__title">Pending Payments</h3>
        <span class="verify-card__badge" id="pendingCount"><?php echo $pendingCount; ?></span>
    </div>

    <div style="display: flex; gap: 12px; margin-bottom: 16px; flex-wrap: wrap;">
        <button class="verify-btn verify-btn--primary" onclick="loadPending()">
            <i class="fas fa-sync"></i> Refresh
        </button>
        <button class="verify-btn verify-btn--primary" onclick="openAddPaymentModal()" style="background: linear-gradient(135deg, #3b82f6, #2563eb);">
            <i class="fas fa-plus"></i> Add Payment
        </button>
    </div>

    <div class="verify-table-wrap">
        <table class="verify-table" id="pendingTable">
            <thead>
                <tr>
                    <th>ID</th>
                    <th>Member</th>
                    <th>Amount</th>
                    <th>Status</th>
                    <th>Reference</th>
                    <th>Actions</th>
                </tr>
            </thead>
            <tbody id="pendingBody">
                <tr>
                    <td colspan="6">
                        <div class="verify-empty">
                            <i class="fas fa-spinner fa-spin"></i>
                            <p>Loading payments...</p>
                        </div>
                    </td>
                </tr>
            </tbody>
        </table>
    </div>
</div>

<!-- Webhook Logs Card -->
<div class="verify-card">
    <div class="verify-card__header">
        <div class="verify-card__icon verify-card__icon--logs">
            <i class="fas fa-bug"></i>
        </div>
        <h3 class="verify-card__title">Recent Webhook Logs</h3>
    </div>
    <?php if (empty($webhookLogs)): ?>
        <div class="verify-empty">
            <i class="fas fa-file-alt"></i>
            <p>No webhook logs found</p>
        </div>
    <?php else: ?>
        <div class="verify-logs">
<?php foreach ($webhookLogs as $log):
    $ts = htmlspecialchars((string)($log['created_at'] ?? '?'), ENT_QUOTES, 'UTF-8');
    $ip = htmlspecialchars((string)($log['ip_address'] ?? '?'), ENT_QUOTES, 'UTF-8');
    $orderId = htmlspecialchars((string)($log['selcom_order_id'] ?? 'N/A'), ENT_QUOTES, 'UTF-8');
    $st = htmlspecialchars((string)($log['status'] ?? '?'), ENT_QUOTES, 'UTF-8');
    $code = htmlspecialchars((string)($log['http_response_code'] ?? '-'), ENT_QUOTES, 'UTF-8');
    $payload = htmlspecialchars(substr((string)($log['raw_payload'] ?? ''), 0, 300), ENT_QUOTES, 'UTF-8');
    echo "[{$ts}] {$ip} | HTTP {$code} | {$st}\n";
    echo "Order ID: {$orderId}\n";
    if ($payload !== '') {
        echo "Payload: {$payload}\n";
    }
    echo str_repeat("-", 50) . "\n";
endforeach; ?>
        </div>
    <?php endif; ?>
</div>

<script>
const VERIFY_API_URL = <?php echo json_encode($base_url . 'apis/verify_payment.php'); ?>;
const CURRENT_ADMIN_NAME = <?php echo json_encode((string)($user['username'] ?? 'admin')); ?>;

function escapeHtml(val) {
    return String(val ?? '')
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;')
        .replace(/'/g, '&#39;');
}

function getCsrfToken() {
    return $('meta[name="csrf-token"]').attr('content') || '';
}

function loadPending() {
    $('#pendingBody').html(`
        <tr><td colspan="6">
            <div class="verify-empty">
                <i class="fas fa-spinner fa-spin"></i>
                <p>Loading payments...</p>
            </div>
        </td></tr>
    `);

    $.post(VERIFY_API_URL, {
        action: 'getPending',
        csrf_token: getCsrfToken()
    }, function(response) {
        // Update badge count
        $('#pendingCount').text(response.payments ? response.payments.length : '0');

        if (response.success && response.payments.length > 0) {
            let html = '';
            response.payments.forEach(p => {
                let badgeClass = 'verify-badge--pending';
                if (p.status === 'failed') badgeClass = 'verify-badge--failed';
                if (p.status === 'awaiting_verification') badgeClass = 'verify-badge--success';

                const memberSafe = escapeHtml(p.member || 'Unknown');
                const planSafe = escapeHtml(p.plan_name || '');
                const statusSafe = escapeHtml(p.status || '');
                const refDisplay = escapeHtml(p.reference || p.transaction_id || 'N/A');
                const refRaw = escapeHtml(p.reference || '');
                const amtNum = parseFloat(p.amount) || 0;
                const pid = parseInt(p.id, 10) || 0;

                html += `<tr>
                    <td>#${pid}</td>
                    <td>
                        <div class="verify-member">
                            <span class="verify-member__name">${memberSafe}</span>
                            <span class="verify-member__plan">${planSafe}</span>
                        </div>
                    </td>
                    <td><span class="verify-amount">${amtNum.toLocaleString()} Tsh</span></td>
                    <td><span class="verify-badge ${badgeClass}">${statusSafe}</span></td>
                    <td><code style="font-size:11px; background:#f1f5f9; padding:2px 6px; border-radius:4px;">${refDisplay}</code></td>
                    <td>
                        <div class="verify-actions">
                            <button type="button" class="verify-btn verify-btn--sm verify-btn--check js-check-status" data-id="${pid}" title="Check Selcom">
                                <i class="fas fa-search"></i>
                            </button>
                            <button type="button" class="verify-btn verify-btn--sm verify-btn--verify js-verify-payment" data-id="${pid}" data-reference="${refRaw}" title="Verify">
                                <i class="fas fa-check"></i>
                            </button>
                            <button type="button" class="verify-btn verify-btn--sm js-edit-payment" data-id="${pid}" data-plan-id="${escapeHtml(p.plan_id || '')}" data-amount="${amtNum}" data-reference="${refRaw}" data-status="${statusSafe}" title="Edit" style="background: #fbbf24; color: #92400e;">
                                <i class="fas fa-edit"></i>
                            </button>
                            <button type="button" class="verify-btn verify-btn--sm js-delete-payment" data-id="${pid}" data-member="${escapeHtml(p.member || 'Customer')}" title="Delete" style="background: #fee2e2; color: #dc2626;">
                                <i class="fas fa-trash"></i>
                            </button>
                        </div>
                    </td>
                </tr>`;
            });
            $('#pendingBody').html(html);
        } else {
            $('#pendingBody').html(`
                <tr><td colspan="6">
                    <div class="verify-empty">
                        <i class="fas fa-check-circle"></i>
                        <p>No pending payments found</p>
                    </div>
                </td></tr>
            `);
        }
    }, 'json').fail(function() {
        $('#pendingBody').html(`
            <tr><td colspan="6">
                <div class="verify-empty">
                    <i class="fas fa-exclamation-circle"></i>
                    <p>Error loading payments</p>
                </div>
            </td></tr>
        `);
    });
}

function verifyPayment(id, reference) {
    Swal.fire({
        title: 'Verify Payment #' + id,
        input: 'text',
        inputLabel: 'Reference Number (optional)',
        inputValue: reference,
        inputPlaceholder: 'Enter Selcom reference',
        showCancelButton: true,
        confirmButtonText: 'Verify',
        confirmButtonColor: '#10b981',
        showLoaderOnConfirm: true,
        preConfirm: (ref) => {
            return $.post(VERIFY_API_URL, {
                action: 'verifyPayment',
                payment_id: id,
                reference: ref,
                notes: 'Verified by ' + CURRENT_ADMIN_NAME,
                csrf_token: getCsrfToken()
            }).then(response => {
                if (!response.success) {
                    throw new Error(response.message);
                }
                return response;
            }).catch(error => {
                Swal.showValidationMessage(error.message || 'Failed');
            });
        }
    }).then((result) => {
        if (result.isConfirmed) {
            Swal.fire({ icon: 'success', title: 'Verified!', timer: 1500, showConfirmButton: false });
            loadPending();
        }
    });
}

function checkStatus(id) {
    Swal.fire({
        title: 'Checking Selcom...',
        allowOutsideClick: false,
        didOpen: () => {
            Swal.showLoading();
            $.post(VERIFY_API_URL, {
                action: 'checkStatus',
                payment_id: id,
                csrf_token: getCsrfToken()
            }, function(response) {
                if (response.success) {
                    Swal.fire({
                        title: 'Selcom Status',
                        html: `<pre style="text-align:left; font-size:12px;">${escapeHtml(JSON.stringify(response.selcom_status, null, 2))}</pre>`,
                        width: 500
                    });
                    if (response.selcom_status && response.selcom_status.auto_updated) {
                        loadPending();
                    }
                } else {
                    Swal.fire('Error', response.message, 'error');
                }
            }, 'json').fail(function() {
                Swal.fire('Error', 'Failed to check', 'error');
            });
        }
    });
}

// CREATE: Open modal to add new payment
function openAddPaymentModal() {
    Swal.fire({
        title: 'Add Manual Payment',
        html: `
            <div style="text-align: left;">
                <div style="margin-bottom: 12px;">
                    <label style="display: block; font-size: 12px; font-weight: 600; margin-bottom: 4px;">Plan ID</label>
                    <input type="number" id="swal-plan-id" class="swal2-input" placeholder="Enter installment plan ID" style="margin: 0;">
                </div>
                <div style="margin-bottom: 12px;">
                    <label style="display: block; font-size: 12px; font-weight: 600; margin-bottom: 4px;">Amount (Tsh)</label>
                    <input type="number" id="swal-amount" class="swal2-input" placeholder="Enter amount" style="margin: 0;">
                </div>
                <div style="margin-bottom: 12px;">
                    <label style="display: block; font-size: 12px; font-weight: 600; margin-bottom: 4px;">Reference (optional)</label>
                    <input type="text" id="swal-reference" class="swal2-input" placeholder="Transaction reference" style="margin: 0;">
                </div>
                <div style="margin-bottom: 12px;">
                    <label style="display: block; font-size: 12px; font-weight: 600; margin-bottom: 4px;">Notes</label>
                    <textarea id="swal-notes" class="swal2-textarea" placeholder="Optional notes" style="margin: 0; min-height: 60px;"></textarea>
                </div>
                <label style="display: flex; align-items: center; gap: 8px; font-size: 13px;">
                    <input type="checkbox" id="swal-mark-paid" style="width: auto;">
                    <span>Mark as paid immediately</span>
                </label>
            </div>
        `,
        showCancelButton: true,
        confirmButtonText: 'Add Payment',
        confirmButtonColor: '#3b82f6',
        preConfirm: () => {
            const planId = document.getElementById('swal-plan-id').value;
            const amount = document.getElementById('swal-amount').value;
            const reference = document.getElementById('swal-reference').value;
            const notes = document.getElementById('swal-notes').value;
            const markAsPaid = document.getElementById('swal-mark-paid').checked ? '1' : '0';

            if (!planId || !amount) {
                Swal.showValidationMessage('Plan ID and Amount are required');
                return false;
            }

            return { planId, amount, reference, notes, markAsPaid };
        }
    }).then((result) => {
        if (result.isConfirmed) {
            const data = result.value;
            $.post(VERIFY_API_URL, {
                action: 'addPayment',
                plan_id: data.planId,
                amount: data.amount,
                reference: data.reference,
                notes: data.notes,
                mark_as_paid: data.markAsPaid,
                csrf_token: getCsrfToken()
            }, function(response) {
                if (response.success) {
                    Swal.fire({ icon: 'success', title: 'Added!', text: response.message, timer: 2000, showConfirmButton: false });
                    loadPending();
                } else {
                    Swal.fire({ icon: 'error', title: 'Error', text: response.message });
                }
            }, 'json').fail(function() {
                Swal.fire({ icon: 'error', title: 'Error', text: 'Failed to add payment' });
            });
        }
    });
}

// UPDATE: Edit payment
function editPayment(id, planId, amount, reference, status) {
    Swal.fire({
        title: 'Edit Payment #' + id,
        html: `
            <div style="text-align: left;">
                <div style="margin-bottom: 12px;">
                    <label style="display: block; font-size: 12px; font-weight: 600; margin-bottom: 4px;">Amount (Tsh)</label>
                    <input type="number" step="0.01" id="swal-edit-amount" class="swal2-input" value="${escapeHtml(amount)}" style="margin: 0;">
                </div>
                <div style="margin-bottom: 12px;">
                    <label style="display: block; font-size: 12px; font-weight: 600; margin-bottom: 4px;">Reference</label>
                    <input type="text" id="swal-edit-reference" class="swal2-input" value="${escapeHtml(reference || '')}" style="margin: 0;">
                </div>
                <div style="margin-bottom: 12px;">
                    <label style="display: block; font-size: 12px; font-weight: 600; margin-bottom: 4px;">Status</label>
                    <select id="swal-edit-status" class="swal2-select" style="width: 100%; padding: 10px; border-radius: 8px; border: 1px solid #d1d5db;">
                        <option value="pending" ${status === 'pending' ? 'selected' : ''}>Pending</option>
                        <option value="awaiting_verification" ${status === 'awaiting_verification' ? 'selected' : ''}>Awaiting Verification</option>
                        <option value="failed" ${status === 'failed' ? 'selected' : ''}>Failed</option>
                        <option value="paid" ${status === 'paid' ? 'selected' : ''}>Paid</option>
                    </select>
                </div>
                <div style="margin-bottom: 12px;">
                    <label style="display: block; font-size: 12px; font-weight: 600; margin-bottom: 4px;">Edit Notes</label>
                    <textarea id="swal-edit-notes" class="swal2-textarea" placeholder="Reason for edit" style="margin: 0; min-height: 60px;"></textarea>
                </div>
            </div>
        `,
        showCancelButton: true,
        confirmButtonText: 'Save Changes',
        confirmButtonColor: '#fbbf24',
        preConfirm: () => {
            return {
                amount: document.getElementById('swal-edit-amount').value,
                reference: document.getElementById('swal-edit-reference').value,
                status: document.getElementById('swal-edit-status').value,
                notes: document.getElementById('swal-edit-notes').value
            };
        }
    }).then((result) => {
        if (result.isConfirmed) {
            const data = result.value;
            $.post(VERIFY_API_URL, {
                action: 'editPayment',
                payment_id: id,
                amount: data.amount,
                reference: data.reference,
                status: data.status,
                notes: data.notes,
                csrf_token: getCsrfToken()
            }, function(response) {
                if (response.success) {
                    Swal.fire({ icon: 'success', title: 'Updated!', timer: 1500, showConfirmButton: false });
                    loadPending();
                } else {
                    Swal.fire({ icon: 'error', title: 'Error', text: response.message });
                }
            }, 'json').fail(function() {
                Swal.fire({ icon: 'error', title: 'Error', text: 'Failed to update payment' });
            });
        }
    });
}

// DELETE: Remove payment
function deletePayment(id, memberName) {
    Swal.fire({
        title: 'Delete Payment?',
        html: `Are you sure you want to delete payment <strong>#${id}</strong> for <strong>${escapeHtml(memberName)}</strong>?<br><br>This action cannot be undone.`,
        icon: 'warning',
        showCancelButton: true,
        confirmButtonText: 'Yes, Delete',
        confirmButtonColor: '#dc2626',
        cancelButtonText: 'Cancel',
        input: 'text',
        inputLabel: 'Reason for deletion (optional)',
        inputPlaceholder: 'Enter reason...'
    }).then((result) => {
        if (result.isConfirmed) {
            const reason = result.value || 'Deleted by admin';

            // First attempt - may require confirmation for paid payments
            $.post(VERIFY_API_URL, {
                action: 'deletePayment',
                payment_id: id,
                reason: reason,
                csrf_token: getCsrfToken()
            }, function(response) {
                if (response.success) {
                    Swal.fire({ icon: 'success', title: 'Deleted!', timer: 1500, showConfirmButton: false });
                    loadPending();
                } else if (response.requires_confirmation) {
                    // Paid payment - require extra confirmation
                    Swal.fire({
                        title: 'Warning: Paid Payment',
                        text: 'This payment is marked as paid. Are you absolutely sure?',
                        icon: 'error',
                        showCancelButton: true,
                        confirmButtonText: 'Force Delete',
                        confirmButtonColor: '#991b1b',
                        cancelButtonText: 'Cancel'
                    }).then((confirmResult) => {
                        if (confirmResult.isConfirmed) {
                            $.post(VERIFY_API_URL, {
                                action: 'deletePayment',
                                payment_id: id,
                                reason: reason,
                                confirm_paid_delete: 1,
                                csrf_token: getCsrfToken()
                            }, function(finalResponse) {
                                if (finalResponse.success) {
                                    Swal.fire({ icon: 'success', title: 'Deleted!', timer: 1500, showConfirmButton: false });
                                    loadPending();
                                } else {
                                    Swal.fire({ icon: 'error', title: 'Error', text: finalResponse.message });
                                }
                            }, 'json');
                        }
                    });
                } else {
                    Swal.fire({ icon: 'error', title: 'Error', text: response.message });
                }
            }, 'json').fail(function() {
                Swal.fire({ icon: 'error', title: 'Error', text: 'Failed to delete payment' });
            });
        }
    });
}

$(function() {
    $('#pendingBody')
        .on('click', '.js-check-status', function() { checkStatus(Number($(this).data('id'))); })
        .on('click', '.js-verify-payment', function() { verifyPayment(Number($(this).data('id')), String($(this).data('reference') || '')); })
        .on('click', '.js-edit-payment', function() {
            const $b = $(this);
            editPayment(Number($b.data('id')), String($b.data('plan-id') || ''), Number($b.data('amount') || 0), String($b.data('reference') || ''), String($b.data('status') || ''));
        })
        .on('click', '.js-delete-payment', function() { deletePayment(Number($(this).data('id')), String($(this).data('member') || 'Customer')); });
    loadPending();
});
</script>

<?php
$content = ob_get_clean();
include __DIR__ . '/../core/layouts/admin.php';
?>
