<?php
/**
 * Developed by Renatus Bernard
 * Website: https://wolinet.com
 */

require_once '../../core/config.php';

// Check if user is logged in and has system management permission
use Core\Middleware\AuthMiddleware;

AuthMiddleware::requireAuth();
AuthMiddleware::requirePermission('manage_settings');

// Check session timeout
$username = $_SESSION['username'];
$user_id = $_SESSION['user_id'];
$full_name = isset($_SESSION['full_name']) ? $_SESSION['full_name'] : $username;
$current_page = 'sessions';
$current_session_id = session_id();

// Handle AJAX requests
if (isset($_GET['action'])) {
    header('Content-Type: application/json');

    try {
        $conn = getDBConnection();

        switch ($_GET['action']) {
            case 'getSessions':
                // Clean expired sessions first
                cleanExpiredSessions(SESSION_TIMEOUT);

                $stmt = $conn->prepare("SELECT us.*, u.username, u.role
                    FROM user_sessions us
                    JOIN users u ON us.user_id = u.user_id
                    WHERE us.last_activity > DATE_SUB(NOW(), INTERVAL ? SECOND)
                    ORDER BY us.last_activity DESC");
                $timeout = SESSION_TIMEOUT;
                $stmt->bind_param("i", $timeout);
                $stmt->execute();
                $result = $stmt->get_result();

                $sessions = [];
                $unique_users = [];
                $admin_count = 0;

                while ($row = $result->fetch_assoc()) {
                    $is_current = ($row['session_id'] === $current_session_id);

                    // Parse user agent for browser
                    $browser = 'Unknown';
                    $ua = $row['user_agent'];
                    if (strpos($ua, 'Firefox') !== false) $browser = 'Firefox';
                    elseif (strpos($ua, 'Edg') !== false) $browser = 'Edge';
                    elseif (strpos($ua, 'Chrome') !== false) $browser = 'Chrome';
                    elseif (strpos($ua, 'Safari') !== false) $browser = 'Safari';
                    elseif (strpos($ua, 'Opera') !== false || strpos($ua, 'OPR') !== false) $browser = 'Opera';

                    // Parse OS
                    $os = 'Unknown';
                    if (strpos($ua, 'Windows') !== false) $os = 'Windows';
                    elseif (strpos($ua, 'Mac') !== false) $os = 'macOS';
                    elseif (strpos($ua, 'Linux') !== false) $os = 'Linux';
                    elseif (strpos($ua, 'Android') !== false) $os = 'Android';
                    elseif (strpos($ua, 'iPhone') !== false || strpos($ua, 'iPad') !== false) $os = 'iOS';

                    $sessions[] = [
                        'id' => (int)$row['id'],
                        'user_id' => (int)$row['user_id'],
                        'username' => $row['username'],
                        'role' => $row['role'],
                        'ip_address' => $row['ip_address'],
                        'browser' => $browser,
                        'os' => $os,
                        'last_activity' => date('c', strtotime($row['last_activity'])),
                        'created_at' => date('c', strtotime($row['created_at'])),
                        'is_current' => $is_current
                    ];

                    $unique_users[$row['user_id']] = true;
                    if ($row['role'] === 'admin') $admin_count++;
                }
                $stmt->close();

                echo json_encode([
                    'success' => true,
                    'data' => $sessions,
                    'stats' => [
                        'total' => count($sessions),
                        'unique_users' => count($unique_users),
                        'admin_sessions' => $admin_count
                    ]
                ]);
                exit();

            case 'forceLogout':
                if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
                    http_response_code(405);
                    echo json_encode(['success' => false, 'message' => 'Invalid request method']);
                    exit();
                }
                \Core\Helpers\SecurityHelper::requireValidCSRF();

                $target_row_id = isset($_POST['id']) ? intval($_POST['id']) : 0;

                if ($target_row_id <= 0) {
                    echo json_encode(['success' => false, 'message' => 'Session ID required']);
                    exit();
                }

                // Get target user info
                $stmt = $conn->prepare("SELECT us.id, us.session_id, us.user_id, u.username FROM user_sessions us JOIN users u ON us.user_id = u.user_id WHERE us.id = ?");
                $stmt->bind_param("i", $target_row_id);
                $stmt->execute();
                $target = $stmt->get_result()->fetch_assoc();
                $stmt->close();

                if (!$target) {
                    echo json_encode(['success' => false, 'message' => 'Session not found']);
                    exit();
                }

                if ($target['session_id'] === $current_session_id) {
                    echo json_encode(['success' => false, 'message' => 'Cannot force-logout your own session']);
                    exit();
                }

                // Set force_logout flag
                $stmt = $conn->prepare("UPDATE user_sessions SET force_logout = 1 WHERE id = ?");
                $stmt->bind_param("i", $target_row_id);
                $stmt->execute();
                $stmt->close();

                // Log activity
                logActivity($user_id, $username, 'Force Logout', 'Force-logged out user: ' . $target['username']);

                // Notify the target user
                try {
                    createNotification($target['user_id'], 'Session Terminated', 'Your session was terminated by an administrator.', 'danger', 'modules/auth/login.php');
                } catch (Exception $e) {}

                echo json_encode(['success' => true, 'message' => 'User session terminated']);
                exit();

            default:
                echo json_encode(['success' => false, 'message' => 'Invalid action']);
                exit();
        }
    } catch (Exception $e) {
        echo json_encode(\Core\Helpers\ErrorHelper::logAndRespond($e, 'Sessions'));
        exit();
    }
}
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
    <title>Sessions - <?php echo htmlspecialchars(getSiteBranding()['site_name']); ?></title>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css">

    <link rel="stylesheet" href="<?php echo BASE_URL; ?>assets/css/main.css?v=7.0">
</head>
<body class="initially-hidden">
    <?php include '../system/mobile-menu.php'; ?>

    <div class="app-container">
        <?php include '../system/sidebar.php'; ?>

        <div class="main-content">
            <div class="breadcrumb">
                <a href="../dashboard/"><i class="fas fa-home"></i> Dashboard</a>
                <span class="breadcrumb-sep">/</span>
                <span>System</span>
                <span class="breadcrumb-sep">/</span>
                <span>Sessions</span>
            </div>

            <div class="header">
                <h1><i class="fas fa-desktop"></i> Session Management</h1>
                <?php include '../system/notifications_bell.php'; ?>
            </div>

            <!-- Stat Cards -->
            <div class="dashboard-grid-3" id="statsContainer">
                <div class="stat-card">
                    <div class="stat-card-icon"><i class="fas fa-desktop"></i></div>
                    <div class="stat-card-value" id="statActiveSessions">-</div>
                    <div class="stat-card-label">Active Sessions</div>
                </div>
                <div class="stat-card">
                    <div class="stat-card-icon icon-gradient-success"><i class="fas fa-users"></i></div>
                    <div class="stat-card-value" id="statUniqueUsers">-</div>
                    <div class="stat-card-label">Unique Users Online</div>
                </div>
                <div class="stat-card">
                    <div class="stat-card-icon icon-gradient-warning"><i class="fas fa-user-shield"></i></div>
                    <div class="stat-card-value" id="statAdminSessions">-</div>
                    <div class="stat-card-label">Admin Sessions</div>
                </div>
            </div>

            <!-- Sessions Table -->
            <div class="data-section">
                <div class="section-header">
                    <h2><i class="fas fa-list"></i> Active Sessions</h2>
                    <button class="btn btn-primary" onclick="loadSessions()">
                        <i class="fas fa-sync-alt"></i> Refresh
                    </button>
                </div>

                <!-- Skeleton Loader -->
                <div id="sessionsSkeleton">
                    <div class="skeleton-table">
                        <div class="skeleton-table-row"><div class="skeleton skeleton-table-cell skeleton-flex-2"></div><div class="skeleton skeleton-table-cell skeleton-flex-1"></div><div class="skeleton skeleton-table-cell skeleton-flex-2"></div><div class="skeleton skeleton-table-cell skeleton-flex-1"></div><div class="skeleton skeleton-table-cell skeleton-flex-1"></div><div class="skeleton skeleton-table-cell skeleton-flex-1"></div></div>
                        <div class="skeleton-table-row"><div class="skeleton skeleton-table-cell skeleton-flex-2"></div><div class="skeleton skeleton-table-cell skeleton-flex-1"></div><div class="skeleton skeleton-table-cell skeleton-flex-2"></div><div class="skeleton skeleton-table-cell skeleton-flex-1"></div><div class="skeleton skeleton-table-cell skeleton-flex-1"></div><div class="skeleton skeleton-table-cell skeleton-flex-1"></div></div>
                        <div class="skeleton-table-row"><div class="skeleton skeleton-table-cell skeleton-flex-2"></div><div class="skeleton skeleton-table-cell skeleton-flex-1"></div><div class="skeleton skeleton-table-cell skeleton-flex-2"></div><div class="skeleton skeleton-table-cell skeleton-flex-1"></div><div class="skeleton skeleton-table-cell skeleton-flex-1"></div><div class="skeleton skeleton-table-cell skeleton-flex-1"></div></div>
                    </div>
                </div>

                <div id="sessionsTableContainer" class="initially-hidden">
                    <table id="sessionsTable" class="display table-full-width">
                        <thead>
                            <tr>
                                <th>User</th>
                                <th>Role</th>
                                <th>IP Address</th>
                                <th>Browser / OS</th>
                                <th>Last Active</th>
                                <th>Started</th>
                                <th>Actions</th>
                            </tr>
                        </thead>
                        <tbody></tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>

    <script src="https://code.jquery.com/jquery-3.7.1.min.js"></script>

    <script src="<?php echo BASE_URL; ?>assets/vendor/sweetalert2/sweetalert2.all.min.js"></script>
    <script>
    let refreshInterval = null;

    function maskIP(ip) {
        var parts = ip.split('.');
        if (parts.length === 4) return parts[0] + '.' + parts[1] + '.***. ***';
        return ip.replace(/:[\da-f]+:[\da-f]+$/i, ':***:***');
    }

    function renderIP(ip) {
        var masked = maskIP(ip);
        var escaped = $('<span>').text(ip).html();
        var escapedMasked = $('<span>').text(masked).html();
        return '<span class="ip-mask-wrap">' +
            '<code class="ip-display" data-full="' + escaped + '" data-masked="' + escapedMasked + '">' + escapedMasked + '</code>' +
            '<button class="ip-toggle-btn" onclick="toggleIP(this)" title="Show/Hide IP"><i class="fas fa-eye"></i></button>' +
            '</span>';
    }

    function toggleIP(btn) {
        var code = btn.previousElementSibling;
        var icon = btn.querySelector('i');
        if (code.textContent === code.getAttribute('data-masked')) {
            code.textContent = code.getAttribute('data-full');
            icon.className = 'fas fa-eye-slash';
        } else {
            code.textContent = code.getAttribute('data-masked');
            icon.className = 'fas fa-eye';
        }
    }

    function timeAgo(dateStr) {
        const seconds = Math.floor((new Date() - new Date(dateStr)) / 1000);
        if (seconds < 60) return 'Just now';
        if (seconds < 3600) return Math.floor(seconds / 60) + 'm ago';
        if (seconds < 86400) return Math.floor(seconds / 3600) + 'h ago';
        return Math.floor(seconds / 86400) + 'd ago';
    }

    function loadSessions() {
        $.ajax({
            url: 'sessions.php?action=getSessions',
            method: 'GET',
            dataType: 'json',
            success: function(response) {
                if (response.success) {
                    // Update stats
                    $('#statActiveSessions').text(response.stats.total);
                    $('#statUniqueUsers').text(response.stats.unique_users);
                    $('#statAdminSessions').text(response.stats.admin_sessions);

                    // Build table data
                    const tbody = $('#sessionsTable tbody');
                    tbody.empty();
                    
                    if (response.data.length === 0) {
                        tbody.append('<tr><td colspan="7" style="text-align:center;">No active sessions found</td></tr>');
                    } else {
                        response.data.forEach(function(s) {
                            const roleBadge = s.role === 'admin'
                                ? '<span class="status-badge status-active">Admin</span>'
                                : '<span class="status-badge status-inactive">User</span>';

                            const currentBadge = s.is_current
                                ? ' <span class="status-badge status-current">Current</span>'
                                : '';

                            const actionBtn = s.is_current
                                ? '<button class="btn btn-secondary btn-sm" disabled><i class="fas fa-shield-alt"></i> Current</button>'
                                : '<button class="btn btn-danger btn-sm js-force-logout" data-id="' + parseInt(s.id, 10) + '" data-username="' + $('<span>').text(s.username || '').html() + '"><i class="fas fa-power-off"></i> Force Logout</button>';

                            tbody.append(
                                '<tr>' +
                                '<td><strong>' + $('<span>').text(s.username).html() + '</strong>' + currentBadge + '</td>' +
                                '<td>' + roleBadge + '</td>' +
                                '<td>' + renderIP(s.ip_address) + '</td>' +
                                '<td><i class="fas fa-globe"></i> ' + $('<span>').text(s.browser).html() + ' / ' + $('<span>').text(s.os).html() + '</td>' +
                                '<td><span data-order="' + s.last_activity + '">' + timeAgo(s.last_activity) + '</span></td>' +
                                '<td><span data-order="' + s.created_at + '">' + timeAgo(s.created_at) + '</span></td>' +
                                '<td>' + actionBtn + '</td>' +
                                '</tr>'
                            );
                        });
                    }

                    // Show table
                    $('#sessionsSkeleton').hide();
                    $('#sessionsTableContainer').show();
                }
            },
            error: function() {
                Swal.fire('Error', 'Failed to load sessions', 'error');
            }
        });
    }

    function forceLogout(rowId, username) {
        var safeUsername = $('<span>').text(username || '').html();
        Swal.fire({
            title: 'Force Logout?',
            html: 'Are you sure you want to terminate <strong>' + safeUsername + '</strong>\'s session?',
            icon: 'warning',
            showCancelButton: true,
            confirmButtonColor: '#CC6200',
            confirmButtonText: 'Yes, Terminate',
            cancelButtonText: 'Cancel'
        }).then(function(result) {
            if (result.isConfirmed) {
                $.ajax({
                    url: 'sessions.php?action=forceLogout',
                    method: 'POST',
                    data: { id: rowId },
                    dataType: 'json',
                    success: function(response) {
                        if (response.success) {
                            Swal.fire('Terminated!', response.message, 'success');
                            loadSessions();
                        } else {
                            Swal.fire('Error', response.message, 'error');
                        }
                    },
                    error: function() {
                        Swal.fire('Error', 'Request failed', 'error');
                    }
                });
            }
        });
    }

    // Initialize
    $(document).ready(function() {
        var csrfToken = $('meta[name="csrf-token"]').attr('content');
        if (csrfToken) {
            $.ajaxSetup({ headers: { 'X-CSRF-Token': csrfToken } });
        }
        $(document).on('click', '.js-force-logout', function() {
            forceLogout(parseInt($(this).data('id'), 10), $(this).data('username') || '');
        });
        document.body.classList.remove('initially-hidden');
        loadSessions();

        // Auto-refresh every 30 seconds
        refreshInterval = setInterval(loadSessions, 30000);
    });
    </script>
</body>
</html>
