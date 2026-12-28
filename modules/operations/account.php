<?php
require_once '../../core/config.php';

// Check if user is logged in
use Core\Middleware\AuthMiddleware;
use Core\Helpers\SecurityHelper;
use Core\Services\ThemeService;
use Core\Services\UploadService;

AuthMiddleware::requireAuth();

// Check session timeout
$username = $_SESSION['username'];
$user_id = (int)$_SESSION['user_id'];
$full_name = isset($_SESSION['full_name']) ? $_SESSION['full_name'] : $username;
$current_page = 'account';
$branding = getSiteBranding();
$site_name = htmlspecialchars((string)($branding['site_name'] ?? 'Lipa'), ENT_QUOTES, 'UTF-8');

// Handle AJAX requests
if (isset($_GET['action'])) {
    header('Content-Type: application/json');

    try {
        $conn = getDBConnection();

        switch ($_GET['action']) {
            case 'getAccountInfo':
                $stmt = $conn->prepare("SELECT user_id, username, full_name, email, phone, role, department, profile_image, created_at, last_login, login_count, theme_primary, theme_secondary, theme_accent, theme_mode FROM users WHERE user_id = ?");
                $stmt->bind_param("i", $user_id);
                $stmt->execute();
                $result = $stmt->get_result();

                if ($result->num_rows == 1) {
                    $user = $result->fetch_assoc();
                    $allowUserUploads = getSetting('allow_user_profile_uploads', '1') === '1';

                    echo json_encode([
                        'success' => true,
                        'data' => [
                            'id' => $user['user_id'],
                            'username' => $user['username'],
                            'full_name' => $user['full_name'],
                            'email' => $user['email'],
                            'phone' => $user['phone'] ?? '',
                            'role' => $user['role'],
                            'department' => $user['department'] ?? '',
                            'profile_image' => $user['profile_image'],
                            'created_at' => date('M d, Y H:i:s', strtotime($user['created_at'])),
                            'last_login' => $user['last_login'] ? date('M d, Y H:i', strtotime($user['last_login'])) : 'Never',
                            'login_count' => (int)($user['login_count'] ?? 0),
                            'allow_user_uploads' => $allowUserUploads,
                            'theme_primary' => $user['theme_primary'] ?? '#111111',
                            'theme_secondary' => $user['theme_secondary'] ?? '#FF9F1A',
                            'theme_accent' => $user['theme_accent'] ?? '#FF7A00',
                            'theme_mode' => $user['theme_mode'] ?? 'light'
                        ]
                    ]);
                } else {
                    echo json_encode(['success' => false, 'message' => 'User not found']);
                }

                $stmt->close();
                exit();

            case 'saveTheme':
                if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
                    echo json_encode(['success' => false, 'message' => 'Invalid request method']);
                    exit();
                }
                SecurityHelper::requireValidCSRF();

                $theme_primary = isset($_POST['theme_primary']) ? trim($_POST['theme_primary']) : '#111111';
                $theme_secondary = isset($_POST['theme_secondary']) ? trim($_POST['theme_secondary']) : '#FF9F1A';
                $theme_accent = isset($_POST['theme_accent']) ? trim($_POST['theme_accent']) : '#FF7A00';
                $theme_mode = isset($_POST['theme_mode']) ? trim($_POST['theme_mode']) : 'light';

                // Validate hex colors
                $color_pattern = '/^#[0-9A-Fa-f]{6}$/';
                if (!preg_match($color_pattern, $theme_primary) ||
                    !preg_match($color_pattern, $theme_secondary) ||
                    !preg_match($color_pattern, $theme_accent)) {
                    echo json_encode(['success' => false, 'message' => 'Invalid color format. Use hex colors like #111111']);
                    exit();
                }

                // Validate theme mode
                if (!in_array($theme_mode, ['light', 'dark'])) {
                    $theme_mode = 'light';
                }

                $result = ThemeService::setUserTheme($user_id, $theme_primary, $theme_secondary, $theme_accent, $theme_mode);

                if ($result) {
                    logActivity($user_id, $username, 'Theme Updated', "Updated UI colors: Primary=$theme_primary, Secondary=$theme_secondary, Accent=$theme_accent, Mode=$theme_mode");
                    echo json_encode(['success' => true, 'message' => 'Theme settings saved successfully']);
                } else {
                    echo json_encode(['success' => false, 'message' => 'Failed to save theme settings']);
                }
                exit();

            case 'resetTheme':
                if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
                    echo json_encode(['success' => false, 'message' => 'Invalid request method']);
                    exit();
                }
                SecurityHelper::requireValidCSRF();
                $result = ThemeService::setUserTheme($user_id, '#111111', '#FF9F1A', '#FF7A00', 'light');

                if ($result) {
                    logActivity($user_id, $username, 'Theme Reset', 'Reset UI colors to default');
                    echo json_encode(['success' => true, 'message' => 'Theme reset to default']);
                } else {
                    echo json_encode(['success' => false, 'message' => 'Failed to reset theme']);
                }
                exit();

            case 'updateProfile':
                if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
                    echo json_encode(['success' => false, 'message' => 'Invalid request method']);
                    exit();
                }
                SecurityHelper::requireValidCSRF();

                $newUsername = isset($_POST['username']) ? trim($_POST['username']) : '';
                $newFullName = isset($_POST['full_name']) ? trim($_POST['full_name']) : '';
                $email = isset($_POST['email']) ? trim($_POST['email']) : '';
                $phone = isset($_POST['phone']) ? trim($_POST['phone']) : '';

                // Validate inputs
                if (empty($newUsername) || empty($newFullName) || empty($email)) {
                    echo json_encode(['success' => false, 'message' => 'Username, full name and email are required']);
                    exit();
                }

                $newUsername = validateUsername($newUsername);
                if ($newUsername === false) {
                    echo json_encode(['success' => false, 'message' => 'Invalid username format. Use 3-50 alphanumeric characters.']);
                    exit();
                }

                if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
                    echo json_encode(['success' => false, 'message' => 'Invalid email format']);
                    exit();
                }

                // Check if username is already taken by another user
                $stmt = $conn->prepare("SELECT user_id FROM users WHERE username = ? AND user_id != ?");
                $stmt->bind_param("si", $newUsername, $user_id);
                $stmt->execute();
                $result = $stmt->get_result();

                if ($result->num_rows > 0) {
                    $stmt->close();
                    echo json_encode(['success' => false, 'message' => 'Username already taken']);
                    exit();
                }
                $stmt->close();

                // Check if email is already taken by another user
                $stmt = $conn->prepare("SELECT user_id FROM users WHERE email = ? AND user_id != ?");
                $stmt->bind_param("si", $email, $user_id);
                $stmt->execute();
                if ($stmt->get_result()->num_rows > 0) {
                    $stmt->close();
                    echo json_encode(['success' => false, 'message' => 'Email already in use']);
                    exit();
                }
                $stmt->close();

                // Update profile
                $phoneVal = !empty($phone) ? $phone : null;
                $stmt = $conn->prepare("UPDATE users SET username = ?, full_name = ?, email = ?, phone = ? WHERE user_id = ?");
                $stmt->bind_param("ssssi", $newUsername, $newFullName, $email, $phoneVal, $user_id);

                if ($stmt->execute()) {
                    // Update session
                    $_SESSION['username'] = $newUsername;
                    $_SESSION['full_name'] = $newFullName;

                    // Log activity
                    logActivity($user_id, $newUsername, 'Profile Updated', 'Updated profile information');

                    $stmt->close();

                    echo json_encode(['success' => true, 'message' => 'Profile updated successfully', 'new_username' => $newUsername]);
                } else {
                    $stmt->close();
                    echo json_encode(['success' => false, 'message' => 'Failed to update profile']);
                }
                exit();

            case 'changePassword':
                if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
                    echo json_encode(['success' => false, 'message' => 'Invalid request method']);
                    exit();
                }
                SecurityHelper::requireValidCSRF();

                $currentPassword = isset($_POST['current_password']) ? $_POST['current_password'] : '';
                $newPassword = isset($_POST['new_password']) ? $_POST['new_password'] : '';
                $confirmPassword = isset($_POST['confirm_password']) ? $_POST['confirm_password'] : '';

                // Validate inputs
                if (empty($currentPassword) || empty($newPassword) || empty($confirmPassword)) {
                    echo json_encode(['success' => false, 'message' => 'All fields are required']);
                    exit();
                }

                if ($newPassword !== $confirmPassword) {
                    echo json_encode(['success' => false, 'message' => 'New passwords do not match']);
                    exit();
                }

                $newPassword = validatePassword($newPassword);
                if ($newPassword === false) {
                    echo json_encode(['success' => false, 'message' => 'Password must be 6-255 characters']);
                    exit();
                }

                // Verify current password
                $stmt = $conn->prepare("SELECT password FROM users WHERE user_id = ?");
                $stmt->bind_param("i", $user_id);
                $stmt->execute();
                $result = $stmt->get_result();

                if ($result->num_rows == 1) {
                    $user = $result->fetch_assoc();

                    if (!password_verify($currentPassword, $user['password'])) {
                        $stmt->close();
                        echo json_encode(['success' => false, 'message' => 'Current password is incorrect']);
                        exit();
                    }
                } else {
                    $stmt->close();
                    echo json_encode(['success' => false, 'message' => 'User not found']);
                    exit();
                }
                $stmt->close();

                // Update password
                $hashedPassword = password_hash($newPassword, PASSWORD_DEFAULT);
                $stmt = $conn->prepare("UPDATE users SET password = ? WHERE user_id = ?");
                $stmt->bind_param("si", $hashedPassword, $user_id);

                if ($stmt->execute()) {
                    $stmt->close();

                    // Revoke other active sessions & remember-me tokens on password change
                    $curSid = session_id();
                    if ($s1 = $conn->prepare("DELETE FROM user_sessions WHERE user_id = ? AND session_id != ?")) {
                        $s1->bind_param("is", $user_id, $curSid);
                        $s1->execute();
                        $s1->close();
                    }
                    if ($s2 = $conn->prepare("DELETE FROM remember_tokens WHERE user_id = ?")) {
                        $s2->bind_param("i", $user_id);
                        $s2->execute();
                        $s2->close();
                    }

                    // Log activity
                    logActivity($user_id, $username, 'Password Changed', 'User changed their password');

                    // Notify user
                    try { createNotification($user_id, 'Password Changed', 'Your password was changed successfully. If this wasn\'t you, contact an administrator immediately.', 'warning', 'modules/operations/account.php'); } catch (Exception $e) {}

                    echo json_encode(['success' => true, 'message' => 'Password changed successfully']);
                } else {
                    $stmt->close();
                    echo json_encode(['success' => false, 'message' => 'Failed to change password']);
                }
                exit();

            default:
                echo json_encode(['success' => false, 'message' => 'Invalid action']);
                exit();
        }
    } catch (Exception $e) {
        error_log("Account.php error: " . $e->getMessage());
        echo json_encode(['success' => false, 'message' => 'Server error: ' . $e->getMessage()]);
        exit();
    }
}

// Handle profile image upload (separate from AJAX JSON responses)
if (isset($_POST['action']) && $_POST['action'] === 'uploadProfileImage') {
    header('Content-Type: application/json');
    SecurityHelper::requireValidCSRF();

    try {
        // Check if user uploads are allowed
        $allowUserUploads = getSetting('allow_user_profile_uploads', '1') === '1';
        if (!$allowUserUploads && !hasPermission('manage_settings')) {
            echo json_encode(['success' => false, 'message' => 'Profile uploads are currently disabled']);
            exit();
        }

        if (!isset($_FILES['profile_image']) || $_FILES['profile_image']['error'] !== UPLOAD_ERR_OK) {
            echo json_encode(['success' => false, 'message' => 'No file uploaded or upload error']);
            exit();
        }

        // Upload the file via UploadService
        $uploadResult = UploadService::uploadProfileImage($_FILES['profile_image'], $user_id);

        if (!$uploadResult['success']) {
            echo json_encode($uploadResult);
            exit();
        }

        // Get old profile image
        $oldImage = getProfileImage($user_id);

        // Update database
        $conn = getDBConnection();
        $stmt = $conn->prepare("UPDATE users SET profile_image = ? WHERE user_id = ?");
        $stmt->bind_param("si", $uploadResult['filename'], $user_id);

        if ($stmt->execute()) {
            // Delete old image if exists
            if ($oldImage) {
                UploadService::deleteFile($oldImage);
            }

            // Log activity
            logActivity($user_id, $username, 'Profile Image Updated', 'User uploaded a new profile image');

            $stmt->close();

            echo json_encode([
                'success' => true,
                'message' => 'Profile image uploaded successfully',
                'image_url' => $uploadResult['filename']
            ]);
        } else {
            $stmt->close();
            echo json_encode(['success' => false, 'message' => 'Failed to update profile image']);
        }
    } catch (Exception $e) {
        error_log("Profile image upload error: " . $e->getMessage());
        echo json_encode(['success' => false, 'message' => 'Server error: ' . $e->getMessage()]);
    }
    exit();
}

// If we reach here, render the HTML page
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0, user-scalable=no">
    <meta name="csrf-token" content="<?php echo htmlspecialchars(generateCSRFToken(), ENT_QUOTES, 'UTF-8'); ?>">
    <title>Account Settings | <?php echo $site_name; ?></title>

    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css">
    <link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&family=Outfit:wght@500;600;700;800&display=swap">
    <link rel="stylesheet" href="<?php echo BASE_URL; ?>assets/css/main.css?v=8.0">
    
    <style>
        :root {
            --settings-sidebar-width: 280px;
            --card-radius: 24px;
            --input-radius: 14px;
        }

        body { background: #f8fafc; font-family: 'Inter', sans-serif; color: #1e293b; }

        .settings-layout {
            display: grid;
            grid-template-columns: var(--settings-sidebar-width) 1fr;
            gap: 32px;
            max-width: 1400px;
            margin: 0 auto;
            padding: 20px;
        }

        /* Sidebar Navigation */
        .settings-nav {
            position: sticky;
            top: 20px;
            height: fit-content;
        }

        .nav-card {
            background: white;
            border: 1px solid #e2e8f0;
            border-radius: var(--card-radius);
            padding: 12px;
            box-shadow: 0 4px 6px -1px rgba(0, 0, 0, 0.05);
        }

        .nav-item {
            display: flex;
            align-items: center;
            gap: 12px;
            padding: 14px 18px;
            border-radius: 14px;
            color: #64748b;
            text-decoration: none;
            font-weight: 600;
            transition: all 0.2s;
            margin-bottom: 4px;
            border: none;
            background: transparent;
            width: 100%;
            text-align: left;
            cursor: pointer;
        }

        .nav-item:hover { background: #f1f5f9; color: #0f172a; }
        .nav-item.active { background: var(--brand-orange); color: white; box-shadow: 0 10px 15px -3px rgba(255, 122, 0, 0.2); }
        .nav-item i { width: 20px; text-align: center; }

        /* Main Content */
        .settings-content { display: flex; flex-direction: column; gap: 24px; }

        .header-card {
            background: linear-gradient(135deg, #0f172a 0%, #1e293b 100%);
            border-radius: var(--card-radius);
            padding: 40px;
            color: white;
            display: flex;
            align-items: center;
            gap: 32px;
            position: relative;
            overflow: hidden;
        }

        .header-card::after {
            content: '';
            position: absolute;
            top: -50%;
            right: -10%;
            width: 300px;
            height: 300px;
            background: var(--brand-orange);
            filter: blur(120px);
            opacity: 0.15;
            z-index: 0;
        }

        .profile-avatar-wrapper {
            position: relative;
            z-index: 1;
        }

        .profile-avatar {
            width: 100px;
            height: 100px;
            border-radius: 30px;
            object-fit: cover;
            border: 4px solid rgba(255,255,255,0.1);
            background: rgba(255,255,255,0.05);
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 2.5rem;
        }

        .header-info h1 {
            font-family: 'Outfit', sans-serif;
            font-size: 1.75rem;
            margin: 0 0 4px;
            font-weight: 700;
        }

        .header-info p { margin: 0; opacity: 0.7; font-size: 0.95rem; }

        .tab-panel { display: none; animation: fadeIn 0.3s ease-out; }
        .tab-panel.active { display: block; }

        @keyframes fadeIn {
            from { opacity: 0; transform: translateY(10px); }
            to { opacity: 1; transform: translateY(0); }
        }

        .content-card {
            background: white;
            border: 1px solid #e2e8f0;
            border-radius: var(--card-radius);
            padding: 32px;
            box-shadow: 0 4px 6px -1px rgba(0, 0, 0, 0.05);
        }

        .card-title {
            font-family: 'Outfit', sans-serif;
            font-size: 1.25rem;
            font-weight: 700;
            margin: 0 0 24px;
            display: flex;
            align-items: center;
            gap: 12px;
            color: #0f172a;
        }

        /* Form Styling */
        .form-grid { display: grid; grid-template-columns: repeat(2, 1fr); gap: 24px; }
        .form-group { display: flex; flex-direction: column; gap: 8px; }
        .form-group label { font-size: 0.85rem; font-weight: 700; color: #64748b; text-transform: uppercase; letter-spacing: 0.5px; }
        
        .form-control {
            padding: 14px 16px;
            border: 1px solid #e2e8f0;
            border-radius: var(--input-radius);
            background: #f8fafc;
            font-family: inherit;
            transition: all 0.2s;
        }

        .form-control:focus {
            outline: none;
            border-color: var(--brand-orange);
            background: white;
            box-shadow: 0 0 0 4px rgba(255, 122, 0, 0.1);
        }

        .btn-save {
            background: var(--brand-orange);
            color: white;
            border: none;
            padding: 14px 28px;
            border-radius: 14px;
            font-weight: 700;
            cursor: pointer;
            transition: all 0.2s;
            display: flex;
            align-items: center;
            gap: 10px;
            margin-top: 12px;
        }

        .btn-save:hover { transform: translateY(-2px); box-shadow: 0 10px 15px -3px rgba(255, 122, 0, 0.3); }

        /* Stats Row */
        .stats-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap: 16px; margin-bottom: 24px; }
        .stat-item {
            padding: 20px;
            background: #f8fafc;
            border-radius: 18px;
            border: 1px solid #e2e8f0;
        }
        .stat-label { font-size: 0.75rem; color: #64748b; text-transform: uppercase; font-weight: 800; }
        .stat-value { font-family: 'Outfit', sans-serif; font-size: 1.25rem; font-weight: 700; color: #0f172a; margin-top: 4px; }

        /* Mobile Adjustments */
        @media (max-width: 900px) {
            .settings-layout { grid-template-columns: 1fr; padding: 0 !important; gap: 16px; margin: 0; }
            .settings-nav { position: static; order: 2; }
            .nav-card { display: flex; overflow-x: auto; gap: 8px; padding: 8px; }
            .nav-item { margin-bottom: 0; white-space: nowrap; padding: 10px 16px; font-size: 0.9rem; }
            .content-card { padding: 20px; border-radius: 16px; }
            .header-card { padding: 20px; flex-direction: column; text-align: center; gap: 16px; border-radius: 16px; }
            .form-grid { grid-template-columns: 1fr; }
        }
    
        @media (max-width: 768px) {
            .settings-layout {
                margin-left: -20px !important;
                margin-right: -20px !important;
                width: calc(100% + 40px) !important;
            }
            .content-card, .header-card, .nav-card {
                border-radius: 0 !important;
                border-left: none !important;
                border-right: none !important;
            }
            .stats-grid { padding: 0 16px; }
        }
    </style>
</head>
<body class="dashboard-body">
    <?php include '../system/mobile-menu.php'; ?>

    <div class="app-container">
        <?php include '../system/sidebar.php'; ?>

        <div class="main-content">
            <div class="settings-layout">
                <!-- Sidebar Navigation -->
                <div class="settings-nav">
                    <div class="nav-card">
                        <button class="nav-item active" onclick="showTab('overview', this)">
                            <i class="fas fa-th-large"></i> Overview
                        </button>
                        <button class="nav-item" onclick="showTab('profile', this)">
                            <i class="fas fa-user-edit"></i> Edit Profile
                        </button>
                        <button class="nav-item" onclick="showTab('security', this)">
                            <i class="fas fa-shield-alt"></i> Security
                        </button>
                        <button class="nav-item" onclick="showTab('appearance', this)">
                            <i class="fas fa-palette"></i> Appearance
                        </button>
                    </div>
                    
                    <div class="content-card mt-24 p-20" style="background: rgba(255, 122, 0, 0.05); border-color: rgba(255, 122, 0, 0.1);">
                        <p class="small text-muted mb-0" style="line-height: 1.5;">Need help with your account? Contact IT Support at <strong>support@wolinet.com</strong></p>
                    </div>
                </div>

                <!-- Main Content Area -->
                <div class="settings-content">
                    <div class="header-card">
                        <div class="profile-avatar-wrapper">
                            <div class="profile-avatar" id="headerAvatar">
                                <i class="fas fa-user"></i>
                            </div>
                        </div>
                        <div class="header-info">
                            <h1 id="headerName">Loading...</h1>
                            <p id="headerEmail">...</p>
                            <div class="mt-12">
                                <span class="status-badge" id="headerRole">USER</span>
                            </div>
                        </div>
                    </div>

                    <!-- Tab: Overview -->
                    <div id="overview" class="tab-panel active">
                        <div class="stats-grid">
                            <div class="stat-item">
                                <div class="stat-label">Member Since</div>
                                <div class="stat-value" id="stat-created">—</div>
                            </div>
                            <div class="stat-item">
                                <div class="stat-label">Last Login</div>
                                <div class="stat-value" id="stat-lastlogin">—</div>
                            </div>
                            <div class="stat-item">
                                <div class="stat-label">Total Logins</div>
                                <div class="stat-value" id="stat-logincount">0</div>
                            </div>
                        </div>

                        <div class="content-card">
                            <h3 class="card-title"><i class="fas fa-info-circle"></i> Basic Information</h3>
                            <div class="form-grid">
                                <div class="form-group">
                                    <label>Full Name</label>
                                    <div class="form-control" style="background: transparent;" id="info-fullname">Loading...</div>
                                </div>
                                <div class="form-group">
                                    <label>Username</label>
                                    <div class="form-control" style="background: transparent;" id="info-username">Loading...</div>
                                </div>
                                <div class="form-group">
                                    <label>Email Address</label>
                                    <div class="form-control" style="background: transparent;" id="info-email">Loading...</div>
                                </div>
                                <div class="form-group">
                                    <label>Department</label>
                                    <div class="form-control" style="background: transparent;" id="info-department">—</div>
                                </div>
                            </div>
                        </div>
                    </div>

                    <!-- Tab: Profile Editing -->
                    <div id="profile" class="tab-panel">
                        <div class="content-card mb-24">
                            <h3 class="card-title"><i class="fas fa-camera"></i> Profile Picture</h3>
                            <div class="d-flex align-items-center gap-24 flex-wrap">
                                <div class="profile-avatar" style="width: 120px; height: 120px; border-radius: 36px;" id="editAvatarPreview">
                                    <i class="fas fa-user"></i>
                                </div>
                                <div class="flex-grow-1">
                                    <form id="profileImageForm">
                                        <input type="file" id="profileImageInput" accept="image/*" class="d-none">
                                        <button type="button" class="btn btn-secondary" onclick="document.getElementById('profileImageInput').click()">
                                            <i class="fas fa-upload me-2"></i> Choose New Photo
                                        </button>
                                        <p class="small text-muted mt-8">JPG, PNG or WEBP. Max size 2MB.</p>
                                        <div id="uploadActions" class="mt-12 d-none">
                                            <button type="submit" class="btn btn-primary btn-sm">Save Photo</button>
                                            <button type="button" class="btn btn-link btn-sm text-muted" onclick="cancelUpload()">Cancel</button>
                                        </div>
                                    </form>
                                </div>
                            </div>
                        </div>

                        <div class="content-card">
                            <h3 class="card-title"><i class="fas fa-user-edit"></i> Personal Details</h3>
                            <form id="profileForm">
                                <div class="form-grid">
                                    <div class="form-group">
                                        <label>Full Name</label>
                                        <input type="text" name="full_name" id="edit-fullname" class="form-control" required>
                                    </div>
                                    <div class="form-group">
                                        <label>Username</label>
                                        <input type="text" name="username" id="edit-username" class="form-control" required>
                                    </div>
                                    <div class="form-group">
                                        <label>Email Address</label>
                                        <input type="email" name="email" id="edit-email" class="form-control" required>
                                    </div>
                                    <div class="form-group">
                                        <label>Phone Number</label>
                                        <input type="text" name="phone" id="edit-phone" class="form-control">
                                    </div>
                                </div>
                                <button type="submit" class="btn-save">
                                    <i class="fas fa-save"></i> Update Profile
                                </button>
                            </form>
                        </div>
                    </div>

                    <!-- Tab: Security -->
                    <div id="security" class="tab-panel">
                        <div class="content-card">
                            <h3 class="card-title"><i class="fas fa-lock"></i> Change Password</h3>
                            <form id="passwordForm">
                                <div class="form-group mb-20">
                                    <label>Current Password</label>
                                    <input type="password" name="current_password" class="form-control" required>
                                </div>
                                <div class="form-grid">
                                    <div class="form-group">
                                        <label>New Password</label>
                                        <input type="password" name="new_password" id="new_password" class="form-control" required minlength="6">
                                    </div>
                                    <div class="form-group">
                                        <label>Confirm New Password</label>
                                        <input type="password" name="confirm_password" id="confirm_password" class="form-control" required minlength="6">
                                    </div>
                                </div>
                                <button type="submit" class="btn-save">
                                    <i class="fas fa-key"></i> Update Password
                                </button>
                            </form>
                        </div>
                    </div>

                    <!-- Tab: Appearance -->
                    <div id="appearance" class="tab-panel">
                        <div class="content-card">
                            <h3 class="card-title"><i class="fas fa-palette"></i> Dashboard Theme</h3>
                            <p class="text-muted mb-24">Customize the system colors to match your preference.</p>
                            
                            <form id="themeForm">
                                <input type="hidden" name="theme_secondary" id="theme_secondary" value="#FF9F1A">
                                <div class="form-grid">
                                    <div class="form-group">
                                        <label>Primary Color</label>
                                        <div class="d-flex gap-8">
                                            <input type="color" id="theme_primary" name="theme_primary" class="form-control" style="width: 60px; height: 50px; padding: 5px;">
                                            <input type="text" id="theme_primary_hex" class="form-control flex-grow-1" maxlength="7">
                                        </div>
                                    </div>
                                    <div class="form-group">
                                        <label>Accent Color</label>
                                        <div class="d-flex gap-8">
                                            <input type="color" id="theme_accent" name="theme_accent" class="form-control" style="width: 60px; height: 50px; padding: 5px;">
                                            <input type="text" id="theme_accent_hex" class="form-control flex-grow-1" maxlength="7">
                                        </div>
                                    </div>
                                </div>

                                <div class="form-group mt-24">
                                    <label>Theme Mode</label>
                                    <div class="d-flex gap-12 mt-8">
                                        <label class="flex-grow-1">
                                            <input type="radio" name="theme_mode" value="light" class="d-none" checked>
                                            <div class="form-control text-center py-20 cursor-pointer theme-option" data-mode="light">
                                                <i class="fas fa-sun fa-2x mb-8"></i><br>Light Mode
                                            </div>
                                        </label>
                                        <label class="flex-grow-1">
                                            <input type="radio" name="theme_mode" value="dark" class="d-none">
                                            <div class="form-control text-center py-20 cursor-pointer theme-option" data-mode="dark">
                                                <i class="fas fa-moon fa-2x mb-8"></i><br>Dark Mode
                                            </div>
                                        </label>
                                    </div>
                                </div>

                                <div class="d-flex justify-content-between align-items-center mt-32">
                                    <button type="button" class="btn btn-link text-muted" onclick="resetTheme()">Restore Defaults</button>
                                    <button type="submit" class="btn-save m-0">Apply Settings</button>
                                </div>
                            </form>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <script src="https://code.jquery.com/jquery-3.7.1.min.js"></script>
    <script src="<?php echo BASE_URL; ?>assets/vendor/sweetalert2/sweetalert2.all.min.js"></script>

    <script>
        const APP_BASE_URL = <?php echo json_encode(BASE_URL); ?>;
        function escHtml(v) {
            return String(v ?? '').replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;').replace(/'/g,'&#39;');
        }
        $.ajaxSetup({
            headers: {
                'X-CSRF-Token': $('meta[name="csrf-token"]').attr('content') || ''
            }
        });

        $(document).ready(function() {
            loadAccountInfo();
            
            // Tab handling
            window.showTab = function(tabId, btn) {
                $('.tab-panel').removeClass('active');
                $('#' + tabId).addClass('active');
                $('.nav-item').removeClass('active');
                $(btn).addClass('active');
                
                // On mobile, scroll content to top
                if (window.innerWidth < 900) {
                    window.scrollTo({ top: 0, behavior: 'smooth' });
                }
            };

            // Color syncing
            $('#theme_primary, #theme_accent').on('input', function() {
                $(`#${this.id}_hex`).val(this.value.toUpperCase());
            });
            $('#theme_primary_hex, #theme_accent_hex').on('input', function() {
                if (/^#[0-9A-Fa-f]{6}$/.test(this.value)) {
                    $(`#${this.id.replace('_hex','')}`).val(this.value);
                }
            });

            // Theme option visual click
            $('.theme-option').click(function() {
                $('.theme-option').removeClass('border-primary');
                $(this).addClass('border-primary');
                $(this).prev('input').prop('checked', true);
            });
        });

        function loadAccountInfo() {
            $.getJSON('?action=getAccountInfo', function(r) {
                if (r.success) {
                    const d = r.data;
                    // Header
                    $('#headerName').text(d.full_name);
                    $('#headerEmail').text(d.email);
                    $('#headerRole').text(d.role.toUpperCase()).addClass(d.role === 'admin' ? 'status-admin' : 'status-user');
                    
                    // Stats
                    $('#stat-created').text(d.created_at);
                    $('#stat-lastlogin').text(d.last_login);
                    $('#stat-logincount').text(d.login_count);
                    
                    // Overview
                    $('#info-fullname').text(d.full_name);
                    $('#info-username').text(d.username);
                    $('#info-email').text(d.email);
                    $('#info-department').text(d.department || 'General');
                    
                    // Edit Form
                    $('#edit-fullname').val(d.full_name);
                    $('#edit-username').val(d.username);
                    $('#edit-email').val(d.email);
                    $('#edit-phone').val(d.phone);
                    
                    // Avatars
                    if (d.profile_image) {
                        const rawImg = String(d.profile_image);
                        const fullImg = /^https?:\/\//i.test(rawImg) ? rawImg : (APP_BASE_URL + rawImg.replace(/^\/+/, ''));
                        const img = `<img src="${escHtml(fullImg)}" class="w-100 h-100 object-fit-cover" style="border-radius: inherit">`;
                        $('#headerAvatar, #editAvatarPreview').html(img);
                    }

                    // Theme
                    $('#theme_primary').val(d.theme_primary);
                    $('#theme_primary_hex').val(d.theme_primary.toUpperCase());
                    if (d.theme_secondary) $('#theme_secondary').val(d.theme_secondary);
                    $('#theme_accent').val(d.theme_accent);
                    $('#theme_accent_hex').val(d.theme_accent.toUpperCase());
                    $(`input[name="theme_mode"][value="${d.theme_mode}"]`).prop('checked', true);
                }
            });
        }

        // Profile Image Upload
        $('#profileImageInput').on('change', function() {
            if (this.files && this.files[0]) {
                const reader = new FileReader();
                reader.onload = (e) => $('#editAvatarPreview').html(`<img src="${e.target.result}" class="w-100 h-100 object-fit-cover" style="border-radius: inherit">`);
                reader.readAsDataURL(this.files[0]);
                $('#uploadActions').removeClass('d-none');
            }
        });

        function cancelUpload() {
            $('#profileImageInput').val('');
            $('#uploadActions').addClass('d-none');
            loadAccountInfo();
        }

        $('#profileImageForm').on('submit', function(e) {
            e.preventDefault();
            const formData = new FormData();
            formData.append('profile_image', $('#profileImageInput')[0].files[0]);
            formData.append('action', 'uploadProfileImage');

            Swal.fire({ title: 'Uploading...', didOpen: () => Swal.showLoading() });

            $.ajax({
                url: '', method: 'POST', data: formData, processData: false, contentType: false, dataType: 'json',
                success: function(r) {
                    if (r.success) {
                        Swal.fire({ icon: 'success', title: 'Updated!', timer: 2000, showConfirmButton: false });
                        $('#uploadActions').addClass('d-none');
                        loadAccountInfo();
                    } else Swal.fire('Error', r.message, 'error');
                }
            });
        });

        // Forms Submissions
        $('#profileForm, #passwordForm, #themeForm').on('submit', function(e) {
            e.preventDefault();
            const form = $(this);
            const action = form.attr('id') === 'profileForm' ? 'updateProfile' : (form.attr('id') === 'passwordForm' ? 'changePassword' : 'saveTheme');
            
            Swal.fire({ title: 'Saving...', didOpen: () => Swal.showLoading() });

            $.post(`?action=${action}`, form.serialize(), function(r) {
                if (r.success) {
                    Swal.fire({ icon: 'success', title: 'Saved Successfully', timer: 2000, showConfirmButton: false });
                    if (action === 'saveTheme') location.reload();
                    else loadAccountInfo();
                } else Swal.fire('Error', r.message, 'error');
            }, 'json');
        });

        function resetTheme() {
            Swal.fire({
                title: 'Reset Theme?',
                text: 'Restore default colors and light mode?',
                showCancelButton: true,
                confirmButtonText: 'Yes, Reset'
            }).then((result) => {
                if (result.isConfirmed) {
                    $.post('?action=resetTheme', function(r) {
                        if (r.success) location.reload();
                    }, 'json');
                }
            });
        }
    </script>
</body>
</html>
