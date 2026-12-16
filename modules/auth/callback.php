<?php
/**
 * Developed by Renatus Bernard
 * Website: https://wolinet.com
 *
 * Google OAuth Callback Handler
 */

require_once '../../core/config.php';

// Check if Google OAuth is enabled
$oauth_enabled = getSetting('google_oauth_enabled', '0');
if ($oauth_enabled !== '1') {
    header("Location: " . BASE_URL . "modules/auth/login.php");
    exit();
}

// Get OAuth credentials from database (dynamically fetched - no hardcoded values)
$client_id = getSetting('google_client_id', '');
$client_secret = getSetting('google_client_secret', '');
$redirect_uri = getSetting('google_redirect_uri', '');

// Must use exact redirect_uri registered in Google Cloud Console
// No dynamic generation - this causes redirect_uri_mismatch errors
if (empty($client_id) || empty($client_secret) || empty($redirect_uri)) {
    header("Location: login.php?error=oauth_not_configured");
    exit();
}

// Check for error from Google
if (isset($_GET['error'])) {
    header("Location: login.php?error=oauth_denied");
    exit();
}

// Check for authorization code
if (!isset($_GET['code'])) {
    header("Location: " . BASE_URL . "modules/auth/login.php");
    exit();
}

// Verify OAuth state parameter to prevent CSRF
$state = (string)($_GET['state'] ?? '');
$expectedState = (string)($_SESSION['oauth_state'] ?? '');
unset($_SESSION['oauth_state']);
if ($state === '' || $expectedState === '' || !hash_equals($expectedState, $state)) {
    header("Location: login.php?error=oauth_state_invalid");
    exit();
}

$code = $_GET['code'];

// Exchange authorization code for access token
$token_url = 'https://oauth2.googleapis.com/token';
$token_data = [
    'code' => $code,
    'client_id' => $client_id,
    'client_secret' => $client_secret,
    'redirect_uri' => $redirect_uri,
    'grant_type' => 'authorization_code'
];

$ch = curl_init($token_url);
curl_setopt($ch, CURLOPT_POST, true);
curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($token_data));
curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
$token_response = curl_exec($ch);
$http_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
curl_close($ch);

if ($http_code !== 200) {
    error_log("Google OAuth token error: " . $token_response);
    header("Location: login.php?error=oauth_token_failed");
    exit();
}

$token_data = json_decode($token_response, true);

if (!isset($token_data['access_token'])) {
    error_log("Google OAuth: No access token in response");
    header("Location: login.php?error=oauth_token_failed");
    exit();
}

$access_token = $token_data['access_token'];

// Get user info from Google
$userinfo_url = 'https://www.googleapis.com/oauth2/v2/userinfo';
$ch = curl_init($userinfo_url);
curl_setopt($ch, CURLOPT_HTTPHEADER, ['Authorization: Bearer ' . $access_token]);
curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
$userinfo_response = curl_exec($ch);
$http_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
curl_close($ch);

if ($http_code !== 200) {
    error_log("Google OAuth userinfo error: " . $userinfo_response);
    header("Location: login.php?error=oauth_userinfo_failed");
    exit();
}

$google_user = json_decode($userinfo_response, true);

if (!isset($google_user['id']) || !isset($google_user['email'])) {
    error_log("Google OAuth: Missing user data");
    header("Location: login.php?error=oauth_userinfo_failed");
    exit();
}

if (!filter_var($google_user['verified_email'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
    error_log("Google OAuth: Email not verified for " . $google_user['email']);
    header("Location: login.php?error=oauth_email_unverified");
    exit();
}

$google_id = $google_user['id'];
$google_email = $google_user['email'];
$google_name = isset($google_user['name']) ? $google_user['name'] : '';
$is_maintenance = isMaintenanceMode();

try {
    $conn = getDBConnection();

    // First, check if user exists by google_id
    $stmt = $conn->prepare("SELECT user_id, username, full_name, role, role_id, is_active FROM users WHERE google_id = ?");
    $stmt->bind_param("s", $google_id);
    $stmt->execute();
    $result = $stmt->get_result();

    if ($result->num_rows > 0) {
        // Existing Google user - log them in
        $user = $result->fetch_assoc();
        $stmt->close();

        if (!$user['is_active']) {
            header("Location: login.php?error=oauth_error");
            exit();
        }

        if ($is_maintenance && $user['role'] !== \Core\Permissions::ROLE_ADMIN) {
            header("Location: login.php?error=maintenance");
            exit();
        }

        session_regenerate_id(true);
        $_SESSION['user_id'] = $user['user_id'];
        $_SESSION['username'] = $user['username'];
        $_SESSION['full_name'] = $user['full_name'];
        $_SESSION['role'] = $user['role'];
        $_SESSION['role_id'] = $user['role_id'] ?? 2;
        $_SESSION['LAST_ACTIVITY'] = time();
        \Core\Services\RBACService::loadUserPermissions($user['user_id']);

        // Update last_login and login_count
        $login_update = $conn->prepare("UPDATE users SET last_login = NOW(), login_count = login_count + 1 WHERE user_id = ?");
        $login_update->bind_param("i", $user['user_id']);
        $login_update->execute();
        $login_update->close();

        try { \Core\Services\AuthService::trackUserSession($user['user_id']); } catch (Exception $e) {}
        logActivity($user['user_id'], $user['username'], 'Google Login', 'User logged in via Google OAuth');

        \Core\Services\DashboardRouter::route();
        exit();
    }
    $stmt->close();

    // Check if user exists by email
    $stmt = $conn->prepare("SELECT user_id, username, full_name, role, role_id, is_active FROM users WHERE email = ?");
    $stmt->bind_param("s", $google_email);
    $stmt->execute();
    $result = $stmt->get_result();

    if ($result->num_rows > 0) {
        // Link Google account to existing user
        $user = $result->fetch_assoc();
        $stmt->close();

        if (!$user['is_active']) {
            header("Location: login.php?error=oauth_error");
            exit();
        }

        if ($is_maintenance && $user['role'] !== \Core\Permissions::ROLE_ADMIN) {
            header("Location: login.php?error=maintenance");
            exit();
        }

        $update_stmt = $conn->prepare("UPDATE users SET google_id = ? WHERE user_id = ?");
        $update_stmt->bind_param("si", $google_id, $user['user_id']);
        $update_stmt->execute();
        $update_stmt->close();

        session_regenerate_id(true);
        $_SESSION['user_id'] = $user['user_id'];
        $_SESSION['username'] = $user['username'];
        $_SESSION['full_name'] = $user['full_name'];
        $_SESSION['role'] = $user['role'];
        $_SESSION['role_id'] = $user['role_id'] ?? 2;
        $_SESSION['LAST_ACTIVITY'] = time();
        \Core\Services\RBACService::loadUserPermissions($user['user_id']);

        // Update last_login and login_count
        $login_update = $conn->prepare("UPDATE users SET last_login = NOW(), login_count = login_count + 1 WHERE user_id = ?");
        $login_update->bind_param("i", $user['user_id']);
        $login_update->execute();
        $login_update->close();

        try { \Core\Services\AuthService::trackUserSession($user['user_id']); } catch (Exception $e) {}
        logActivity($user['user_id'], $user['username'], 'Google Login', 'Google account linked and logged in');

        \Core\Services\DashboardRouter::route();
        exit();
    }
    $stmt->close();

    if ($is_maintenance) {
        header("Location: login.php?error=maintenance");
        exit();
    }

    // User not found - create new account via Google OAuth
    // Self-registration via signup form is disabled, but Google OAuth signup is allowed
    try {
        // Generate valid 3..50 char username from email
        $username_base = strtolower(preg_replace('/[^a-zA-Z0-9]/', '', (string)strstr($google_email, '@', true)));
        if (strlen($username_base) < 3) {
            $username_base = str_pad($username_base, 3, 'u');
        }
        $username_base = substr($username_base, 0, 40);
        $username = $username_base;
        $suffix = 1;
        
        // Check if username exists and generate unique one
        $check_user = $conn->prepare("SELECT user_id FROM users WHERE username = ?");
        while (true) {
            $check_user->bind_param("s", $username);
            $check_user->execute();
            $check_result = $check_user->get_result();
            if ($check_result->num_rows === 0) {
                $check_user->close();
                break;
            }
            $check_user->close();
            $username = substr($username_base, 0, 40) . $suffix;
            $suffix++;
            $check_user = $conn->prepare("SELECT user_id FROM users WHERE username = ?");
        }

        // Get customer role
        $role = \Core\Permissions::ROLE_CUSTOMER;
        $role_stmt = $conn->prepare("SELECT id FROM roles WHERE role_slug = ? LIMIT 1");
        $role_stmt->bind_param("s", $role);
        $role_stmt->execute();
        $role_result = $role_stmt->get_result();
        $role_id = $role_result->num_rows > 0 ? (int)$role_result->fetch_assoc()['id'] : 2;
        $role_stmt->close();

        // Create new user
        $full_name = !empty($google_name) ? $google_name : $username;
        $password = password_hash(bin2hex(random_bytes(16)), PASSWORD_DEFAULT); // Random password
        
        $create_stmt = $conn->prepare("INSERT INTO users (username, full_name, email, password, role, role_id, google_id, is_active, email_verified, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, 1, 1, NOW())");
        $create_stmt->bind_param("sssssis", $username, $full_name, $google_email, $password, $role, $role_id, $google_id);
        
        if ($create_stmt->execute()) {
            $new_user_id = $create_stmt->insert_id;
            $create_stmt->close();
            
            // Auto-login the new user
            session_regenerate_id(true);
            $_SESSION['user_id'] = $new_user_id;
            $_SESSION['username'] = $username;
            $_SESSION['full_name'] = $full_name;
            $_SESSION['role'] = $role;
            $_SESSION['role_id'] = $role_id;
            $_SESSION['LAST_ACTIVITY'] = time();
            \Core\Services\RBACService::loadUserPermissions($new_user_id);

            try { \Core\Services\AuthService::trackUserSession($new_user_id); } catch (Exception $e) {}
            logActivity($new_user_id, $username, 'Google Signup', 'New account created via Google OAuth');
            
            \Core\Services\DashboardRouter::route();
            exit();
        } else {
            $create_stmt->close();
            throw new Exception("Failed to create user account");
        }
    } catch (Exception $e) {
        error_log("Google OAuth signup error: " . $e->getMessage());
        header("Location: login.php?error=oauth_create_failed");
        exit();
    }
} catch (Exception $e) {
    error_log("Google OAuth callback error: " . $e->getMessage());
    header("Location: login.php?error=oauth_error");
    exit();
}
