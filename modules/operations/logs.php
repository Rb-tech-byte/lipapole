<?php
require_once '../../core/config.php';

use Core\Middleware\AuthMiddleware;
use Core\Middleware\OwnershipValidator;
use Core\Helpers\SecurityHelper;

AuthMiddleware::requireAuth();
AuthMiddleware::requirePermission('view_audit_logs');

$username = $_SESSION['username'];
$user_id = (int)$_SESSION['user_id'];
$isAdminView = AuthMiddleware::isAdmin();
$isElevated = OwnershipValidator::isElevated();
$current_page = 'logs';

// Handle AJAX requests
if (isset($_GET['action'])) {
    header('Content-Type: application/json');
    $conn = getDBConnection();

    if ($_GET['action'] === 'getLogs') {
        try {
            if ($isElevated) {
                $stmt = $conn->prepare("SELECT * FROM activity_logs ORDER BY timestamp DESC LIMIT 1000");
            } else {
                $stmt = $conn->prepare("SELECT * FROM activity_logs WHERE user_id = ? ORDER BY timestamp DESC LIMIT 1000");
                $stmt->bind_param("i", $user_id);
            }
            $stmt->execute();
            $result = $stmt->get_result();
            $logs = [];
            while ($row = $result->fetch_assoc()) {
                $logs[] = [
                    'id' => $row['id'],
                    'username' => $row['username'],
                    'action' => strtoupper($row['action']),
                    'details' => $row['details'],
                    'ip_address' => $row['ip_address'],
                    'timestamp' => date('M d, Y H:i:s', strtotime($row['timestamp'])),
                    'relative_time' => time_elapsed_string($row['timestamp'])
                ];
            }
            $stmt->close();
            
            // Get stats
            $stats = ['total' => count($logs), 'unique_users' => 0];
            if ($isElevated) {
                $res = $conn->query("SELECT COUNT(DISTINCT user_id) as u FROM activity_logs");
                $stats['unique_users'] = $res->fetch_assoc()['u'];
            }

            echo json_encode(['success' => true, 'data' => $logs, 'stats' => $stats]);
            exit();
        } catch (Exception $e) {
            echo json_encode(\Core\Helpers\ErrorHelper::logAndRespond($e, 'Activity Logs'));
            exit();
        }
    }

    if ($_GET['action'] === 'clearLogs') {
        if (!$isAdminView) {
            http_response_code(403);
            echo json_encode(['success' => false, 'message' => 'Admin access required']);
            exit();
        }
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
            http_response_code(405);
            echo json_encode(['success' => false, 'message' => 'POST method required']);
            exit();
        }
        SecurityHelper::requireValidCSRF();
        try {
            $stmt = $conn->prepare("TRUNCATE TABLE activity_logs");
            if ($stmt->execute()) {
                $stmt->close();
                // Log this action
                $action = "CLEAR_LOGS";
                $details = "Administrator $username cleared all activity logs.";
                $ip = $_SERVER['REMOTE_ADDR'] ?? 'unknown';
                $log_stmt = $conn->prepare("INSERT INTO activity_logs (user_id, username, action, details, ip_address) VALUES (?, ?, ?, ?, ?)");
                $log_stmt->bind_param("issss", $user_id, $username, $action, $details, $ip);
                $log_stmt->execute();
                $log_stmt->close();

                echo json_encode(['success' => true, 'message' => 'Logs cleared successfully']);
            } else {
                echo json_encode(['success' => false, 'message' => 'Failed to clear logs']);
            }
            exit();
        } catch (Exception $e) {
            echo json_encode(\Core\Helpers\ErrorHelper::logAndRespond($e, 'Clear Activity Logs'));
            exit();
        }
    }
}

function time_elapsed_string($datetime, $full = false) {
    $now = new DateTime;
    $ago = new DateTime($datetime);
    $diff = $now->diff($ago);
    $weeks = (int)floor($diff->d / 7);
    $days  = $diff->d % 7;
    $parts = [
        'y' => $diff->y,
        'm' => $diff->m,
        'w' => $weeks,
        'd' => $days,
        'h' => $diff->h,
        'i' => $diff->i,
        's' => $diff->s,
    ];
    $labels = ['y' => 'year', 'm' => 'month', 'w' => 'week', 'd' => 'day', 'h' => 'hour', 'i' => 'minute', 's' => 'second'];
    $string = [];
    foreach ($labels as $k => $v) {
        if ($parts[$k] > 0) {
            $string[$k] = $parts[$k] . ' ' . $v . ($parts[$k] > 1 ? 's' : '');
        }
    }
    if (!$full) $string = array_slice($string, 0, 1);
    return $string ? implode(', ', $string) . ' ago' : 'just now';
}

$page_title = 'System Activity Logs';
$breadcrumbs = ['Dashboard' => '../dashboard/', 'Logs' => null];

// Enable DataTables for this page
$use_datatables = false;

ob_start();
?>
<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Outfit:wght@500;600;700;800&display=swap">

<style>
    :root {
        --log-radius: 18px;
    }

    .stats-header {
        display: grid;
        grid-template-columns: repeat(auto-fit, minmax(240px, 1fr));
        gap: 20px;
        margin-bottom: 30px;
    }

    .stat-card {
        background: white;
        padding: 24px;
        border-radius: var(--log-radius);
        border: 1px solid #e2e8f0;
        box-shadow: 0 4px 6px -1px rgba(0, 0, 0, 0.05);
        display: flex;
        align-items: center;
        gap: 20px;
    }

    .stat-icon {
        width: 56px;
        height: 56px;
        border-radius: 16px;
        display: flex;
        align-items: center;
        justify-content: center;
        font-size: 1.5rem;
    }

    .stat-info h4 { margin: 0; font-family: 'Outfit', sans-serif; font-size: 1.5rem; color: #0f172a; }
    .stat-info p { margin: 0; font-size: 0.85rem; color: #64748b; font-weight: 600; text-transform: uppercase; letter-spacing: 0.5px; }

    .logs-container {
        background: white;
        border-radius: var(--log-radius);
        border: 1px solid #e2e8f0;
        box-shadow: 0 10px 15px -3px rgba(0, 0, 0, 0.05);
        overflow: hidden;
    }

    .logs-header {
        padding: 24px;
        border-bottom: 1px solid #f1f5f9;
        display: flex;
        justify-content: space-between;
        align-items: center;
        flex-wrap: wrap;
        gap: 16px;
    }

    .logs-header h3 {
        margin: 0;
        font-family: 'Outfit', sans-serif;
        font-size: 1.25rem;
        font-weight: 700;
        color: #0f172a;
    }

    .action-pill {
        padding: 6px 12px;
        border-radius: 10px;
        font-size: 0.7rem;
        font-weight: 800;
        text-transform: uppercase;
        letter-spacing: 0.5px;
    }

    .action-LOGIN { background: #dcfce7; color: #166534; }
    .action-UPDATE { background: #fef9c3; color: #854d0e; }
    .action-CREATE { background: #dbeafe; color: #1e40af; }
    .action-DELETE { background: #fee2e2; color: #991b1b; }
    .action-OTHER { background: #f1f5f9; color: #475569; }

    .search-container { margin-bottom: 20px; }
    .search-input {
        padding: 10px 16px;
        border-radius: 12px;
        border: 1px solid #e2e8f0;
        background: #f8fafc;
        width: 100%;
        max-width: 300px;
    }

    table { width: 100%; border-collapse: collapse; }
    table thead th {
        background: #f8fafc;
        padding: 16px;
        font-size: 0.8rem;
        text-transform: uppercase;
        letter-spacing: 0.5px;
        color: #64748b;
        border-bottom: 1px solid #f1f5f9;
        text-align: left;
    }

    table tbody td {
        padding: 16px;
        font-size: 0.9rem;
        color: #334155;
        border-bottom: 1px solid #f8fafc;
    }

    .btn-clear {
        background: #fee2e2;
        color: #991b1b;
        border: none;
        padding: 10px 20px;
        border-radius: 12px;
        font-weight: 700;
        cursor: pointer;
        transition: all 0.2s;
        display: flex;
        align-items: center;
        gap: 8px;
    }

    .btn-clear:hover { background: #fecaca; transform: translateY(-1px); }

    .timestamp-cell { display: flex; flex-direction: column; }
    .timestamp-cell .relative { font-size: 0.75rem; color: #94a3b8; }

    @media (max-width: 768px) {
        .logs-header { flex-direction: column; align-items: stretch; }
        .search-input { width: 100% !important; max-width: 100%; }
    }
</style>

<div class="stats-header">
    <div class="stat-card">
        <div class="stat-icon" style="background: rgba(255, 122, 0, 0.1); color: var(--brand-orange);">
            <i class="fas fa-list-ul"></i>
        </div>
        <div class="stat-info">
            <p>Total Activities</p>
            <h4 id="statTotal">—</h4>
        </div>
    </div>
    <?php if ($isAdminView): ?>
    <div class="stat-card">
        <div class="stat-icon" style="background: rgba(59, 130, 246, 0.1); color: #3b82f6;">
            <i class="fas fa-users"></i>
        </div>
        <div class="stat-info">
            <p>Active Users</p>
            <h4 id="statUsers">—</h4>
        </div>
    </div>
    <?php endif; ?>
    <div class="stat-card">
        <div class="stat-icon" style="background: rgba(16, 185, 129, 0.1); color: #10b981;">
            <i class="fas fa-shield-alt"></i>
        </div>
        <div class="stat-info">
            <p>System Status</p>
            <h4>Healthy</h4>
        </div>
    </div>
</div>

<div class="logs-container">
    <div class="logs-header">
        <h3><i class="fas fa-history me-2"></i> Recent Activity Logs</h3>
        <div class="d-flex gap-12">
            <button class="btn btn-secondary btn-sm" onclick="loadLogs()">
                <i class="fas fa-sync-alt"></i> Refresh
            </button>
            <?php if ($isAdminView): ?>
            <button class="btn-clear" onclick="clearLogs()">
                <i class="fas fa-trash-alt"></i> Clear All Logs
            </button>
            <?php endif; ?>
        </div>
    </div>

    <div class="p-24">
        <div class="search-container">
            <input type="text" id="logSearch" class="search-input" placeholder="Search activities...">
        </div>
        <div class="table-responsive">
            <table id="logsTable" class="display nowrap w-100">
                <thead>
                    <tr>
                        <th>User</th>
                        <th>Action</th>
                        <th>Details</th>
                        <th>IP Address</th>
                        <th>Timestamp</th>
                    </tr>
                </thead>
                <tbody id="logsBody">
                    <!-- Loaded via JS -->
                </tbody>
            </table>
        </div>
    </div>
</div>


<script>
    let logsData = [];
    function escHtml(v) {
        return String(v ?? '').replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;').replace(/'/g,'&#39;');
    }

    $(document).ready(function() {
        loadLogs();

        $('#logSearch').on('keyup', function() {
            var val = $(this).val().toLowerCase();
            $('#logsBody tr').filter(function() {
                $(this).toggle($(this).text().toLowerCase().indexOf(val) > -1)
            });
        });
    });

    function loadLogs() {
        $.getJSON('?action=getLogs', function(r) {
            if (r.success) {
                $('#statTotal').text(r.stats.total);
                if (r.stats.unique_users) $('#statUsers').text(r.stats.unique_users);

                logsData = r.data;
                const tbody = $('#logsBody');
                tbody.empty();

                if (logsData.length === 0) {
                    tbody.append('<tr><td colspan="5" style="text-align:center;">No logs found</td></tr>');
                    return;
                }

                logsData.forEach(l => {
                    const actionClass = ['LOGIN', 'UPDATE', 'CREATE', 'DELETE'].includes(l.action) ? l.action : 'OTHER';
                    const uname = String(l.username || '?');
                    tbody.append(`
                        <tr>
                            <td>
                                <div class="d-flex align-items-center gap-10">
                                    <div class="avatar-sm" style="width:32px; height:32px; background:#f1f5f9; border-radius:8px; display:flex; align-items:center; justify-content:center; font-size:0.8rem; font-weight:700;">
                                        ${escHtml(uname.charAt(0).toUpperCase())}
                                    </div>
                                    <strong>${escHtml(uname)}</strong>
                                </div>
                            </td>
                            <td><span class="action-pill action-${actionClass}">${escHtml(l.action)}</span></td>
                            <td style="max-width: 300px; white-space: normal;">
                                <div style="font-size:0.85rem; line-height:1.4;">${escHtml(l.details)}</div>
                            </td>
                            <td><code>${escHtml(l.ip_address)}</code></td>
                            <td>
                                <div class="timestamp-cell">
                                    <span>${escHtml(l.timestamp)}</span>
                                    <span class="relative">${escHtml(l.relative_time)}</span>
                                </div>
                            </td>
                        </tr>
                    `);
                });
            }
        });
    }

    function clearLogs() {
        Swal.fire({
            title: 'Clear Activity Logs?',
            text: "This will permanently delete all history records. This action cannot be undone!",
            icon: 'warning',
            showCancelButton: true,
            confirmButtonColor: '#991b1b',
            cancelButtonColor: '#64748b',
            confirmButtonText: 'Yes, Clear All',
            cancelButtonText: 'Cancel'
        }).then((result) => {
            if (result.isConfirmed) {
                Swal.fire({ title: 'Clearing...', didOpen: () => Swal.showLoading() });
                $.post('?action=clearLogs', {}, function(r) {
                    if (r.success) {
                        Swal.fire({ icon: 'success', title: 'Cleared!', text: r.message, timer: 2000, showConfirmButton: false });
                        loadLogs();
                    } else {
                        Swal.fire('Error', r.message, 'error');
                    }
                }, 'json').fail(function() {
                    Swal.fire('Error', 'Permission denied or server error', 'error');
                });
            }
        });
    }
</script>

<?php
$content = ob_get_clean();
include CORE_PATH . 'layouts/admin.php';
?>
