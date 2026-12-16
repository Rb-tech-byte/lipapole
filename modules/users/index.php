<?php
/**
 * User Management Module — Clean Rewrite
 * Mobile-first, modern UI, full CUD for admin
 */

require_once '../../core/config.php';

use Core\Middleware\AuthMiddleware;
use Core\Middleware\OwnershipValidator;
use Core\Database;
use Core\Helpers\ErrorHelper;
use Core\Helpers\SecurityHelper;
use Core\Services\RBACService;
use Core\Services\ActivityLogService;

AuthMiddleware::requireAuth();

$username  = $_SESSION['username'];
$user_id   = (int)$_SESSION['user_id'];
$branding  = getSiteBranding();
if (!defined('ASSET_URL')) define('ASSET_URL', BASE_URL . 'assets/');

/* ─────────────────────────────────────────────────────────────────────────────
   SWITCH BACK (must run BEFORE users.view / admin permission checks)
───────────────────────────────────────────────────────────────────────────── */
if (isset($_GET['action']) && $_GET['action'] === 'switchBack') {
    header('Content-Type: application/json');
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
        http_response_code(405);
        echo json_encode(['success' => false, 'message' => 'POST method required']);
        exit();
    }
    SecurityHelper::requireValidCSRF();
    if (!isset($_SESSION['admin_original']) || !is_array($_SESSION['admin_original'])) {
        http_response_code(403);
        echo json_encode(['success' => false, 'message' => 'No active impersonation session']);
        exit();
    }
    $orig = $_SESSION['admin_original'];
    $impersonatedName = $_SESSION['username'] ?? 'unknown';
    session_regenerate_id(true);
    foreach (['user_id', 'username', 'full_name', 'role', 'role_id'] as $k) {
        $_SESSION[$k] = $orig[$k];
    }
    unset($_SESSION['admin_original']);
    $_SESSION['LAST_ACTIVITY'] = time();
    RBACService::loadUserPermissions((int)$orig['user_id']);
    ActivityLogService::logActivity((int)$orig['user_id'], (string)$orig['username'], 'Switch Back', "Ended impersonation of {$impersonatedName}");
    echo json_encode(['success' => true]);
    exit();
}

AuthMiddleware::requirePermission('users.view');

/* ─────────────────────────────────────────────────────────────────────────────
   AJAX HANDLER  (all ?action= requests)
───────────────────────────────────────────────────────────────────────────── */
if (isset($_GET['action'])) {
    header('Content-Type: application/json');
    $conn = getDBConnection();

    try {
        $act = $_GET['action'];
        $requirePostAndCsrf = function(): void {
            if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
                http_response_code(405);
                throw new \InvalidArgumentException('POST method required.');
            }
            SecurityHelper::requireValidCSRF();
        };
        $revokeUserSessions = function(int $targetId) use ($conn): void {
            if ($s1 = $conn->prepare("DELETE FROM user_sessions WHERE user_id = ?")) {
                $s1->bind_param("i", $targetId);
                $s1->execute();
                $s1->close();
            }
            if ($s2 = $conn->prepare("DELETE FROM remember_tokens WHERE user_id = ?")) {
                $s2->bind_param("i", $targetId);
                $s2->execute();
                $s2->close();
            }
        };

        /* ── helpers ── */
        $getRole = function(int $roleId) use ($conn): string {
            $s = $conn->prepare("SELECT role_slug FROM roles WHERE id=? LIMIT 1");
            $s->bind_param("i", $roleId);
            $s->execute();
            return $s->get_result()->fetch_assoc()['role_slug'] ?? '';
        };

        $checkUsername = function(string $uname, int $excludeId = 0) use ($conn): bool {
            $s = $conn->prepare("SELECT user_id FROM users WHERE username=? AND user_id!=? LIMIT 1");
            $s->bind_param("si", $uname, $excludeId);
            $s->execute();
            return $s->get_result()->num_rows > 0;
        };

        $checkEmail = function(string $email, int $excludeId = 0) use ($conn): bool {
            $s = $conn->prepare("SELECT user_id FROM users WHERE email=? AND user_id!=? LIMIT 1");
            $s->bind_param("si", $email, $excludeId);
            $s->execute();
            return $s->get_result()->num_rows > 0;
        };

        /* ════════════════════════════════════════════════════════════════════
           GET USERS LIST
        ════════════════════════════════════════════════════════════════════ */
        if ($act === 'getUsers') {
            $sql = "SELECT u.user_id AS id, u.username, u.full_name, u.email, u.phone,
                           u.role, u.role_id, u.department, u.is_active, u.created_at,
                           r.role_name
                    FROM users u
                    LEFT JOIN roles r ON u.role_id = r.id
                    ORDER BY u.user_id DESC";
            $res   = $conn->query($sql);
            $users = [];
            $total = $active = $admins = 0;
            while ($row = $res->fetch_assoc()) {
                $users[] = $row;
                $total++;
                if ($row['is_active']) $active++;
                if ($row['role'] === 'admin') $admins++;
            }
            echo json_encode(['success' => true, 'data' => $users,
                'stats' => ['total' => $total, 'active' => $active, 'admins' => $admins]]);
            exit();
        }

        /* ════════════════════════════════════════════════════════════════════
           CREATE USER
        ════════════════════════════════════════════════════════════════════ */
        if ($act === 'createUser') {
            $requirePostAndCsrf();
            AuthMiddleware::requirePermission('users.create');
            $uname = trim($_POST['username']   ?? '');
            $fname = trim($_POST['full_name']  ?? '');
            $email = trim($_POST['email']      ?? '');
            $phone = trim($_POST['phone']      ?? '');
            $dept  = trim($_POST['department'] ?? '');
            $pass  = $_POST['password']        ?? '';
            $rid   = (int)($_POST['role_id']   ?? 0);

            if (!preg_match('/^[a-zA-Z0-9_.-]{3,50}$/', $uname)) throw new \InvalidArgumentException('Username must be 3-50 valid characters.');
            if (!$fname)                                           throw new \InvalidArgumentException('Full name is required.');
            if (!$email || !filter_var($email, FILTER_VALIDATE_EMAIL)) throw new \InvalidArgumentException('Valid email is required.');
            if (strlen($pass) < 6 || strlen($pass) > 255)          throw new \InvalidArgumentException('Password must be 6-255 characters.');
            if ($checkUsername($uname))                            throw new \InvalidArgumentException("Username '$uname' is already taken.");
            if ($checkEmail($email))                               throw new \InvalidArgumentException("Email '$email' is already registered.");

            $slug = $getRole($rid);
            if ($slug === '') {
                throw new \InvalidArgumentException('Please select a valid role.');
            }
            if ($slug === 'admin' && !OwnershipValidator::isAdmin()) {
                http_response_code(403);
                throw new \InvalidArgumentException('Only administrators can create admin accounts.');
            }
            $enumRole = in_array($slug, ['admin', 'staff', 'customer', 'user'], true) ? $slug : 'staff';
            $hashed   = password_hash($pass, PASSWORD_DEFAULT);
            $stmt     = $conn->prepare(
                "INSERT INTO users (username, full_name, email, phone, password, role, role_id, department, is_active, created_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, 1, NOW())"
            );
            $stmt->bind_param("ssssssis", $uname, $fname, $email, $phone, $hashed, $enumRole, $rid, $dept);
            if (!$stmt->execute()) throw new Exception('Failed to create user: ' . $stmt->error);
            $stmt->close();

            ActivityLogService::logActivity($user_id, $username, 'User Created', "Created: $uname (Role: $enumRole)");
            echo json_encode(['success' => true, 'message' => "User '$uname' created successfully."]);
            exit();
        }

        /* ════════════════════════════════════════════════════════════════════
           UPDATE USER
        ════════════════════════════════════════════════════════════════════ */
        if ($act === 'updateUser') {
            $requirePostAndCsrf();
            AuthMiddleware::requirePermission('users.edit');
            $tid   = (int)($_POST['id']       ?? 0);
            $uname = trim($_POST['username']  ?? '');
            $fname = trim($_POST['full_name'] ?? '');
            $email = trim($_POST['email']     ?? '');
            $phone = trim($_POST['phone']     ?? '');
            $dept  = trim($_POST['department']?? '');
            $pass  = $_POST['password']       ?? '';
            $rid   = (int)($_POST['role_id']  ?? 0);
            $activ = ((int)($_POST['is_active'] ?? 1)) ? 1 : 0;

            if (!$tid)                                                     throw new \InvalidArgumentException('User ID missing.');
            if (!preg_match('/^[a-zA-Z0-9_.-]{3,50}$/', $uname))          throw new \InvalidArgumentException('Username must be 3-50 valid characters.');
            if (!$fname)                                                   throw new \InvalidArgumentException('Full name is required.');
            if (!$email || !filter_var($email, FILTER_VALIDATE_EMAIL))     throw new \InvalidArgumentException('Valid email is required.');
            if ($pass !== '' && (strlen($pass) < 6 || strlen($pass) > 255)) throw new \InvalidArgumentException('Password must be 6-255 characters.');
            if ($checkUsername($uname, $tid))                              throw new \InvalidArgumentException("Username '$uname' is already taken.");
            if ($checkEmail($email, $tid))                                 throw new \InvalidArgumentException("Email '$email' is registered to another account.");

            $curStmt = $conn->prepare("SELECT user_id, username, role, is_active FROM users WHERE user_id = ? LIMIT 1");
            $curStmt->bind_param("i", $tid);
            $curStmt->execute();
            $existing = $curStmt->get_result()->fetch_assoc();
            $curStmt->close();
            if (!$existing) throw new \InvalidArgumentException('User not found.');

            $slug = $getRole($rid);
            if ($slug === '') throw new \InvalidArgumentException('Please select a valid role.');
            $enumRole = in_array($slug, ['admin', 'staff', 'customer', 'user'], true) ? $slug : 'staff';

            if (($existing['role'] === 'admin' || $enumRole === 'admin') && !OwnershipValidator::isAdmin()) {
                http_response_code(403);
                throw new \InvalidArgumentException('Only administrators can modify or assign admin roles.');
            }
            if ($existing['username'] === 'admin') {
                if ($enumRole !== 'admin' || $activ !== 1 || $uname !== 'admin') {
                    throw new \InvalidArgumentException('The primary admin account cannot be renamed, demoted, or deactivated.');
                }
            }
            if ($tid === $user_id && $activ === 0) {
                throw new \InvalidArgumentException('You cannot deactivate your own active account.');
            }
            if ($existing['role'] === 'admin' && (int)$existing['is_active'] === 1 && ($enumRole !== 'admin' || $activ === 0)) {
                $admCnt = (int)($conn->query("SELECT COUNT(*) AS c FROM users WHERE role = 'admin' AND is_active = 1")->fetch_assoc()['c'] ?? 0);
                if ($admCnt <= 1) {
                    throw new \InvalidArgumentException('Cannot demote or deactivate the last active administrator.');
                }
            }

            if ($pass !== '') {
                $hashed = password_hash($pass, PASSWORD_DEFAULT);
                $stmt   = $conn->prepare(
                    "UPDATE users SET username=?, full_name=?, email=?, phone=?, password=?, role=?, role_id=?, department=?, is_active=? WHERE user_id=?"
                );
                $stmt->bind_param("ssssssisii", $uname, $fname, $email, $phone, $hashed, $enumRole, $rid, $dept, $activ, $tid);
            } else {
                $stmt = $conn->prepare(
                    "UPDATE users SET username=?, full_name=?, email=?, phone=?, role=?, role_id=?, department=?, is_active=? WHERE user_id=?"
                );
                $stmt->bind_param("sssssisii", $uname, $fname, $email, $phone, $enumRole, $rid, $dept, $activ, $tid);
            }
            if (!$stmt->execute()) throw new Exception('Update failed: ' . $stmt->error);
            $stmt->close();

            if ($pass !== '' || $activ === 0 || $enumRole !== $existing['role']) {
                $revokeUserSessions($tid);
            }

            ActivityLogService::logActivity($user_id, $username, 'User Updated', "Updated: $uname (ID: $tid)");
            echo json_encode(['success' => true, 'message' => "User '$uname' updated successfully."]);
            exit();
        }

        /* ════════════════════════════════════════════════════════════════════
           DELETE USER
        ════════════════════════════════════════════════════════════════════ */
        if ($act === 'deleteUser') {
            $requirePostAndCsrf();
            AuthMiddleware::requirePermission('users.delete');
            $tid = (int)($_POST['id'] ?? 0);
            if (!$tid) throw new \InvalidArgumentException('User ID required.');
            if ($tid === $user_id) throw new \InvalidArgumentException('You cannot delete your own account.');

            $curStmt = $conn->prepare("SELECT user_id, username, role, is_active FROM users WHERE user_id = ? LIMIT 1");
            $curStmt->bind_param("i", $tid);
            $curStmt->execute();
            $target = $curStmt->get_result()->fetch_assoc();
            $curStmt->close();
            if (!$target) throw new \InvalidArgumentException('User not found.');
            if ($target['username'] === 'admin') throw new \InvalidArgumentException('The primary admin account cannot be deleted.');
            if ($target['role'] === 'admin' && !OwnershipValidator::isAdmin()) {
                http_response_code(403);
                throw new \InvalidArgumentException('Only administrators can delete admin accounts.');
            }
            if ($target['role'] === 'admin' && (int)$target['is_active'] === 1) {
                $admCnt = (int)($conn->query("SELECT COUNT(*) AS c FROM users WHERE role = 'admin' AND is_active = 1")->fetch_assoc()['c'] ?? 0);
                if ($admCnt <= 1) {
                    throw new \InvalidArgumentException('Cannot delete the last active administrator.');
                }
            }

            $revokeUserSessions($tid);
            $stmt = $conn->prepare("DELETE FROM users WHERE user_id=? AND username != 'admin'");
            $stmt->bind_param("i", $tid);
            if (!$stmt->execute() || $stmt->affected_rows < 1) {
                $stmt->close();
                throw new Exception('Cannot delete this user (protected or referenced by records).');
            }
            $stmt->close();
            ActivityLogService::logActivity($user_id, $username, 'User Deleted', "Deleted user ID: $tid ({$target['username']})");
            echo json_encode(['success' => true, 'message' => 'User deleted.']);
            exit();
        }

        /* ════════════════════════════════════════════════════════════════════
           TOGGLE ACTIVE STATUS
        ════════════════════════════════════════════════════════════════════ */
        if ($act === 'toggleActive') {
            $requirePostAndCsrf();
            AuthMiddleware::requirePermission('users.edit');
            $tid    = (int)($_POST['id']        ?? 0);
            $status = ((int)($_POST['is_active'] ?? 0)) ? 1 : 0;
            if (!$tid) throw new \InvalidArgumentException('User ID required.');
            if ($tid === $user_id && $status === 0) throw new \InvalidArgumentException('You cannot deactivate your own account.');

            $curStmt = $conn->prepare("SELECT user_id, username, role, is_active FROM users WHERE user_id = ? LIMIT 1");
            $curStmt->bind_param("i", $tid);
            $curStmt->execute();
            $target = $curStmt->get_result()->fetch_assoc();
            $curStmt->close();
            if (!$target || $target['username'] === 'admin') {
                throw new \InvalidArgumentException('User is protected or not found.');
            }
            if ($target['role'] === 'admin' && !OwnershipValidator::isAdmin()) {
                http_response_code(403);
                throw new \InvalidArgumentException('Only administrators can change status of admin accounts.');
            }
            if ($status === 0 && $target['role'] === 'admin' && (int)$target['is_active'] === 1) {
                $admCnt = (int)($conn->query("SELECT COUNT(*) AS c FROM users WHERE role = 'admin' AND is_active = 1")->fetch_assoc()['c'] ?? 0);
                if ($admCnt <= 1) {
                    throw new \InvalidArgumentException('Cannot deactivate the last active administrator.');
                }
            }

            $stmt = $conn->prepare("UPDATE users SET is_active=? WHERE user_id=? AND username!='admin'");
            $stmt->bind_param("ii", $status, $tid);
            $stmt->execute();
            $stmt->close();
            if ($status === 0) {
                $revokeUserSessions($tid);
            }
            ActivityLogService::logActivity($user_id, $username, 'User Status Updated', "User #{$tid} is_active={$status}");
            echo json_encode(['success' => true]);
            exit();
        }

        /* ════════════════════════════════════════════════════════════════════
           LOGIN AS USER (Impersonate)
        ════════════════════════════════════════════════════════════════════ */
        if ($act === 'loginAs') {
            $requirePostAndCsrf();
            AuthMiddleware::requireAdmin();
            $tid = (int)($_POST['id'] ?? 0);
            if (!$tid || $tid === $user_id) throw new \InvalidArgumentException('Invalid target user.');
            $stmt = $conn->prepare("SELECT user_id, username, full_name, role, role_id FROM users WHERE user_id=? AND is_active=1");
            $stmt->bind_param("i", $tid);
            $stmt->execute();
            $target = $stmt->get_result()->fetch_assoc();
            $stmt->close();
            if (!$target) throw new \InvalidArgumentException('User not available.');

            session_regenerate_id(true);
            $_SESSION['admin_original'] = [
                'user_id'   => $user_id,
                'username'  => $username,
                'full_name' => $_SESSION['full_name'] ?? $username,
                'role'      => $_SESSION['role'],
                'role_id'   => $_SESSION['role_id'] ?? 0,
            ];
            $_SESSION['user_id']       = (int)$target['user_id'];
            $_SESSION['username']      = $target['username'];
            $_SESSION['full_name']     = $target['full_name'];
            $_SESSION['role']          = $target['role'];
            $_SESSION['role_id']       = (int)$target['role_id'];
            $_SESSION['LAST_ACTIVITY'] = time();
            RBACService::loadUserPermissions((int)$target['user_id']);
            ActivityLogService::logActivity($user_id, $username, 'User Impersonated', "Logged in as {$target['username']} (ID: {$tid})");
            echo json_encode(['success' => true]);
            exit();
        }

        throw new \InvalidArgumentException('Invalid action.');

    } catch (\InvalidArgumentException $e) {
        echo json_encode(['success' => false, 'message' => $e->getMessage()]);
    } catch (Exception $e) {
        echo json_encode(ErrorHelper::logAndRespond($e, 'User Management API'));
    }
    exit();
}

/* ─────────────────────────────────────────────────────────────────────────────
   RENDER ROLES for form select (server-side)
───────────────────────────────────────────────────────────────────────────── */
$conn_view    = getDBConnection();
$roles_result = $conn_view->query("SELECT id, role_name FROM roles ORDER BY id");
$roles_list   = [];
while ($r = $roles_result->fetch_assoc()) $roles_list[] = $r;

/* ─────────────────────────────────────────────────────────────────────────────
   PAGE SETUP → render via admin layout
───────────────────────────────────────────────────────────────────────────── */
$page_title    = 'User Management';
$breadcrumbs   = ['System' => null, 'Users' => null];
$header_actions = '
    <button class="um-btn um-btn-primary" id="btnNewUser">
        <i class="fas fa-user-plus"></i> <span>Add User</span>
    </button>
    <button class="um-btn um-btn-ghost" id="btnRefresh" title="Refresh">
        <i class="fas fa-sync-alt"></i>
    </button>
';

ob_start();
?>
<!-- ═══════════════════════════════════════════════════════════════════════════
     STYLES
═══════════════════════════════════════════════════════════════════════════ -->
<style>
/* ── Design Tokens ── */
:root {
    --um-orange:  #FF7A00;
    --um-navy:    #001f3f;
    --um-teal:    #0ea5e9;
    --um-green:   #10b981;
    --um-red:     #ef4444;
    --um-amber:   #f59e0b;
    --um-slate:   #64748b;
    --um-border:  rgba(0,0,0,0.07);
    --um-card:    rgba(255,255,255,0.72);
    --um-glass:   blur(18px);
    --um-radius:  18px;
    --um-shadow:  0 4px 24px rgba(0,0,0,0.07);
}

/* ── Base Button ── */
.um-btn {
    display:inline-flex; align-items:center; gap:8px;
    padding:10px 20px; border-radius:12px; border:none;
    font-weight:700; font-size:.88rem; cursor:pointer;
    transition:all .2s; white-space:nowrap;
}
.um-btn-primary { background:var(--um-orange); color:#fff; }
.um-btn-primary:hover { background:#e06a00; transform:translateY(-1px); box-shadow:0 6px 18px rgba(255,122,0,.35); }
.um-btn-ghost { background:rgba(0,0,0,0.06); color:#334155; }
.um-btn-ghost:hover { background:rgba(0,0,0,0.1); }
.um-btn-danger { background:var(--um-red); color:#fff; }
.um-btn-danger:hover { background:#dc2626; }
.um-btn-sm { padding:7px 14px; font-size:.82rem; border-radius:9px; }
.um-btn:disabled { opacity:.55; cursor:not-allowed; transform:none !important; }

/* ── Stats Row ── */
.um-stats {
    display:grid;
    grid-template-columns: repeat(auto-fit, minmax(150px, 1fr));
    gap:14px;
    margin-bottom:24px;
}
.um-stat {
    background:var(--um-card); backdrop-filter:var(--um-glass);
    border-radius:var(--um-radius); padding:18px 20px;
    border:1px solid rgba(255,255,255,0.8);
    box-shadow:var(--um-shadow);
    display:flex; align-items:center; gap:14px;
    transition:.25s;
}
.um-stat:hover { transform:translateY(-3px); box-shadow:0 10px 30px rgba(0,0,0,0.09); }
.um-stat-icon {
    width:46px; height:46px; border-radius:13px;
    display:flex; align-items:center; justify-content:center;
    font-size:1.25rem; color:#fff; flex-shrink:0;
}
.um-stat-num { font-size:1.7rem; font-weight:800; color:#1e293b; line-height:1; }
.um-stat-lbl { font-size:.75rem; color:var(--um-slate); font-weight:600; text-transform:uppercase; margin-top:2px; }

/* ── Toolbar ── */
.um-toolbar {
    display:flex; align-items:center; gap:12px; flex-wrap:wrap;
    margin-bottom:16px;
}
.um-search {
    flex:1; min-width:200px; max-width:320px;
    padding:10px 16px 10px 40px;
    border:1px solid var(--um-border); border-radius:12px;
    background:#f8fafc; font-size:.9rem; outline:none;
    transition:.2s;
}
.um-search:focus { border-color:var(--um-orange); background:#fff; box-shadow:0 0 0 3px rgba(255,122,0,.12); }
.um-search-wrap { position:relative; flex:1; min-width:200px; max-width:320px; }
.um-search-icon { position:absolute; left:13px; top:50%; transform:translateY(-50%); color:var(--um-slate); font-size:.9rem; }

.um-filter {
    padding:10px 14px; border:1px solid var(--um-border); border-radius:12px;
    background:#f8fafc; font-size:.88rem; outline:none; cursor:pointer;
    transition:.2s;
}
.um-filter:focus { border-color:var(--um-orange); }

/* ── Card Grid (mobile default) ── */
.um-grid {
    display:grid;
    grid-template-columns: 1fr;
    gap:14px;
}
@media(min-width:600px) { .um-grid { grid-template-columns: repeat(2, 1fr); } }
@media(min-width:960px) { .um-grid { grid-template-columns: repeat(3, 1fr); } }

/* ── User Card ── */
.um-card {
    background:var(--um-card); backdrop-filter:var(--um-glass);
    border-radius:var(--um-radius); border:1px solid rgba(255,255,255,0.8);
    box-shadow:var(--um-shadow); overflow:hidden;
    transition:.25s; position:relative;
    display:flex; flex-direction:column;
}
.um-card:hover { transform:translateY(-3px); box-shadow:0 14px 40px rgba(0,0,0,0.1); }

.um-card-header {
    padding:16px 18px 0;
    display:flex; align-items:flex-start; gap:13px;
}
.um-avatar {
    width:52px; height:52px; border-radius:50%; flex-shrink:0;
    display:flex; align-items:center; justify-content:center;
    font-size:1.25rem; font-weight:800; color:#fff;
}
.um-card-info { flex:1; min-width:0; }
.um-card-name { font-weight:700; color:#1e293b; font-size:1rem; white-space:nowrap; overflow:hidden; text-overflow:ellipsis; }
.um-card-username { font-size:.8rem; color:var(--um-slate); }
.um-card-email { font-size:.8rem; color:var(--um-slate); margin-top:2px; white-space:nowrap; overflow:hidden; text-overflow:ellipsis; }

.um-card-body { padding:14px 18px; flex:1; }
.um-meta-row { display:flex; justify-content:space-between; align-items:center; margin-bottom:8px; font-size:.82rem; }
.um-meta-label { color:var(--um-slate); font-weight:500; }

/* ── Role Badge ── */
.um-badge {
    display:inline-flex; align-items:center; gap:4px;
    padding:3px 10px; border-radius:20px;
    font-size:.72rem; font-weight:700; text-transform:uppercase; letter-spacing:.4px;
}
.badge-admin    { background:rgba(255,122,0,.12); color:#e06a00; }
.badge-staff    { background:rgba(14,165,233,.12); color:#0369a1; }
.badge-customer { background:rgba(100,116,139,.1); color:#475569; }
.badge-active   { background:rgba(16,185,129,.12); color:#059669; }
.badge-inactive { background:rgba(239,68,68,.1);   color:#dc2626; }

/* ── Status Toggle ── */
.um-toggle { position:relative; display:inline-block; width:40px; height:22px; }
.um-toggle input { opacity:0; width:0; height:0; }
.um-toggle-slider {
    position:absolute; inset:0; background:#cbd5e1; border-radius:22px;
    cursor:pointer; transition:.3s;
}
.um-toggle-slider::before {
    content:''; position:absolute; width:16px; height:16px;
    background:#fff; border-radius:50%; top:3px; left:3px;
    transition:.3s; box-shadow:0 1px 4px rgba(0,0,0,.2);
}
.um-toggle input:checked + .um-toggle-slider { background:var(--um-green); }
.um-toggle input:checked + .um-toggle-slider::before { transform:translateX(18px); }

/* ── Card Footer / Actions ── */
.um-card-footer {
    padding:12px 18px;
    border-top:1px solid var(--um-border);
    display:flex; gap:8px; justify-content:flex-end; align-items:center;
}
.um-icon-btn {
    width:34px; height:34px; border-radius:10px; border:none;
    display:flex; align-items:center; justify-content:center;
    cursor:pointer; transition:.2s; font-size:.85rem;
    background:rgba(0,0,0,0.05); color:#475569;
}
.um-icon-btn:hover { transform:translateY(-2px); }
.um-icon-btn.edit:hover   { background:var(--um-orange); color:#fff; }
.um-icon-btn.ghost:hover  { background:var(--um-teal); color:#fff; }
.um-icon-btn.danger:hover { background:var(--um-red); color:#fff; }
.um-icon-btn.amber:hover  { background:var(--um-amber); color:#fff; }

/* ── Progress Bar (filled %age) ── */
.um-progress { height:4px; background:#e2e8f0; border-radius:4px; margin-top:8px; overflow:hidden; }
.um-progress-bar { height:100%; border-radius:4px; background:linear-gradient(90deg,var(--um-orange),#ffb347); }

/* ── Empty State ── */
.um-empty {
    text-align:center; padding:60px 20px;
    color:var(--um-slate);
}
.um-empty i { font-size:3rem; margin-bottom:12px; opacity:.35; }
.um-empty p { font-size:1rem; font-weight:600; }

/* ── Modal Overlay ── */
.um-modal-overlay {
    position:fixed; inset:0; background:rgba(0,0,0,.45);
    backdrop-filter:blur(6px); z-index:9998;
    display:none; align-items:center; justify-content:center; padding:16px;
}
.um-modal-overlay.open { display:flex; }

/* ── Modal Box ── */
.um-modal {
    background:#fff; border-radius:24px;
    box-shadow:0 30px 80px rgba(0,0,0,.25);
    width:100%; max-width:580px;
    max-height:92vh; overflow-y:auto;
    animation:um-slideUp .25s ease;
}
@keyframes um-slideUp {
    from { opacity:0; transform:translateY(30px); }
    to   { opacity:1; transform:translateY(0); }
}
.um-modal-head {
    padding:22px 26px;
    background:linear-gradient(135deg, var(--um-navy), #003366);
    color:#fff; display:flex; justify-content:space-between; align-items:center;
    border-radius:24px 24px 0 0; position:sticky; top:0; z-index:1;
}
.um-modal-title { font-size:1.15rem; font-weight:800; display:flex; align-items:center; gap:10px; }
.um-modal-close {
    width:32px; height:32px; border-radius:50%; border:none;
    background:rgba(255,255,255,.15); color:#fff; cursor:pointer;
    display:flex; align-items:center; justify-content:center;
    font-size:1rem; transition:.2s;
}
.um-modal-close:hover { background:rgba(255,255,255,.3); }

.um-modal-body { padding:26px; }

/* ── Form Grid ── */
.um-form-grid {
    display:grid; gap:16px;
    grid-template-columns: 1fr;
}
@media(min-width:480px) { .um-form-grid { grid-template-columns:1fr 1fr; } }
.um-form-full { grid-column:1/-1; }

.um-field { display:flex; flex-direction:column; gap:6px; }
.um-field label { font-size:.83rem; font-weight:700; color:#475569; }
.um-field input,
.um-field select,
.um-field textarea {
    padding:11px 14px; border:1.5px solid #e2e8f0;
    border-radius:11px; font-size:.93rem; font-family:inherit;
    outline:none; transition:.2s; background:#f8fafc;
    color:#1e293b;
}
.um-field input:focus, .um-field select:focus {
    border-color:var(--um-orange); background:#fff;
    box-shadow:0 0 0 3px rgba(255,122,0,.12);
}
.um-field-hint { font-size:.76rem; color:var(--um-slate); }
.um-field-error { font-size:.76rem; color:var(--um-red); display:none; }

.um-modal-footer {
    padding:18px 26px;
    border-top:1px solid #f1f5f9;
    display:flex; justify-content:flex-end; gap:10px;
}

/* ── Shimmer Loading ── */
.um-shimmer {
    background:linear-gradient(90deg,#f1f5f9 25%,#e2e8f0 50%,#f1f5f9 75%);
    background-size:200% 100%; animation:shimmer 1.4s infinite;
    border-radius:12px; height:180px;
}
@keyframes shimmer { from{background-position:200% 0} to{background-position:-200% 0} }

/* ── Password strength indicator ── */
.um-pass-strength { height:3px; border-radius:3px; margin-top:6px; transition:.3s; }

/* ── Responsive header actions ── */
@media(max-width:480px) { .um-btn span { display:none; } }
</style>

<!-- ═══════════════════════════════════════════════════════════════════════════
     STAT CARDS
═══════════════════════════════════════════════════════════════════════════ -->
<div class="um-stats">
    <div class="um-stat">
        <div class="um-stat-icon" style="background:linear-gradient(135deg,#3b82f6,#1d4ed8)">
            <i class="fas fa-users"></i>
        </div>
        <div>
            <div class="um-stat-num" id="sTotal">—</div>
            <div class="um-stat-lbl">Total Users</div>
        </div>
    </div>
    <div class="um-stat">
        <div class="um-stat-icon" style="background:linear-gradient(135deg,#10b981,#059669)">
            <i class="fas fa-user-check"></i>
        </div>
        <div>
            <div class="um-stat-num" id="sActive">—</div>
            <div class="um-stat-lbl">Active</div>
        </div>
    </div>
    <div class="um-stat">
        <div class="um-stat-icon" style="background:linear-gradient(135deg,#FF7A00,#ffb347)">
            <i class="fas fa-user-shield"></i>
        </div>
        <div>
            <div class="um-stat-num" id="sAdmins">—</div>
            <div class="um-stat-lbl">Admins</div>
        </div>
    </div>
    <div class="um-stat">
        <div class="um-stat-icon" style="background:linear-gradient(135deg,#8b5cf6,#6d28d9)">
            <i class="fas fa-user-clock"></i>
        </div>
        <div>
            <div class="um-stat-num" id="sInactive">—</div>
            <div class="um-stat-lbl">Inactive</div>
        </div>
    </div>
</div>

<!-- ═══════════════════════════════════════════════════════════════════════════
     TOOLBAR
═══════════════════════════════════════════════════════════════════════════ -->
<div class="um-toolbar">
    <div class="um-search-wrap">
        <i class="fas fa-search um-search-icon"></i>
        <input type="text" class="um-search" id="umSearch" placeholder="Search name, email, username…">
    </div>
    <select class="um-filter" id="umRoleFilter">
        <option value="">All Roles</option>
        <?php foreach ($roles_list as $rl): ?>
        <option value="<?= htmlspecialchars($rl['role_name']) ?>">
            <?= htmlspecialchars($rl['role_name']) ?>
        </option>
        <?php endforeach; ?>
    </select>
    <select class="um-filter" id="umStatusFilter">
        <option value="">All Status</option>
        <option value="1">Active</option>
        <option value="0">Inactive</option>
    </select>
</div>

<!-- ═══════════════════════════════════════════════════════════════════════════
     USER CARDS GRID
═══════════════════════════════════════════════════════════════════════════ -->
<div class="um-grid" id="umGrid">
    <!-- Shimmer placeholders -->
    <div class="um-shimmer"></div>
    <div class="um-shimmer"></div>
    <div class="um-shimmer"></div>
    <div class="um-shimmer"></div>
    <div class="um-shimmer"></div>
    <div class="um-shimmer"></div>
</div>

<!-- ═══════════════════════════════════════════════════════════════════════════
     ADD / EDIT USER MODAL
═══════════════════════════════════════════════════════════════════════════ -->
<div class="um-modal-overlay" id="umModal">
    <div class="um-modal" role="dialog" aria-modal="true" aria-labelledby="umModalTitle">
        <div class="um-modal-head">
            <div class="um-modal-title" id="umModalTitle">
                <i class="fas fa-user-plus"></i>
                <span id="umModalLabel">Add New User</span>
            </div>
            <button class="um-modal-close" id="umModalClose" aria-label="Close">
                <i class="fas fa-times"></i>
            </button>
        </div>

        <form id="umForm" novalidate autocomplete="off">
            <input type="hidden" id="umUserId" name="id" value="">

            <div class="um-modal-body">
                <div class="um-form-grid">
                    <!-- Full Name -->
                    <div class="um-field">
                        <label for="umFullName">Full Name <span style="color:var(--um-red)">*</span></label>
                        <input type="text" id="umFullName" name="full_name" placeholder="e.g. Halima Mohamed" required>
                    </div>
                    <!-- Username -->
                    <div class="um-field">
                        <label for="umUsername">Username <span style="color:var(--um-red)">*</span></label>
                        <input type="text" id="umUsername" name="username" placeholder="e.g. halima123" required>
                    </div>
                    <!-- Email -->
                    <div class="um-field">
                        <label for="umEmail">Email Address <span style="color:var(--um-red)">*</span></label>
                        <input type="email" id="umEmail" name="email" placeholder="halima@example.com" required>
                    </div>
                    <!-- Phone -->
                    <div class="um-field">
                        <label for="umPhone">Phone Number</label>
                        <input type="text" id="umPhone" name="phone" placeholder="+255 7XX XXX XXX">
                    </div>
                    <!-- Role -->
                    <div class="um-field">
                        <label for="umRole">Role <span style="color:var(--um-red)">*</span></label>
                        <select id="umRole" name="role_id" required>
                            <?php foreach ($roles_list as $rl): ?>
                            <option value="<?= $rl['id'] ?>"><?= htmlspecialchars($rl['role_name']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <!-- Department -->
                    <div class="um-field">
                        <label for="umDept">Department / Branch</label>
                        <input type="text" id="umDept" name="department" placeholder="e.g. Finance">
                    </div>
                    <!-- Password -->
                    <div class="um-field um-form-full">
                        <label for="umPass">
                            Password <span style="color:var(--um-red)" id="umPassRequired">*</span>
                            <span id="umPassHint" style="color:var(--um-slate);font-weight:400;font-size:.76rem;display:none;">(leave blank to keep current)</span>
                        </label>
                        <input type="password" id="umPass" name="password" placeholder="Min. 6 characters" minlength="6" autocomplete="new-password">
                        <div class="um-pass-strength" id="umPassStrength" style="display:none;"></div>
                        <span class="um-field-hint" id="umPassHintText"></span>
                    </div>
                    <!-- Status (edit only) -->
                    <div class="um-field um-form-full" id="umStatusGroup" style="display:none;">
                        <label for="umStatus">Account Status</label>
                        <select id="umStatus" name="is_active">
                            <option value="1">Active</option>
                            <option value="0">Suspended</option>
                        </select>
                    </div>
                </div>
            </div>

            <div class="um-modal-footer">
                <button type="button" class="um-btn um-btn-ghost" id="umModalCancel">Cancel</button>
                <button type="submit" class="um-btn um-btn-primary" id="umSaveBtn">
                    <i class="fas fa-check"></i> <span id="umSaveBtnText">Create User</span>
                </button>
            </div>
        </form>
    </div>
</div>

<!-- ═══════════════════════════════════════════════════════════════════════════
     JAVASCRIPT
═══════════════════════════════════════════════════════════════════════════ -->
<script>
(function() {
    /* ── State ── */
    let allUsers = [];

    /* ── Avatar colors ── */
    const colors = [
        'linear-gradient(135deg,#FF7A00,#ffb347)',
        'linear-gradient(135deg,#3b82f6,#1d4ed8)',
        'linear-gradient(135deg,#10b981,#059669)',
        'linear-gradient(135deg,#8b5cf6,#6d28d9)',
        'linear-gradient(135deg,#f59e0b,#d97706)',
        'linear-gradient(135deg,#ef4444,#b91c1c)',
        'linear-gradient(135deg,#0ea5e9,#0369a1)',
    ];
    function avatarColor(str) {
        let h = 0;
        for (let i = 0; i < str.length; i++) h = str.charCodeAt(i) + ((h << 5) - h);
        return colors[Math.abs(h) % colors.length];
    }

    /* ── Escape HTML ── */
    function esc(s) {
        const d = document.createElement('div');
        d.appendChild(document.createTextNode(s || ''));
        return d.innerHTML;
    }

    /* ── Format date ── */
    function fmtDate(d) {
        if (!d) return '—';
        return new Date(d).toLocaleDateString('en-GB', { day:'numeric', month:'short', year:'numeric' });
    }

    /* ── Toast ── */
    function toast(msg, icon = 'success') {
        Swal.fire({ toast:true, position:'top-end', icon, title:msg, showConfirmButton:false, timer:3000, timerProgressBar:true });
    }

    /* ══════════════════════════════════════════════════════════════════════
       LOAD USERS
    ══════════════════════════════════════════════════════════════════════ */
    function loadUsers() {
        $.getJSON('?action=getUsers', function(r) {
            if (!r.success) { toast('Failed to load users', 'error'); return; }
            allUsers = r.data || [];
            // Stats
            document.getElementById('sTotal').textContent   = r.stats.total;
            document.getElementById('sActive').textContent  = r.stats.active;
            document.getElementById('sAdmins').textContent  = r.stats.admins;
            document.getElementById('sInactive').textContent = r.stats.total - r.stats.active;
            renderGrid(allUsers);
        }).fail(function() { toast('Server error loading users.', 'error'); });
    }

    /* ══════════════════════════════════════════════════════════════════════
       RENDER CARDS GRID
    ══════════════════════════════════════════════════════════════════════ */
    function renderGrid(users) {
        const grid = document.getElementById('umGrid');
        if (!users.length) {
            grid.innerHTML = `<div class="um-empty" style="grid-column:1/-1">
                <i class="fas fa-users-slash"></i>
                <p>No users found.</p>
            </div>`;
            return;
        }
        grid.innerHTML = users.map(u => {
            const initials = (u.full_name || u.username || 'U').charAt(0).toUpperCase();
            const bg       = avatarColor(u.username || u.full_name);
            const roleCls  = u.role === 'admin' ? 'badge-admin' : (u.role === 'staff' ? 'badge-staff' : 'badge-customer');
            const statusCls = u.is_active == 1 ? 'badge-active' : 'badge-inactive';
            const statusTxt = u.is_active == 1 ? 'Active' : 'Inactive';
            const joined    = fmtDate(u.created_at);
            const userData  = encodeURIComponent(JSON.stringify(u));

            return `<div class="um-card" data-id="${u.id}">
                <div class="um-card-header">
                    <div class="um-avatar" style="background:${bg}">${initials}</div>
                    <div class="um-card-info">
                        <div class="um-card-name">${esc(u.full_name)}</div>
                        <div class="um-card-username">@${esc(u.username)}</div>
                        <div class="um-card-email">${esc(u.email)}</div>
                    </div>
                </div>

                <div class="um-card-body">
                    <div class="um-meta-row">
                        <span class="um-meta-label"><i class="fas fa-shield-alt" style="width:14px"></i> Role</span>
                        <span class="um-badge ${roleCls}">${esc(u.role_name || u.role)}</span>
                    </div>
                    <div class="um-meta-row">
                        <span class="um-meta-label"><i class="fas fa-circle" style="width:14px;font-size:.6rem"></i> Status</span>
                        <span class="um-badge ${statusCls}">${statusTxt}</span>
                    </div>
                    ${u.department ? `<div class="um-meta-row">
                        <span class="um-meta-label"><i class="fas fa-building" style="width:14px"></i> Dept</span>
                        <span style="font-size:.82rem;color:#1e293b;font-weight:600">${esc(u.department)}</span>
                    </div>` : ''}
                    <div class="um-meta-row">
                        <span class="um-meta-label"><i class="fas fa-calendar" style="width:14px"></i> Joined</span>
                        <span style="font-size:.8rem;color:#475569">${joined}</span>
                    </div>

                    <!-- Toggle Active -->
                    <div style="display:flex;align-items:center;justify-content:space-between;margin-top:10px;padding-top:10px;border-top:1px solid rgba(0,0,0,0.06)">
                        <span style="font-size:.82rem;font-weight:600;color:var(--um-slate)">Account Active</span>
                        <label class="um-toggle" title="${u.username === 'admin' ? 'Protected account' : 'Toggle active'}">
                            <input type="checkbox" class="um-status-toggle" data-id="${u.id}"
                                ${u.is_active == 1 ? 'checked' : ''}
                                ${u.username === 'admin' ? 'disabled' : ''}>
                            <span class="um-toggle-slider"></span>
                        </label>
                    </div>
                </div>

                <div class="um-card-footer">
                    <button class="um-icon-btn edit" data-user="${userData}" title="Edit user">
                        <i class="fas fa-pen"></i>
                    </button>
                    <button class="um-icon-btn ghost um-login-as" data-id="${u.id}" title="Login as this user">
                        <i class="fas fa-sign-in-alt"></i>
                    </button>
                    <button class="um-icon-btn danger um-delete" data-id="${u.id}" data-name="${esc(u.full_name)}"
                        title="Delete user" ${u.username === 'admin' ? 'disabled style="opacity:.3"' : ''}>
                        <i class="fas fa-trash"></i>
                    </button>
                </div>
            </div>`;
        }).join('');

        /* Re-bind events */
        bindCardEvents();
    }

    /* ══════════════════════════════════════════════════════════════════════
       BIND CARD EVENTS
    ══════════════════════════════════════════════════════════════════════ */
    function bindCardEvents() {
        /* Edit */
        document.querySelectorAll('.um-icon-btn.edit').forEach(btn => {
            btn.addEventListener('click', function() {
                const u = JSON.parse(decodeURIComponent(this.dataset.user));
                openModal(u);
            });
        });

        /* Delete */
        document.querySelectorAll('.um-delete').forEach(btn => {
            btn.addEventListener('click', function() {
                const id = this.dataset.id, name = this.dataset.name;
                Swal.fire({
                    title: 'Delete User?',
                    html: `Remove <strong>${esc(name)}</strong>? This cannot be undone.`,
                    icon: 'warning', showCancelButton: true,
                    confirmButtonColor: '#ef4444', confirmButtonText: 'Yes, delete',
                    cancelButtonText: 'Cancel'
                }).then(res => {
                    if (!res.isConfirmed) return;
                    $.post('?action=deleteUser', { id }, function(r) {
                        if (r.success) { toast(r.message); loadUsers(); }
                        else toast(r.message, 'error');
                    }, 'json');
                });
            });
        });

        /* Toggle status */
        document.querySelectorAll('.um-status-toggle').forEach(chk => {
            chk.addEventListener('change', function() {
                const id = this.dataset.id, val = this.checked ? 1 : 0;
                $.post('?action=toggleActive', { id, is_active: val }, function(r) {
                    if (!r.success) { chk.checked = !chk.checked; toast('Failed to update status', 'error'); }
                    else loadUsers();
                }, 'json');
            });
        });

        /* Login As */
        document.querySelectorAll('.um-login-as').forEach(btn => {
            btn.addEventListener('click', function() {
                const id = this.dataset.id;
                Swal.fire({
                    title: 'Switch to this account?',
                    text: "You will be viewing the system as this user.",
                    icon: 'question', showCancelButton: true,
                    confirmButtonText: 'Yes, switch'
                }).then(res => {
                    if (!res.isConfirmed) return;
                    $.post('?action=loginAs', { id }, function(r) {
                        if (r.success) window.location.href = '../dashboard/';
                        else toast(r.message, 'error');
                    }, 'json');
                });
            });
        });
    }

    /* ══════════════════════════════════════════════════════════════════════
       SEARCH & FILTER
    ══════════════════════════════════════════════════════════════════════ */
    function applyFilters() {
        const q      = document.getElementById('umSearch').value.toLowerCase();
        const role   = document.getElementById('umRoleFilter').value.toLowerCase();
        const status = document.getElementById('umStatusFilter').value;

        const filtered = allUsers.filter(u => {
            const matchQ = !q || [u.full_name,u.username,u.email,u.phone,u.department]
                .some(f => (f||'').toLowerCase().includes(q));
            const matchR = !role || (u.role_name||u.role||'').toLowerCase().includes(role);
            const matchS = status === '' || String(u.is_active) === status;
            return matchQ && matchR && matchS;
        });
        renderGrid(filtered);
    }
    document.getElementById('umSearch').addEventListener('input', applyFilters);
    document.getElementById('umRoleFilter').addEventListener('change', applyFilters);
    document.getElementById('umStatusFilter').addEventListener('change', applyFilters);

    /* ══════════════════════════════════════════════════════════════════════
       MODAL — OPEN / CLOSE
    ══════════════════════════════════════════════════════════════════════ */
    function openModal(user = null) {
        const form    = document.getElementById('umForm');
        const isEdit  = !!user;

        form.reset();
        document.getElementById('umUserId').value = '';

        if (isEdit) {
            document.getElementById('umModalLabel').textContent = 'Edit User';
            document.querySelector('#umModalTitle i').className = 'fas fa-user-edit';
            document.getElementById('umUserId').value     = user.id;
            document.getElementById('umFullName').value   = user.full_name || '';
            document.getElementById('umUsername').value   = user.username  || '';
            document.getElementById('umEmail').value      = user.email     || '';
            document.getElementById('umPhone').value      = user.phone     || '';
            document.getElementById('umRole').value       = user.role_id   || '';
            document.getElementById('umDept').value       = user.department || '';
            document.getElementById('umStatus').value     = user.is_active ? '1' : '0';
            document.getElementById('umPassHint').style.display     = 'inline';
            document.getElementById('umPassRequired').style.display = 'none';
            document.getElementById('umStatusGroup').style.display  = 'block';
            document.getElementById('umPass').removeAttribute('required');
            document.getElementById('umSaveBtnText').textContent = 'Save Changes';
        } else {
            document.getElementById('umModalLabel').textContent = 'Add New User';
            document.querySelector('#umModalTitle i').className = 'fas fa-user-plus';
            document.getElementById('umPassHint').style.display     = 'none';
            document.getElementById('umPassRequired').style.display = 'inline';
            document.getElementById('umStatusGroup').style.display  = 'none';
            document.getElementById('umPass').setAttribute('required', true);
            document.getElementById('umSaveBtnText').textContent = 'Create User';
        }

        document.getElementById('umPassStrength').style.display = 'none';
        document.getElementById('umModal').classList.add('open');
        document.getElementById('umFullName').focus();
    }

    function closeModal() {
        document.getElementById('umModal').classList.remove('open');
    }

    document.getElementById('btnNewUser').addEventListener('click', () => openModal());
    document.getElementById('umModalClose').addEventListener('click', closeModal);
    document.getElementById('umModalCancel').addEventListener('click', closeModal);
    document.getElementById('umModal').addEventListener('click', function(e) {
        if (e.target === this) closeModal();
    });
    document.getElementById('btnRefresh').addEventListener('click', loadUsers);

    /* ── Password strength ── */
    document.getElementById('umPass').addEventListener('input', function() {
        const bar = document.getElementById('umPassStrength');
        const v   = this.value;
        if (!v) { bar.style.display = 'none'; return; }
        bar.style.display = 'block';
        let s = 0;
        if (v.length >= 6)  s++;
        if (v.length >= 10) s++;
        if (/[A-Z]/.test(v) && /[0-9]/.test(v)) s++;
        if (/[^a-zA-Z0-9]/.test(v)) s++;
        const cfg = [
            {w:'25%', c:'#ef4444'},
            {w:'50%', c:'#f59e0b'},
            {w:'75%', c:'#3b82f6'},
            {w:'100%',c:'#10b981'}
        ][s - 1] || {w:'20%',c:'#ef4444'};
        bar.style.width = cfg.w; bar.style.background = cfg.c;
    });

    /* ══════════════════════════════════════════════════════════════════════
       FORM SUBMIT (Create / Update)
    ══════════════════════════════════════════════════════════════════════ */
    document.getElementById('umForm').addEventListener('submit', function(e) {
        e.preventDefault();
        const isEdit  = !!document.getElementById('umUserId').value;
        const action  = isEdit ? 'updateUser' : 'createUser';
        const $btn    = document.getElementById('umSaveBtn');
        const $btnTxt = document.getElementById('umSaveBtnText');

        $btn.disabled   = true;
        $btnTxt.textContent = 'Saving…';

        $.ajax({
            url      : '?action=' + action,
            type     : 'POST',
            data     : $(this).serialize(),
            dataType : 'json',
            success  : function(r) {
                if (r.success) {
                    toast(r.message);
                    closeModal();
                    loadUsers();
                } else {
                    Swal.fire({ icon:'error', title:'Error', text: r.message });
                }
            },
            error : function(xhr) {
                Swal.fire({ icon:'error', title:'Server Error', text: xhr.statusText || 'Unexpected error' });
            },
            complete : function() {
                $btn.disabled = false;
                $btnTxt.textContent = isEdit ? 'Save Changes' : 'Create User';
            }
        });
    });

    /* ══════════════════════════════════════════════════════════════════════
       INIT
    ══════════════════════════════════════════════════════════════════════ */
    loadUsers();
})();
</script>

<?php
$content = ob_get_clean();
include CORE_PATH . 'layouts/admin.php';
?>
