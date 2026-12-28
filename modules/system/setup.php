<?php
/**
 * System Setup - Roles & Permissions Management
 */
require_once '../../core/config.php';

use Core\Middleware\AuthMiddleware;

AuthMiddleware::requireAuth();
AuthMiddleware::requirePermission('manage_roles');
$current_page = 'setup';
$branding = getSiteBranding();
$conn = getDBConnection();

// Handle AJAX
if (isset($_GET['action'])) {
    header('Content-Type: application/json');
    try {
        switch ($_GET['action']) {
            case 'getRoles':
                $res = $conn->query("SELECT * FROM roles ORDER BY id ASC");
                $roles = [];
                while($r = $res->fetch_assoc()) {
                    // Add helpful descriptions based on role
                    if ($r['role_slug'] === 'admin') {
                        $r['can_do'] = 'Full system control - manage users, settings, view all data';
                    } elseif ($r['role_slug'] === 'staff') {
                        $r['can_do'] = 'Manage operations - view all records, verify payments';
                    } elseif ($r['role_slug'] === 'customer') {
                        $r['can_do'] = 'Customer access - buy products, installments, manage own data';
                    }
                    $roles[] = $r;
                }
                echo json_encode(['success' => true, 'data' => $roles]);
                break;
            case 'getPermissions':
                $res = $conn->query("SELECT * FROM permissions ORDER BY perm_slug ASC");
                $perms = [];
                while($r = $res->fetch_assoc()) {
                    // Group permissions by category for better UI
                    $parts = explode('.', $r['perm_slug']);
                    $r['category'] = $parts[0] ?? 'other';
                    $r['action'] = $parts[1] ?? 'view';
                    // Set appropriate icons
                    $r['icon'] = getPermissionIcon($r['perm_slug']);
                    $perms[] = $r;
                }
                echo json_encode(['success' => true, 'data' => $perms]);
                break;
            case 'getRolePermissions':
                $role_id = (int)$_GET['role_id'];
                $res = $conn->query("SELECT perm_id FROM role_permissions WHERE role_id = $role_id");
                $pids = [];
                while($r = $res->fetch_assoc()) $pids[] = (int)$r['perm_id'];
                echo json_encode(['success' => true, 'data' => $pids]);
                break;
            case 'savePermissions':
                if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
                    http_response_code(405);
                    echo json_encode(['success' => false, 'message' => 'Method not allowed']);
                    break;
                }
                \Core\Helpers\SecurityHelper::requireValidCSRF();

                $role_id = (int)($_POST['role_id'] ?? 0);
                $pids = $_POST['perm_ids'] ?? [];
                if ($role_id <= 0 || !is_array($pids)) {
                    echo json_encode(['success' => false, 'message' => 'Invalid role or permissions']);
                    break;
                }

                $roleStmt = $conn->prepare("SELECT id, role_slug, role_name FROM roles WHERE id = ? LIMIT 1");
                $roleStmt->bind_param("i", $role_id);
                $roleStmt->execute();
                $roleRow = $roleStmt->get_result()->fetch_assoc();
                $roleStmt->close();

                if (!$roleRow) {
                    echo json_encode(['success' => false, 'message' => 'Role not found']);
                    break;
                }

                $cleanPids = array_values(array_unique(array_filter(array_map('intval', $pids), function ($v) { return $v > 0; })));
                if ($roleRow['role_slug'] === 'admin' && empty($cleanPids)) {
                    echo json_encode(['success' => false, 'message' => 'Cannot remove all permissions from admin role']);
                    break;
                }

                $conn->begin_transaction();
                try {
                    $delStmt = $conn->prepare("DELETE FROM role_permissions WHERE role_id = ?");
                    $delStmt->bind_param("i", $role_id);
                    $delStmt->execute();
                    $delStmt->close();

                    if (!empty($cleanPids)) {
                        $stmt = $conn->prepare("INSERT INTO role_permissions (role_id, perm_id) VALUES (?, ?)");
                        foreach ($cleanPids as $pid) {
                            $stmt->bind_param("ii", $role_id, $pid);
                            $stmt->execute();
                        }
                        $stmt->close();
                    }

                    // Invalidate active sessions for this role (except current user's active session) so permissions reload on next login
                    $curSid = session_id();
                    $updSess = $conn->prepare(
                        "UPDATE user_sessions us
                         JOIN users u ON us.user_id = u.user_id
                         SET us.force_logout = 1
                         WHERE u.role_id = ? AND us.session_id <> ?"
                    );
                    $updSess->bind_param("is", $role_id, $curSid);
                    $updSess->execute();
                    $updSess->close();

                    $conn->commit();
                } catch (Exception $txEx) {
                    $conn->rollback();
                    throw $txEx;
                }

                // Refresh current session permissions if editing own role
                if (isset($_SESSION['role']) && $_SESSION['role'] === $roleRow['role_slug']) {
                    \Core\Services\RBACService::loadUserPermissions((int)$_SESSION['user_id']);
                }

                logActivity($_SESSION['user_id'] ?? 0, $_SESSION['username'] ?? '', 'Role Permissions Updated', "Updated role {$roleRow['role_name']} (" . count($cleanPids) . " permissions)");
                echo json_encode(['success' => true, 'message' => 'Permissions updated']);
                break;
        }
    } catch (Exception $e) {
        echo json_encode(\Core\Helpers\ErrorHelper::logAndRespond($e, 'System Setup'));
    }
    exit;
}

// Helper function to get icon for permission
function getPermissionIcon($slug) {
    $icons = [
        'dashboard' => 'fa-chart-line',
        'products' => 'fa-box',
        'installments' => 'fa-file-contract',
        'payments' => 'fa-money-bill',
        'users' => 'fa-users',
        'roles' => 'fa-user-shield',
        'reports' => 'fa-chart-bar',
        'settings' => 'fa-cog',
        'system' => 'fa-server',
        'audit' => 'fa-clipboard-list',
        'notifications' => 'fa-bell',
        'ai' => 'fa-robot',
        'support' => 'fa-headset',
        'analytics' => 'fa-chart-pie'
    ];
    $parts = explode('.', $slug);
    return $icons[$parts[0]] ?? 'fa-shield-alt';
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="csrf-token" content="<?php echo htmlspecialchars(generateCSRFToken(), ENT_QUOTES, 'UTF-8'); ?>">
    <title>Roles & Permissions - <?php echo htmlspecialchars($branding['site_name']); ?></title>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css">
    <link rel="stylesheet" href="../../assets/css/main.css?v=8.0">
    <style>
        .setup-grid { display: grid; grid-template-columns: 280px 1fr; gap: 24px; margin-top: 20px; }
        .role-list { background: #fff; border-radius: 12px; border: 1px solid #e2e8f0; overflow: hidden; }
        .role-item { padding: 14px 20px; border-bottom: 1px solid #f1f5f9; cursor: pointer; transition: .2s; display: flex; align-items: center; justify-content: space-between; }
        .role-item:hover { background: #f8fafc; }
        .role-item.active { background: #fff7ed; border-left: 4px solid #FF7A00; }
        .role-item h4 { margin: 0; font-size: 14px; color: #1e293b; }
        .role-item p { margin: 2px 0 0; font-size: 11px; color: #64748b; }

        .perm-panel { background: #fff; border-radius: 12px; border: 1px solid #e2e8f0; padding: 24px; }
        .perm-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(240px, 1fr)); gap: 12px; margin-top: 15px; }
        .perm-card { 
            padding: 12px 16px; border: 1px solid #e2e8f0; border-radius: 10px; 
            display: flex; align-items: center; gap: 12px; cursor: pointer; transition: .2s;
        }
        .perm-card:hover { border-color: #cbd5e1; background: #f8fafc; }
        .perm-card.selected { border-color: #FF7A00; background: #fff7ed; }
        .perm-card input { display: none; }
        .perm-info h5 { margin: 0; font-size: 13px; color: #334155; }
        .perm-info p { margin: 2px 0 0; font-size: 10px; color: #94a3b8; }
        
        .perm-actions { margin-top: 24px; padding-top: 20px; border-top: 1px solid #f1f5f9; display: flex; gap: 12px; }
        
        .perm-category { margin-bottom: 20px; }
        .perm-category h4 { 
            display: flex; 
            align-items: center; 
            gap: 8px;
            padding: 8px 12px;
            background: #f8fafc;
            border-radius: 6px;
            margin: 20px 0 12px !important;
        }
        .perm-category h4::before {
            content: '';
            display: inline-block;
            width: 4px;
            height: 16px;
            background: #FF7A00;
            border-radius: 2px;
        }
        
        .role-badge { 
            display: inline-flex; 
            align-items: center; 
            padding: 4px 10px; 
            border-radius: 20px; 
            font-size: 11px; 
            font-weight: 600;
            text-transform: uppercase;
            letter-spacing: 0.5px;
        }
        .role-badge.admin { background: #fef3c7; color: #b45309; }
        .role-badge.staff { background: #dbeafe; color: #1d4ed8; }
        .role-badge.customer { background: #d1fae5; color: #047857; }
    </style>
</head>
<body>
    <?php include '../system/mobile-menu.php'; ?>
    <div class="app-container">
        <?php include '../system/sidebar.php'; ?>
        <div class="main-content">
            <div class="header">
                <h1><i class="fas fa-user-shield"></i> Roles & Permissions</h1>
                <p style="color:#64748b; margin-top:4px;">Define user roles and map their access privileges across the system.</p>
                <div style="display:flex; gap:10px; margin-top:12px; flex-wrap:wrap;">
                    <span class="role-badge admin"><i class="fas fa-crown"></i> Admin - Full Control</span>
                    <span class="role-badge staff"><i class="fas fa-user-tie"></i> Staff - Operations</span>
                    <span class="role-badge customer"><i class="fas fa-user"></i> Customer - Self-Service</span>
                </div>
                <div style="margin-top:15px; padding:12px 16px; background:#eff6ff; border-radius:8px; border-left:4px solid #3b82f6;">
                    <p style="margin:0; font-size:13px; color:#1e40af;">
                        <i class="fas fa-info-circle"></i> <strong>Note:</strong> "Standard User" role has been merged into "Customer". 
                        All new signups are automatically assigned as Customers. Select a role on the left to customize what they can do.
                    </p>
                </div>
            </div>

            <div class="setup-grid">
                <div class="role-list" id="roleList">
                    <div style="padding:15px; background:#f8fafc; border-bottom:1px solid #e2e8f0; font-weight:700; font-size:12px; text-transform:uppercase; color:#64748b; letter-spacing:0.5px;">User Roles</div>
                    <!-- Roles will be loaded here -->
                </div>

                <div class="perm-panel">
                    <div style="display:flex; justify-content:space-between; align-items:center;">
                        <h3 id="activeRoleName">Select a role to manage permissions</h3>
                        <div id="permStats" style="font-size:12px; color:#64748b;"></div>
                    </div>

                    <div class="perm-grid" id="permGrid">
                        <!-- Permissions will be loaded here -->
                    </div>

                    <div class="perm-actions" id="permActions" style="display:none;">
                        <button class="btn btn-primary" id="savePermsBtn"><i class="fas fa-save"></i> Save Changes</button>
                        <button class="btn btn-secondary" onclick="selectAllPerms(true)">Select All</button>
                        <button class="btn btn-secondary" onclick="selectAllPerms(false)">Deselect All</button>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <script src="https://code.jquery.com/jquery-3.7.1.min.js"></script>
    <script src="<?php echo BASE_URL; ?>assets/vendor/sweetalert2/sweetalert2.all.min.js"></script>
    <script>
        let currentRoleId = null;
        let allPermissions = [];

        function escapeHtml(str) {
            if (str === null || str === undefined) return '';
            return String(str).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;').replace(/'/g, '&#39;');
        }

        function loadRoles() {
            $.get('setup.php?action=getRoles', function(r) {
                if(r.success) {
                    let html = '';
                    r.data.forEach(role => {
                        const icon = role.role_slug === 'admin' ? 'fa-crown' : 
                                    role.role_slug === 'staff' ? 'fa-user-tie' : 'fa-user';
                        html += `
                            <div class="role-item" data-role-id="${parseInt(role.id, 10)}" data-role-name="${escapeHtml(role.role_name)}" id="role-${parseInt(role.id, 10)}">
                                <div>
                                    <h4><i class="fas ${icon}" style="margin-right:8px; color:#FF7A00;"></i>${escapeHtml(role.role_name)}</h4>
                                    <p>${escapeHtml(role.can_do || role.description)}</p>
                                </div>
                                <i class="fas fa-chevron-right" style="font-size:10px; color:#cbd5e1;"></i>
                            </div>
                        `;
                    });
                    $('#roleList').append(html);
                }
            });
        }

        function loadPermissions() {
            $.get('setup.php?action=getPermissions', function(r) {
                if(r.success) {
                    allPermissions = r.data;
                    
                    // Group permissions by category
                    const grouped = {};
                    r.data.forEach(p => {
                        if (!grouped[p.category]) grouped[p.category] = [];
                        grouped[p.category].push(p);
                    });
                    
                    // Generate HTML with sections
                    let html = '';
                    const categoryLabels = {
                        'dashboard': 'Dashboard Access',
                        'products': 'Products & Catalog',
                        'installments': 'Installment Plans',
                        'payments': 'Payments',
                        'users': 'User Management',
                        'roles': 'Role Management',
                        'reports': 'Reports & Analytics',
                        'settings': 'System Settings',
                        'system': 'System Operations',
                        'audit': 'Audit Logs',
                        'notifications': 'Notifications',
                        'ai': 'AI Features',
                        'support': 'Support & Help',
                        'analytics': 'Analytics'
                    };
                    
                    Object.keys(grouped).sort().forEach(cat => {
                        const label = categoryLabels[cat] || cat.charAt(0).toUpperCase() + cat.slice(1);
                        html += `<div class="perm-category"><h4 style="margin:20px 0 10px; color:#475569; font-size:12px; text-transform:uppercase; letter-spacing:0.5px;">${label}</h4><div class="perm-grid">`;
                        grouped[cat].forEach(p => {
                            html += `
                                <div class="perm-card" id="perm-${parseInt(p.id, 10)}" onclick="togglePerm(${parseInt(p.id, 10)})">
                                    <i class="fas ${escapeHtml(p.icon)}" style="color:#94a3b8; width:20px; text-align:center;"></i>
                                    <div class="perm-info">
                                        <h5>${escapeHtml(p.perm_name)}</h5>
                                        <p>${escapeHtml(p.perm_slug)}</p>
                                    </div>
                                    <input type="checkbox" value="${parseInt(p.id, 10)}" class="perm-check">
                                </div>
                            `;
                        });
                        html += '</div></div>';
                    });
                    
                    $('#permGrid').html(html);
                }
            });
        }

        function selectRole(id, name) {
            currentRoleId = id;
            $('.role-item').removeClass('active');
            $(`#role-${id}`).addClass('active');
            $('#activeRoleName').text(`Permissions for: ${name}`);
            $('#permActions').show();
            
            $('.perm-card').removeClass('selected').find('input').prop('checked', false);
            
            $.get(`setup.php?action=getRolePermissions&role_id=${id}`, function(r) {
                if(r.success) {
                    r.data.forEach(pid => {
                        $(`#perm-${pid}`).addClass('selected').find('input').prop('checked', true);
                    });
                    updateStats();
                }
            });
        }

        function togglePerm(id) {
            if(!currentRoleId) return;
            const $card = $(`#perm-${id}`);
            const $check = $card.find('input');
            const isChecked = !$check.prop('checked');
            
            $check.prop('checked', isChecked);
            $card.toggleClass('selected', isChecked);
            updateStats();
        }

        function selectAllPerms(check) {
            $('.perm-check').prop('checked', check);
            $('.perm-card').toggleClass('selected', check);
            updateStats();
        }

        function updateStats() {
            const total = allPermissions.length;
            const selected = $('.perm-check:checked').length;
            $('#permStats').text(`${selected} of ${total} permissions enabled`);
        }

        $('#savePermsBtn').click(function() {
            if(!currentRoleId) return;
            
            const pids = [];
            $('.perm-check:checked').each(function() { pids.push($(this).val()); });
            
            $(this).prop('disabled', true).html('<i class="fas fa-spinner fa-spin"></i> Saving...');
            
            $.post('setup.php?action=savePermissions', {
                role_id: currentRoleId,
                perm_ids: pids
            }, function(r) {
                $('#savePermsBtn').prop('disabled', false).html('<i class="fas fa-save"></i> Save Changes');
                if(r.success) {
                    Swal.fire({ toast: true, position: 'top-end', icon: 'success', title: r.message, showConfirmButton: false, timer: 3000 });
                } else {
                    Swal.fire('Error', r.message, 'error');
                }
            });
        });

        $(document).ready(function() {
            const csrfToken = $('meta[name="csrf-token"]').attr('content');
            if (csrfToken) {
                $.ajaxSetup({ headers: { 'X-CSRF-Token': csrfToken } });
            }
            $('#roleList').on('click', '.role-item', function() {
                selectRole(parseInt($(this).data('role-id'), 10), $(this).data('role-name') || '');
            });
            loadRoles();
            loadPermissions();
        });
    </script>
</body>
</html>
