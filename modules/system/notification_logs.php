<?php
/**
 * Developed by Renatus Bernard
 * Website: https://wolinet.com
 */

require_once '../../core/config.php';

// Admin only
use Core\Middleware\AuthMiddleware;

AuthMiddleware::requireAuth();
AuthMiddleware::requirePermission('manage_settings');
$username = $_SESSION['username'];
$user_id = $_SESSION['user_id'];
$full_name = isset($_SESSION['full_name']) ? $_SESSION['full_name'] : $username;
$current_page = 'notification_logs';

// Handle AJAX requests
if (isset($_GET['action'])) {
    header('Content-Type: application/json');

    try {
        switch ($_GET['action']) {

            case 'getLogs':
                $conn = getDBConnection();
                $stmt = $conn->prepare("
                    SELECT nl.log_id, nl.installment_sl, nl.recipient_email, nl.recipient_type,
                        nl.recipient_name, nl.notification_type, nl.days_before_expiry,
                        nl.subject, nl.body_preview, nl.status, nl.error_message,
                        nl.sent_at, nl.triggered_by, nl.triggered_by_user,
                        CONCAT('PLAN-', p.plan_id) AS invoice_no, cu.full_name AS member_name,
                        u.username AS triggered_by_username
                    FROM notification_logs nl
                    LEFT JOIN installment_plans p ON nl.installment_sl = p.plan_id
                    LEFT JOIN users cu ON p.user_id = cu.user_id
                    LEFT JOIN users u ON nl.triggered_by_user = u.user_id
                    ORDER BY nl.sent_at DESC
                    LIMIT 5000
                ");
                $stmt->execute();
                $result = $stmt->get_result();

                $logs = [];
                while ($row = $result->fetch_assoc()) {
                    $logs[] = [
                        'log_id' => (int)$row['log_id'],
                        'installment_sl' => $row['installment_sl'],
                        'recipient_email' => $row['recipient_email'],
                        'recipient_type' => $row['recipient_type'],
                        'recipient_name' => $row['recipient_name'],
                        'notification_type' => $row['notification_type'],
                        'days_before_expiry' => $row['days_before_expiry'] !== null ? (int)$row['days_before_expiry'] : null,
                        'subject' => $row['subject'],
                        'body_preview' => $row['body_preview'],
                        'status' => $row['status'],
                        'error_message' => $row['error_message'],
                        'sent_at' => $row['sent_at'] ? date('M d, Y H:i', strtotime($row['sent_at'])) : '',
                        'triggered_by' => $row['triggered_by'],
                        'triggered_by_user' => $row['triggered_by_user'],
                        'triggered_by_username' => $row['triggered_by_username'],
                        'invoice_no' => $row['invoice_no'],
                        'member_name' => $row['member_name']
                    ];
                }

                $stmt->close();
                echo json_encode(['success' => true, 'data' => $logs]);
                exit();

            case 'resendNotification':
                if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
                    http_response_code(405);
                    echo json_encode(['success' => false, 'message' => 'Invalid request method']);
                    exit();
                }
                \Core\Helpers\SecurityHelper::requireValidCSRF();

                // Admin only (already checked above, but double-check)
                if (!hasPermission('manage_settings')) {
                    echo json_encode(['success' => false, 'message' => 'Unauthorized']);
                    exit();
                }

                $log_id = isset($_POST['log_id']) ? intval($_POST['log_id']) : 0;

                if ($log_id <= 0) {
                    echo json_encode(['success' => false, 'message' => 'Invalid log ID']);
                    exit();
                }

                $conn = getDBConnection();

                // Fetch original log entry
                $stmt = $conn->prepare("
                    SELECT nl.*, CONCAT('PLAN-', p.plan_id) AS invoice_no, cu.full_name AS member_name, p.end_date AS expiry_date
                    FROM notification_logs nl
                    LEFT JOIN installment_plans p ON nl.installment_sl = p.plan_id
                    LEFT JOIN users cu ON p.user_id = cu.user_id
                    WHERE nl.log_id = ?
                ");
                $stmt->bind_param("i", $log_id);
                $stmt->execute();
                $result = $stmt->get_result();

                if ($result->num_rows === 0) {
                    $stmt->close();
                    echo json_encode(['success' => false, 'message' => 'Log entry not found']);
                    exit();
                }

                $log = $result->fetch_assoc();
                $stmt->close();

                if (empty($log['recipient_email'])) {
                    echo json_encode(['success' => false, 'message' => 'No recipient email found']);
                    exit();
                }

                // Build resend email
                $resendSubject = "[Resend] " . $log['subject'];
                $resendBody = "<div style='font-family:Arial,sans-serif;max-width:600px;margin:0 auto;'>";
                $resendBody .= "<h2 style='color:#111111;'>Notification Resend</h2>";
                $resendBody .= "<p>This is a resend of a previous notification.</p>";
                $resendBody .= "<hr style='border:1px solid #eee;'>";
                if (!empty($log['member_name'])) {
                    $resendBody .= "<p><strong>Member:</strong> " . htmlspecialchars($log['member_name']) . "</p>";
                }
                if (!empty($log['invoice_no'])) {
                    $resendBody .= "<p><strong>Invoice:</strong> " . htmlspecialchars($log['invoice_no']) . "</p>";
                }
                if (!empty($log['body_preview'])) {
                    $resendBody .= "<div style='padding:15px;background:#f8f9fa;border-radius:6px;margin:10px 0;'>";
                    $resendBody .= nl2br(htmlspecialchars($log['body_preview']));
                    $resendBody .= "</div>";
                }
                $resendBody .= "<p style='color:#666;font-size:12px;margin-top:20px;'>This email was resent by an administrator.</p>";
                $resendBody .= "</div>";

                // Send email
                $emailResult = sendEmail($log['recipient_email'], $resendSubject, $resendBody);

                $newStatus = $emailResult['success'] ? 'Sent' : 'Failed';
                $errorMsg = $emailResult['success'] ? null : $emailResult['message'];

                // Create NEW log entry (don't mutate original)
                logNotification(
                    $log['installment_sl'],
                    $log['recipient_email'],
                    $log['recipient_type'],
                    $log['recipient_name'],
                    $log['notification_type'],
                    $log['days_before_expiry'],
                    $resendSubject,
                    $log['body_preview'],
                    $newStatus,
                    $errorMsg,
                    'manual',
                    $user_id
                );

                // Log activity
                logActivity($user_id, $username, 'Notification Resent', "Resent notification log #$log_id to " . $log['recipient_email']);

                if ($emailResult['success']) {
                    echo json_encode(['success' => true, 'message' => 'Notification resent successfully']);
                }
                else {
                    echo json_encode(['success' => false, 'message' => 'Failed to resend: ' . $emailResult['message']]);
                }
                exit();

            default:
                echo json_encode(['success' => false, 'message' => 'Invalid action']);
                exit();
        }
    }
    catch (Exception $e) {
        echo json_encode(\Core\Helpers\ErrorHelper::logAndRespond($e, 'Notification Logs'));
        exit();
    }
}

// If we reach here, render the HTML page
?>
<!--
  Developed by Renatus Bernard
  Website: https://wolinet.com
-->
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0, user-scalable=no">
    <meta name="apple-mobile-web-app-capable" content="yes">
    <meta name="mobile-web-app-capable" content="yes">
    <meta name="csrf-token" content="<?php echo htmlspecialchars(generateCSRFToken(), ENT_QUOTES, 'UTF-8'); ?>">
    <title>Notification Logs - Dashboard System</title>

    <!-- CDN Dependencies -->
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css">

    <link rel="stylesheet" href="<?php echo BASE_URL; ?>assets/css/main.css?v=7.0">
    <style>
        /* Status badges */
        .notif-sent { background:#FFE8D1; color:#7A3B00; padding:3px 10px; border-radius:12px; font-size:12px; font-weight:600; display:inline-block; }
        .notif-failed { background:#FFE8D1; color:#7A3B00; padding:3px 10px; border-radius:12px; font-size:12px; font-weight:600; display:inline-block; }
        .notif-pending { background:#FFF1E0; color:#7A3B00; padding:3px 10px; border-radius:12px; font-size:12px; font-weight:600; display:inline-block; }
        .notif-bounced { background:#ffe0b2; color:#e65100; padding:3px 10px; border-radius:12px; font-size:12px; font-weight:600; display:inline-block; }

        /* Recipient type badges */
        .rtype-admin { background:#e3f2fd; color:#1565c0; padding:3px 10px; border-radius:12px; font-size:12px; font-weight:600; display:inline-block; }
        .rtype-user { background:#e8f5e9; color:#2e7d32; padding:3px 10px; border-radius:12px; font-size:12px; font-weight:600; display:inline-block; }

        .rtype-supplier { background:#fff3e0; color:#e65100; padding:3px 10px; border-radius:12px; font-size:12px; font-weight:600; display:inline-block; }

        /* Notification type badges */
        .ntype-badge { background:#e8eaf6; color:#283593; padding:3px 10px; border-radius:12px; font-size:12px; font-weight:600; display:inline-block; }

        /* Triggered by badges */
        .trigger-system { background:#eceff1; color:#546e7a; padding:3px 10px; border-radius:12px; font-size:12px; font-weight:600; display:inline-block; }
        .trigger-manual { background:#e3f2fd; color:#1565c0; padding:3px 10px; border-radius:12px; font-size:12px; font-weight:600; display:inline-block; }

        /* View detail modal styles */
        .detail-grid { display:grid; grid-template-columns:140px 1fr; gap:8px 12px; text-align:left; }
        .detail-grid .detail-label { font-weight:600; color:#111111; }
        .detail-grid .detail-value { color:#333; word-break:break-word; }
        .detail-error { background:#FFE8D1; color:#7A3B00; padding:10px; border-radius:6px; margin-top:8px; }
        .detail-body-preview { background:#f8f9fa; padding:12px; border-radius:6px; margin-top:8px; max-height:200px; overflow-y:auto; text-align:left; white-space:pre-wrap; word-break:break-word; font-size:13px; }
    </style>
</head>
<body>
    <?php include '../system/mobile-menu.php'; ?>

    <div class="app-container">
        <?php include '../system/sidebar.php'; ?>

        <!-- Main Content -->
        <div class="main-content">
            <div class="breadcrumb">
                <a href="../dashboard/"><i class="fas fa-home"></i> Dashboard</a>
                <span class="breadcrumb-sep">/</span>
                <span>System</span>
                <span class="breadcrumb-sep">/</span>
                <span>Notification Logs</span>
            </div>
            <div class="header">
                <h1><i class="fas fa-envelope-open-text"></i> Notification Logs</h1>
                <?php include '../system/notifications_bell.php'; ?>
            </div>

            <div class="data-section">
                <div class="section-header">
                    <h2><i class="fas fa-table"></i> Notification Logs</h2>
                    <div class="btn-group-inline">
                        <button class="btn btn-primary" onclick="loadLogs()">
                            <i class="fas fa-sync"></i> Refresh
                        </button>
                    </div>
                </div>

                <!-- Filters Section -->
                <div class="filters-section initially-hidden" id="filtersSection">
                    <div class="filters-header">
                        <h3><i class="fas fa-filter"></i> Filters</h3>
                        <button class="btn btn-secondary btn-sm" onclick="clearFilters()">
                            <i class="fas fa-times-circle"></i> Clear All
                        </button>
                    </div>
                    <div class="filters-grid">
                        <div class="filter-group">
                            <label><i class="fas fa-check-circle"></i> Status</label>
                            <select id="filterStatus" class="filter-input">
                                <option value="">All</option>
                                <option value="Sent">Sent</option>
                                <option value="Failed">Failed</option>
                                <option value="Pending">Pending</option>
                                <option value="Bounced">Bounced</option>
                            </select>
                        </div>
                        <div class="filter-group">
                            <label><i class="fas fa-bell"></i> Notification Type</label>
                            <select id="filterNotifType" class="filter-input">
                                <option value="">All</option>
                                <option value="expiry_reminder">Expiry Reminder</option>
                                <option value="expired_alert">Expired Alert</option>
                                <option value="payment_reminder">Payment Reminder</option>
                                <option value="renewal_notice">Renewal Notice</option>
                                <option value="manual_reminder">Manual Reminder</option>
                                <option value="welcome">Welcome</option>
                                <option value="custom">Custom</option>
                            </select>
                        </div>
                        <div class="filter-group">
                            <label><i class="fas fa-user-tag"></i> Recipient Type</label>
                            <select id="filterRecipientType" class="filter-input">
                                <option value="">All</option>
                                <option value="admin">Admin</option>
                                <option value="user">User</option>

                                <option value="supplier">Supplier</option>
                            </select>
                        </div>
                        <div class="filter-group">
                            <label><i class="fas fa-robot"></i> Triggered By</label>
                            <select id="filterTriggeredBy" class="filter-input">
                                <option value="">All</option>
                                <option value="system">System</option>
                                <option value="manual">Manual</option>
                            </select>
                        </div>
                        <div class="filter-group">
                            <label><i class="fas fa-calendar"></i> Date From</label>
                            <input type="date" id="filterDateFrom" class="filter-input">
                        </div>
                        <div class="filter-group">
                            <label><i class="fas fa-calendar-check"></i> Date To</label>
                            <input type="date" id="filterDateTo" class="filter-input">
                        </div>
                        <div class="filter-group">
                            <label><i class="fas fa-search"></i> Member Name</label>
                            <input type="text" id="filterMember" class="filter-input" placeholder="Search member...">
                        </div>
                    </div>
                </div>

                <div class="table-scroll-hint">
                    <i class="fas fa-arrows-alt-h"></i> Swipe left/right to see all columns
                </div>
                <div class="table-responsive">
                    <table id="notifLogsTable" class="display table-full-width"></table>
                </div>
            </div>
        </div>
    </div>

    <script src="https://code.jquery.com/jquery-3.7.1.min.js"></script>
    <script src="<?php echo BASE_URL; ?>assets/vendor/sweetalert2/sweetalert2.all.min.js"></script>


    <script>
        var notifLogsTable;
        var logsData = [];

        // Notification type readable labels
        var notifTypeLabels = {
            'expiry_reminder': 'Expiry Reminder',
            'expired_alert': 'Expired Alert',
            'payment_reminder': 'Payment Reminder',
            'renewal_notice': 'Renewal Notice',
            'manual_reminder': 'Manual Reminder',
            'welcome': 'Welcome',
            'custom': 'Custom'
        };

        $(document).ready(function() {
            loadLogs();
        });

        function loadLogs() {
            $.ajax({
                url: '?action=getLogs',
                method: 'GET',
                dataType: 'json',
                success: function(response) {
                    if (response.success) {
                        logsData = response.data;
                        $('#filtersSection').show();
                        initializeDataTable(response.data);
                    } else {
                        Swal.fire({
                            icon: 'error',
                            title: 'Error',
                            text: response.message || 'Failed to load notification logs'
                        });
                    }
                },
                error: function(xhr, status, error) {
                    console.error('AJAX Error:', error);
                    Swal.fire({
                        icon: 'error',
                        title: 'Connection Error',
                        text: 'Could not connect to server. Please check console for details.'
                    });
                }
            });
        }

        function renderTable(data) {
            var table = $('#notifLogsTable');
            table.empty();

            var html = '<thead><tr>' +
                '<th>#</th>' +
                '<th>Invoice</th>' +
                '<th>Member</th>' +
                '<th>Recipient</th>' +
                '<th>Type</th>' +
                '<th>Notification</th>' +
                '<th>Subject</th>' +
                '<th>Status</th>' +
                '<th>Triggered By</th>' +
                '<th>Sent At</th>' +
                '<th>Actions</th>' +
                '</tr></thead><tbody>';

            if (!data || data.length === 0) {
                html += '<tr><td colspan="11" style="text-align:center;">No notification logs found</td></tr>';
            } else {
                data.forEach(function(row) {
                    var invoiceHtml = row.invoice_no ? escapeHtml(row.invoice_no) : '<span style="color:#999;">Deleted</span>';
                    var memberHtml = row.member_name ? escapeHtml(row.member_name) : '<span style="color:#999;">Deleted</span>';

                    var recipientHtml = '';
                    if (row.recipient_name) {
                        recipientHtml += '<strong>' + escapeHtml(row.recipient_name) + '</strong><br>';
                    }
                    recipientHtml += '<span style="font-size:12px;color:#666;">' + escapeHtml(row.recipient_email || '') + '</span>';

                    var rtypeHtml = '-';
                    if (row.recipient_type) {
                        var cls = 'rtype-' + row.recipient_type;
                        var label = row.recipient_type.charAt(0).toUpperCase() + row.recipient_type.slice(1);
                        rtypeHtml = '<span class="' + cls + '">' + escapeHtml(label) + '</span>';
                    }

                    var ntypeHtml = '-';
                    if (row.notification_type) {
                        var label = notifTypeLabels[row.notification_type] || (row.notification_type.charAt(0).toUpperCase() + row.notification_type.slice(1).replace(/_/g, ' '));
                        ntypeHtml = '<span class="ntype-badge">' + escapeHtml(label) + '</span>';
                    }

                    var subjectHtml = '-';
                    if (row.subject) {
                        var truncated = row.subject.length > 50 ? row.subject.substring(0, 50) + '...' : row.subject;
                        subjectHtml = '<span title="' + escapeAttr(row.subject) + '">' + escapeHtml(truncated) + '</span>';
                    }

                    var statusHtml = '-';
                    if (row.status) {
                        var cls = 'notif-' + row.status.toLowerCase();
                        statusHtml = '<span class="' + cls + '">' + escapeHtml(row.status) + '</span>';
                    }

                    var trigHtml = '-';
                    if (row.triggered_by) {
                        var cls = row.triggered_by === 'system' ? 'trigger-system' : 'trigger-manual';
                        var label = row.triggered_by.charAt(0).toUpperCase() + row.triggered_by.slice(1);
                        if (row.triggered_by === 'manual' && row.triggered_by_username) {
                            label += ' (' + escapeHtml(row.triggered_by_username) + ')';
                        }
                        trigHtml = '<span class="' + cls + '">' + label + '</span>';
                    }

                    var actionsHtml = '';
                    if (row.status === 'Failed' || row.status === 'Bounced') {
                        actionsHtml += '<button class="action-icon edit-icon js-resend-notif" data-id="' + parseInt(row.log_id, 10) + '" title="Resend"><i class="fas fa-paper-plane"></i></button>';
                    }
                    actionsHtml += '<button class="action-icon js-view-notif" data-id="' + parseInt(row.log_id, 10) + '" title="View Details" style="color:#FF7A00;"><i class="fas fa-eye"></i></button>';

                    html += '<tr>' +
                        '<td>' + row.log_id + '</td>' +
                        '<td>' + invoiceHtml + '</td>' +
                        '<td>' + memberHtml + '</td>' +
                        '<td>' + recipientHtml + '</td>' +
                        '<td>' + rtypeHtml + '</td>' +
                        '<td>' + ntypeHtml + '</td>' +
                        '<td>' + subjectHtml + '</td>' +
                        '<td>' + statusHtml + '</td>' +
                        '<td>' + trigHtml + '</td>' +
                        '<td>' + escapeHtml(row.sent_at || '-') + '</td>' +
                        '<td>' + actionsHtml + '</td>' +
                        '</tr>';
                });
            }
            html += '</tbody>';
            table.html(html);
        }

        function initializeDataTable(data) {
            renderTable(data);
            
            // Apply custom filters on input/change
            $('#filterStatus').off('change').on('change', function() { applyFilters(); });
            $('#filterNotifType').off('change').on('change', function() { applyFilters(); });
            $('#filterRecipientType').off('change').on('change', function() { applyFilters(); });
            $('#filterTriggeredBy').off('change').on('change', function() { applyFilters(); });
            $('#filterDateFrom').off('change').on('change', function() { applyFilters(); });
            $('#filterDateTo').off('change').on('change', function() { applyFilters(); });
            $('#filterMember').off('keyup').on('keyup', function() { applyFilters(); });
        }

        function applyFilters() {
            var statusFilter = document.getElementById('filterStatus').value;
            var notifTypeFilter = document.getElementById('filterNotifType').value;
            var recipientTypeFilter = document.getElementById('filterRecipientType').value;
            var triggeredByFilter = document.getElementById('filterTriggeredBy').value;
            var dateFromFilter = document.getElementById('filterDateFrom').value;
            var dateToFilter = document.getElementById('filterDateTo').value;
            var memberFilter = document.getElementById('filterMember').value.toLowerCase();

            var filteredData = logsData.filter(function(row) {
                // Status filter
                if (statusFilter && row.status !== statusFilter) return false;

                // Notification type filter
                if (notifTypeFilter && row.notification_type !== notifTypeFilter) return false;

                // Recipient type filter
                if (recipientTypeFilter && row.recipient_type !== recipientTypeFilter) return false;

                // Triggered by filter
                if (triggeredByFilter && row.triggered_by !== triggeredByFilter) return false;

                // Date from filter
                if (dateFromFilter && row.sent_at) {
                    var rowDate = new Date(row.sent_at);
                    var fromDate = new Date(dateFromFilter);
                    if (rowDate < fromDate) return false;
                }

                // Date to filter
                if (dateToFilter && row.sent_at) {
                    var rowDate2 = new Date(row.sent_at);
                    var toDate = new Date(dateToFilter);
                    toDate.setHours(23, 59, 59, 999);
                    if (rowDate2 > toDate) return false;
                }

                // Member name filter
                if (memberFilter) {
                    var membName = (row.member_name || '').toLowerCase();
                    if (membName.indexOf(memberFilter) === -1) return false;
                }

                return true;
            });

            renderTable(filteredData);
        }

        function clearFilters() {
            document.getElementById('filterStatus').value = '';
            document.getElementById('filterNotifType').value = '';
            document.getElementById('filterRecipientType').value = '';
            document.getElementById('filterTriggeredBy').value = '';
            document.getElementById('filterDateFrom').value = '';
            document.getElementById('filterDateTo').value = '';
            document.getElementById('filterMember').value = '';

            renderTable(logsData);
        }

        // ── View Details Modal ───────────────────────────────────────────────
        function viewDetails(row) {
            var statusClass = 'notif-' + (row.status || '').toLowerCase();
            var notifLabel = notifTypeLabels[row.notification_type] || (row.notification_type ? row.notification_type.charAt(0).toUpperCase() + row.notification_type.slice(1).replace(/_/g, ' ') : '-');

            var html = '<div class="detail-grid">';
            html += '<div class="detail-label">Subject:</div>';
            html += '<div class="detail-value">' + escapeHtml(row.subject || '-') + '</div>';
            html += '<div class="detail-label">Recipient:</div>';
            html += '<div class="detail-value">' + escapeHtml(row.recipient_name || '') + (row.recipient_name ? ' &mdash; ' : '') + escapeHtml(row.recipient_email || '-') + '</div>';
            html += '<div class="detail-label">Type:</div>';
            html += '<div class="detail-value"><span class="ntype-badge">' + escapeHtml(notifLabel) + '</span></div>';
            html += '<div class="detail-label">Status:</div>';
            html += '<div class="detail-value"><span class="' + statusClass + '">' + escapeHtml(row.status || '-') + '</span></div>';
            html += '<div class="detail-label">Invoice:</div>';
            html += '<div class="detail-value">' + escapeHtml(row.invoice_no || 'Deleted') + '</div>';
            html += '<div class="detail-label">Member:</div>';
            html += '<div class="detail-value">' + escapeHtml(row.member_name || 'Deleted') + '</div>';
            html += '<div class="detail-label">Sent At:</div>';
            html += '<div class="detail-value">' + escapeHtml(row.sent_at || '-') + '</div>';
            html += '<div class="detail-label">Days Before Expiry:</div>';
            html += '<div class="detail-value">' + (row.days_before_expiry !== null ? row.days_before_expiry : '-') + '</div>';
            html += '<div class="detail-label">Triggered By:</div>';
            html += '<div class="detail-value">' + escapeHtml(row.triggered_by || '-');
            if (row.triggered_by === 'manual' && row.triggered_by_username) {
                html += ' (' + escapeHtml(row.triggered_by_username) + ')';
            }
            html += '</div>';
            html += '</div>';

            // Error message
            if (row.status === 'Failed' && row.error_message) {
                html += '<div class="detail-error"><strong><i class="fas fa-exclamation-triangle"></i> Error:</strong> ' + escapeHtml(row.error_message) + '</div>';
            }

            // Body preview
            if (row.body_preview) {
                html += '<div style="text-align:left;margin-top:12px;"><strong>Body Preview:</strong></div>';
                html += '<div class="detail-body-preview">' + escapeHtml(row.body_preview) + '</div>';
            }

            Swal.fire({
                title: '<i class="fas fa-envelope-open-text" style="color:#FF7A00;"></i> Notification Details',
                html: html,
                width: 650,
                showConfirmButton: true,
                confirmButtonText: 'Close',
                confirmButtonColor: '#111111'
            });
        }

        $(function() {
            var csrfToken = $('meta[name="csrf-token"]').attr('content');
            if (csrfToken) {
                $.ajaxSetup({ headers: { 'X-CSRF-Token': csrfToken } });
            }
            $(document).on('click', '.js-view-notif', function() {
                var id = parseInt($(this).data('id'), 10);
                var row = (logsData || []).find(function(x) { return parseInt(x.log_id, 10) === id; });
                if (row) viewDetails(row);
            });
            $(document).on('click', '.js-resend-notif', function() {
                var id = parseInt($(this).data('id'), 10);
                if (id > 0) resendNotification(id);
            });
        });

        // ── Resend Notification ──────────────────────────────────────────────
        function resendNotification(logId) {
            Swal.fire({
                icon: 'question',
                title: 'Resend Notification?',
                text: 'This will send a new email to the original recipient.',
                showCancelButton: true,
                confirmButtonText: 'Resend',
                confirmButtonColor: '#FF7A00'
            }).then(function(result) {
                if (result.isConfirmed) {
                    Swal.fire({
                        title: 'Sending...',
                        allowOutsideClick: false,
                        didOpen: function() {
                            Swal.showLoading();
                        }
                    });

                    var fd = new FormData();
                    fd.append('log_id', logId);

                    $.ajax({
                        url: '?action=resendNotification',
                        method: 'POST',
                        data: fd,
                        processData: false,
                        contentType: false,
                        dataType: 'json',
                        success: function(r) {
                            if (r.success) {
                                Swal.fire({
                                    icon: 'success',
                                    text: r.message,
                                    timer: 2000,
                                    showConfirmButton: false
                                });
                                setTimeout(function() { loadLogs(); }, 100);
                            } else {
                                Swal.fire({
                                    icon: 'error',
                                    title: 'Error',
                                    text: r.message
                                });
                            }
                        },
                        error: function(xhr, status, error) {
                            console.error('AJAX Error:', error);
                            Swal.fire({
                                icon: 'error',
                                title: 'Error',
                                text: 'Connection error: ' + error
                            });
                        }
                    });
                }
            });
        }

        // ── Utility functions ────────────────────────────────────────────────
        function escapeHtml(text) {
            if (!text) return '';
            var div = document.createElement('div');
            div.textContent = text;
            return div.innerHTML;
        }

        function escapeAttr(text) {
            if (!text) return '';
            return text.replace(/&/g, '&amp;').replace(/"/g, '&quot;').replace(/'/g, '&#39;').replace(/</g, '&lt;').replace(/>/g, '&gt;');
        }
    </script>
</body>
</html>
