<?php
/**
 * RBAC Configuration Panel
 * Admin-only interface to manage roles and assign permissions.
 */

require_once '../../core/config.php';

use Core\Middleware\AuthMiddleware;
use Core\Permissions;
use Core\Services\RBACService;
use Core\Http\Response;

AuthMiddleware::requireAdmin();

$db = \Core\Database::getInstance();
$conn = $db->getConnection();

$message = $_SESSION['_flash_success'] ?? '';
$error   = $_SESSION['_flash_error'] ?? '';
unset($_SESSION['_flash_success'], $_SESSION['_flash_error']);

// Generate CSRF token
$csrfToken = generateCSRFToken();

// Handle permission toggles
$isAjax = strtolower($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'xmlhttprequest'
    || strpos($_SERVER['HTTP_ACCEPT'] ?? '', 'application/json') !== false;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $csrf = $_POST['csrf_token'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
    if (!\Core\Helpers\SecurityHelper::validateCSRFToken($csrf)) {
        $error = 'Invalid security token.';
        if ($isAjax) {
            header('Content-Type: application/json');
            http_response_code(403);
            echo json_encode(['success' => false, 'message' => $error]);
            exit();
        }
    } else {
        $roleId  = (int)($_POST['role_id'] ?? 0);
        $permId  = (int)($_POST['perm_id'] ?? 0);
        $checked = (int)($_POST['checked'] ?? 0);

        $roleRow = $roleId > 0 ? ($db->query("SELECT id, role_slug, role_name FROM roles WHERE id = ? LIMIT 1", [$roleId], "i")->fetch_assoc() ?: null) : null;

        if (!$roleRow || $permId <= 0) {
            $error = 'Invalid role or permission ID.';
        } elseif ($roleRow['role_slug'] === Permissions::ROLE_ADMIN) {
            $error = 'Admin role permissions cannot be modified.';
        } else {
            if ($checked) {
                $db->query("INSERT IGNORE INTO role_permissions (role_id, perm_id) VALUES (?, ?)", [$roleId, $permId], "ii");
            } else {
                $db->query("DELETE FROM role_permissions WHERE role_id = ? AND perm_id = ?", [$roleId, $permId], "ii");
            }

            // Force affected non-admin users to re-authenticate so new permissions take effect safely
            $db->query("UPDATE user_sessions SET force_logout = 1 WHERE user_id IN (SELECT user_id FROM users WHERE role_id = ?) AND user_id != ?", [$roleId, (int)($_SESSION['user_id'] ?? 0)], "ii");
            if ((int)($_SESSION['role_id'] ?? 0) === $roleId) {
                RBACService::loadUserPermissions((int)$_SESSION['user_id']);
            }

            \Core\Services\ActivityLogService::logActivity(
                (int)($_SESSION['user_id'] ?? 0),
                $_SESSION['username'] ?? 'admin',
                'RBAC Updated',
                ($checked ? 'Granted' : 'Revoked') . " permission #{$permId} on role {$roleRow['role_name']} (#{$roleId})"
            );
            $message = 'Permissions updated successfully.';
        }

        if ($isAjax) {
            header('Content-Type: application/json');
            echo json_encode(['success' => empty($error), 'message' => $error ?: $message]);
            exit();
        }
    }
}

// Get all roles and permissions
$roles = RBACService::getAllRoles();
$allPerms = RBACService::getAllPermissions();
$permGroups = Permissions::getPermissionGroups();

// Build a map of role -> [perm_id => true]
$rolePerms = [];
$res = $db->query("SELECT role_id, perm_id FROM role_permissions");
while ($row = $res->fetch_assoc()) {
    $rolePerms[$row['role_id']][$row['perm_id']] = true;
}

$page_title = 'RBAC Configuration';
$current_page = 'staff';
$breadcrumbs = ['System' => null, 'Staff' => null, 'RBAC' => null];

// Capture content
ob_start();
?>

<div class="card">
    <div class="card-header">
        <h2><i class="fas fa-shield-alt"></i> Role-Based Access Control</h2>
    </div>
    <div class="card-body">
        <?php if ($message): ?>
            <div class="alert alert-success"><i class="fas fa-check-circle"></i> <?= htmlspecialchars($message) ?></div>
        <?php endif; ?>
        <?php if ($error): ?>
            <div class="alert alert-danger"><i class="fas fa-exclamation-circle"></i> <?= htmlspecialchars($error) ?></div>
        <?php endif; ?>

        <div class="alert alert-info" style="background: rgba(41, 128, 185, 0.1); border: 1px solid #2980b9; color: #2980b9;">
            <i class="fas fa-info-circle"></i> <strong>Note:</strong> Admin role implicitly has all permissions. Customer role permissions are managed via system defaults.
        </div>

        <div class="table-responsive" style="margin-top:20px;">
            <table class="table table-hover">
                <thead>
                    <tr>
                        <th style="width: 300px;">Permission Name</th>
                        <?php foreach ($roles as $r): ?>
                            <th style="text-align:center;"><?= htmlspecialchars($r['role_name']) ?></th>
                        <?php endforeach; ?>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($permGroups as $groupName => $perms): ?>
                        <tr class="table-group-header">
                            <td colspan="<?= count($roles) + 1 ?>" style="background: #f8f9fa; font-weight: 800; color: #1e293b; padding: 15px;">
                                <i class="fas fa-folder-open"></i> <?= htmlspecialchars($groupName) ?>
                            </td>
                        </tr>
                        <?php foreach ($perms as $permSlug => $permLabel): ?>
                            <?php
                            $permRow = null;
                            foreach ($allPerms as $p) {
                                if ($p['perm_slug'] === $permSlug) { $permRow = $p; break; }
                            }
                            if (!$permRow) continue;
                            ?>
                            <tr>
                                <td>
                                    <div style="font-weight:600; color:#334155;"><?= htmlspecialchars($permLabel) ?></div>
                                    <div style="font-size:0.75rem; color:#64748b; font-family:monospace;"><?= htmlspecialchars($permSlug) ?></div>
                                </td>
                                <?php foreach ($roles as $r): ?>
                                    <?php
                                    $isAdminRole = $r['role_slug'] === Permissions::ROLE_ADMIN;
                                    $hasPerm = isset($rolePerms[$r['id']][$permRow['id']]) || $isAdminRole;
                                    ?>
                                    <td style="text-align:center; vertical-align:middle;">
                                        <?php if ($isAdminRole): ?>
                                            <div class="custom-checkbox-static checked">
                                                <i class="fas fa-check-square" style="color:#22c55e; font-size:1.2rem;"></i>
                                            </div>
                                        <?php else: ?>
                                            <label class="switch">
                                                <input type="checkbox" 
                                                       class="perm-toggle" 
                                                       data-role="<?= (int)$r['id'] ?>" 
                                                       data-perm="<?= (int)$permRow['id'] ?>" 
                                                       <?= $hasPerm ? 'checked' : '' ?>>
                                                <span class="slider round"></span>
                                            </label>
                                        <?php endif; ?>
                                    </td>
                                <?php endforeach; ?>
                            </tr>
                        <?php endforeach; ?>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<style>
/* Custom Toggle Switch for RBAC */
.switch { position: relative; display: inline-block; width: 44px; height: 22px; }
.switch input { opacity: 0; width: 0; height: 0; }
.slider { position: absolute; cursor: pointer; top: 0; left: 0; right: 0; bottom: 0; background-color: #cbd5e1; transition: .4s; border-radius: 34px; }
.slider:before { position: absolute; content: ""; height: 16px; width: 16px; left: 3px; bottom: 3px; background-color: white; transition: .4s; border-radius: 50%; }
input:checked + .slider { background-color: #2563eb; }
input:focus + .slider { box-shadow: 0 0 1px #2563eb; }
input:checked + .slider:before { transform: translateX(22px); }

.table-hover tbody tr:hover { background-color: rgba(37, 99, 235, 0.02); }
</style>

<script>
document.querySelectorAll('.perm-toggle').forEach(function(chk) {
    chk.addEventListener('change', function() {
        const roleId = this.dataset.role;
        const permId = this.dataset.perm;
        const checked = this.checked ? 1 : 0;
        const formData = new FormData();
        formData.append('csrf_token', '<?= $csrfToken ?>');
        formData.append('role_id', roleId);
        formData.append('perm_id', permId);
        formData.append('checked', checked);

        // Visual feedback
        const parent = this.closest('td');
        parent.style.opacity = '0.5';

        fetch('', {
            method: 'POST',
            headers: { 'X-Requested-With': 'XMLHttpRequest' },
            body: formData
        })
            .then(r => r.json())
            .then(data => {
                parent.style.opacity = '1';
                if (!data.success) {
                    alert(data.message || 'Failed to update permission.');
                    this.checked = !this.checked;
                }
            })
            .catch(() => {
                alert('Failed to update permission. Please refresh.');
                this.checked = !this.checked;
                parent.style.opacity = '1';
            });
    });
});
</script>

<?php
$content = ob_get_clean();
include CORE_PATH . 'layouts/admin.php';
?>
