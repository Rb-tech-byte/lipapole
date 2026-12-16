<?php
/**
 * Staff Management
 * Admin-only interface to create, edit, and deactivate staff accounts.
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

// Generate CSRF token for the form
$csrfToken = generateCSRFToken();

// Handle form submissions
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $csrf = $_POST['csrf_token'] ?? '';
    if (!\Core\Helpers\SecurityHelper::validateCSRFToken($csrf)) {
        $error = 'Invalid security token. Please refresh and try again.';
    } else {
        $action = $_POST['form_action'] ?? '';

        if ($action === 'create_staff') {
            $username  = trim($_POST['username'] ?? '');
            $email     = trim($_POST['email'] ?? '');
            $fullName  = trim($_POST['full_name'] ?? '');
            $password  = $_POST['password'] ?? '';
            $roleId    = (int)($_POST['role_id'] ?? 0);

            if (empty($username) || empty($email) || empty($fullName) || empty($password) || $roleId <= 0) {
                $error = 'All fields are required.';
            } elseif (!preg_match('/^[a-zA-Z0-9_.-]{3,50}$/', $username)) {
                $error = 'Username must be 3-50 valid characters (letters, numbers, ., _, -).';
            } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $error = 'Please enter a valid email address.';
            } elseif (strlen($password) < 6 || strlen($password) > 255) {
                $error = 'Password must be between 6 and 255 characters.';
            } else {
                // Validate selected role exists and is not admin/customer
                $roleStmt = $db->query("SELECT id, role_slug FROM roles WHERE id = ? LIMIT 1", [$roleId], "i");
                $roleRow = $roleStmt ? $roleStmt->fetch_assoc() : null;
                if (!$roleRow || in_array($roleRow['role_slug'], [Permissions::ROLE_ADMIN, Permissions::ROLE_CUSTOMER], true)) {
                    $error = 'Please select a valid staff role.';
                } else {
                    // Check uniqueness
                    $check = $db->query("SELECT user_id FROM users WHERE username = ? OR email = ?", [$username, $email], "ss");
                    if ($check->num_rows > 0) {
                        $error = 'Username or email already exists.';
                    } else {
                        $hash = password_hash($password, PASSWORD_DEFAULT);
                        $stmt = $conn->prepare("INSERT INTO users (username, email, full_name, password, role_id, role, is_active, created_at) VALUES (?, ?, ?, ?, ?, ?, 1, NOW())");
                        $roleSlug = Permissions::ROLE_STAFF;
                        $stmt->bind_param("ssssis", $username, $email, $fullName, $hash, $roleId, $roleSlug);
                        if ($stmt->execute()) {
                            $newUserId = $conn->insert_id;
                            \Core\Services\ActivityLogService::logActivity(
                                $_SESSION['user_id'],
                                $_SESSION['username'] ?? 'admin',
                                'Staff Account Created',
                                "Created staff account: {$username} (ID: {$newUserId}, Role ID: {$roleId})"
                            );
                            $message = 'Staff account created successfully.';
                        } else {
                            error_log('Failed to create staff account: ' . $conn->error);
                            $error = \Core\Helpers\ErrorHelper::getFriendlyDatabaseError($conn->error, 'Failed to create staff account.');
                        }
                        $stmt->close();
                    }
                }
            }
        }

        if ($action === 'toggle_status') {
            $userId = (int)($_POST['user_id'] ?? 0);
            $status = ((int)($_POST['is_active'] ?? 0)) ? 1 : 0;
            if ($userId <= 0 || $userId === (int)($_SESSION['user_id'] ?? 0)) {
                $error = 'Invalid staff member selected.';
            } else {
                $db->query("UPDATE users SET is_active = ? WHERE user_id = ? AND role = ?", [$status, $userId, Permissions::ROLE_STAFF], "iis");
                if ($status === 0) {
                    $db->query("DELETE FROM user_sessions WHERE user_id = ?", [$userId], "i");
                    $db->query("DELETE FROM remember_tokens WHERE user_id = ?", [$userId], "i");
                }
                \Core\Services\ActivityLogService::logActivity(
                    $_SESSION['user_id'],
                    $_SESSION['username'] ?? 'admin',
                    'Staff Status Updated',
                    "Updated staff ID {$userId} is_active={$status}"
                );
                $message = 'Staff status updated.';
            }
        }
    }
}

// Fetch staff accounts
$staffList = [];
$res = $db->query(
    "SELECT u.user_id, u.username, u.email, u.full_name, u.is_active, u.created_at, r.role_name 
     FROM users u 
     LEFT JOIN roles r ON u.role_id = r.id 
     WHERE u.role = ? 
     ORDER BY u.created_at DESC",
    [Permissions::ROLE_STAFF],
    "s"
);
while ($row = $res->fetch_assoc()) {
    $staffList[] = $row;
}

// Fetch roles for dropdown
$roles = RBACService::getAllRoles();

$page_title = 'Staff Management';
$current_page = 'staff';
$breadcrumbs = ['System' => null, 'Staff' => null];

// Capture content
ob_start();
?>

<div class="card">
    <div class="card-header">
        <h2><i class="fas fa-user-plus"></i> Create Staff Account</h2>
    </div>
    <div class="card-body">
        <?php if ($message): ?>
            <div class="alert alert-success"><i class="fas fa-check-circle"></i> <?= htmlspecialchars($message) ?></div>
        <?php endif; ?>
        <?php if ($error): ?>
            <div class="alert alert-danger"><i class="fas fa-exclamation-circle"></i> <?= htmlspecialchars($error) ?></div>
        <?php endif; ?>

        <form method="POST">
            <input type="hidden" name="csrf_token" value="<?= $csrfToken ?>">
            <input type="hidden" name="form_action" value="create_staff">
            <div class="grid-2">
                <div>
                    <label>Username</label>
                    <input type="text" name="username" class="form-control" placeholder="e.g. jdoe" required>
                </div>
                <div>
                    <label>Email</label>
                    <input type="email" name="email" class="form-control" placeholder="staff@example.com" required>
                </div>
                <div>
                    <label>Full Name</label>
                    <input type="text" name="full_name" class="form-control" placeholder="John Doe" required>
                </div>
                <div>
                    <label>Role</label>
                    <select name="role_id" class="form-control" required>
                        <option value="">Select Role</option>
                        <?php foreach ($roles as $r): ?>
                            <?php if (in_array($r['role_slug'], [Permissions::ROLE_ADMIN, Permissions::ROLE_CUSTOMER], true)) continue; ?>
                            <option value="<?= (int)$r['id'] ?>"><?= htmlspecialchars($r['role_name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
            </div>
            <div style="margin-top:12px;">
                <label>Password</label>
                <input type="password" name="password" class="form-control" required minlength="6">
            </div>
            <button type="submit" class="btn btn-primary" style="margin-top:16px;">
                <i class="fas fa-save"></i> Create Staff Account
            </button>
        </form>
    </div>
</div>

<div class="card" style="margin-top:24px;">
    <div class="card-header" style="display:flex; justify-content:space-between; align-items:center;">
        <h2><i class="fas fa-users"></i> Staff Accounts</h2>
        <a href="rbac.php" class="btn btn-secondary btn-sm"><i class="fas fa-shield-alt"></i> Manage RBAC</a>
    </div>
    <div class="card-body">
        <div class="table-responsive">
            <table class="table">
                <thead>
                    <tr>
                        <th>Name</th>
                        <th>Username</th>
                        <th>Email</th>
                        <th>Role</th>
                        <th>Status</th>
                        <th>Created</th>
                        <th style="text-align:right;">Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($staffList as $s): ?>
                    <tr>
                        <td><strong><?= htmlspecialchars($s['full_name']) ?></strong></td>
                        <td><?= htmlspecialchars($s['username']) ?></td>
                        <td><?= htmlspecialchars($s['email']) ?></td>
                        <td><span class="badge badge-info"><?= htmlspecialchars($s['role_name'] ?? 'N/A') ?></span></td>
                        <td>
                            <span class="status-pill <?= $s['is_active'] ? 'status-active' : 'status-pending' ?>">
                                <?= $s['is_active'] ? 'Active' : 'Inactive' ?>
                            </span>
                        </td>
                        <td><?= date('M d, Y', strtotime($s['created_at'])) ?></td>
                        <td style="text-align:right;">
                            <form method="POST" style="display:inline;">
                                <input type="hidden" name="csrf_token" value="<?= $csrfToken ?>">
                                <input type="hidden" name="form_action" value="toggle_status">
                                <input type="hidden" name="user_id" value="<?= (int)$s['user_id'] ?>">
                                <input type="hidden" name="is_active" value="<?= $s['is_active'] ? '0' : '1' ?>">
                                <button type="submit" class="btn <?= $s['is_active'] ? 'btn-danger' : 'btn-success' ?> btn-sm" style="min-width:100px;">
                                    <?= $s['is_active'] ? '<i class="fas fa-user-slash"></i> Deactivate' : '<i class="fas fa-user-check"></i> Activate' ?>
                                </button>
                            </form>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                    <?php if (empty($staffList)): ?>
                    <tr><td colspan="7" style="text-align:center;color:#888;padding:40px;">No staff accounts found.</td></tr>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<?php
$content = ob_get_clean();
include CORE_PATH . 'layouts/admin.php';
?>
