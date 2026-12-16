<?php
/**
 * Developed by Renatus Bernard
 * Website: https://wolinet.com
 */
require_once '../../core/config.php';

// If already logged in, redirect to appropriate dashboard
if (isset($_SESSION['user_id']) && isset($_SESSION['role'])) {
    \Core\Services\DashboardRouter::route();
    exit();
}

// Check maintenance mode
$is_maintenance = isMaintenanceMode();
$maintenance_login = isset($_GET['maintenance']) && $_GET['maintenance'] === '1';

// If maintenance is ON and user is NOT coming via maintenance page link, redirect
if ($is_maintenance && !$maintenance_login) {
    header("Location: ../system/maintenance.php");
    exit();
}

$error = '';
$error_is_html = false;
$success = '';
$csrf_token = generateCSRFToken();

// Check for session / status messages
if (isset($_GET['verified']) && $_GET['verified'] == '1') {
    $success = 'Email verified successfully! You can now login.';
}
if (isset($_GET['reset']) && $_GET['reset'] == '1') {
    $success = 'Password reset successfully! You can now login with your new password.';
}
if (isset($_GET['timeout']) && $_GET['timeout'] == '1') {
    $error = 'Your session has timed out due to inactivity. Please log in again.';
}
if (isset($_GET['forced']) && $_GET['forced'] == '1') {
    $error = 'Your session was terminated by an administrator. Please log in again.';
}

// Check for error messages
if (isset($_GET['error'])) {
    $auth_errors = [
        'oauth_denied' => 'Google login was cancelled.',
        'oauth_token_failed' => 'Google authentication failed. Please try again.',
        'oauth_userinfo_failed' => 'Could not get Google account info. Please try again.',
        'oauth_not_configured' => 'Google login is not configured. Contact administrator.',
        'oauth_create_failed' => 'Failed to create account. Please try again.',
        'oauth_state_invalid' => 'Invalid authentication state. Please try logging in again.',
        'oauth_email_unverified' => 'Your Google account email is not verified.',
        'maintenance' => 'Only administrators can login during maintenance mode.',
        'invalid_role' => 'Your account does not have a valid role assigned. Contact administrator.',
        'oauth_error' => 'An error occurred with Google login. Please try again.'
    ];
    if (isset($auth_errors[$_GET['error']])) {
        $error = $auth_errors[$_GET['error']];
    }
}

// Check if Forgot Password is enabled
$show_forgot_password = getSetting('show_forgot_password', '1') === '1';

// Check if Google OAuth is enabled
$google_oauth_enabled = false;
$google_login_url = '';
try {
    $oauth_enabled = getSetting('google_oauth_enabled', '0');
    if ($oauth_enabled === '1') {
        $g_client_id = getSetting('google_client_id', '');
        $g_redirect_uri = getSetting('google_redirect_uri', '');

        // Must use exact redirect_uri registered in Google Cloud Console
        if (!empty($g_client_id) && !empty($g_redirect_uri)) {
            if (empty($_SESSION['oauth_state'])) {
                $_SESSION['oauth_state'] = bin2hex(random_bytes(16));
            }
            $google_oauth_enabled = true;
            $google_login_url = 'https://accounts.google.com/o/oauth2/v2/auth?' . http_build_query([
                'client_id' => $g_client_id,
                'redirect_uri' => $g_redirect_uri,
                'response_type' => 'code',
                'scope' => 'openid email profile',
                'access_type' => 'online',
                'prompt' => 'select_account',
                'state' => $_SESSION['oauth_state']
            ]);
        }
    }
} catch (Exception $e) {
    // OAuth not available, silently skip
}

// Get site branding
$branding = getSiteBranding();

// Handle login form submission
if ($_SERVER['REQUEST_METHOD'] == 'POST') {
    // CSRF protection
    if (!isset($_POST['csrf_token']) || !validateCSRFToken($_POST['csrf_token'])) {
        $error = 'Invalid request. Please try again.';
    } else {
        $username = isset($_POST['username']) ? $_POST['username'] : '';
        $password = isset($_POST['password']) ? $_POST['password'] : '';

        // Input validation
        $username = validateUsername($username);
        $password = validatePassword($password);

        if ($username === false) {
            $error = 'Invalid username format. Use 3-50 alphanumeric characters.';
        } elseif ($password === false) {
            $error = 'Invalid password format.';
        } else {
            // Check rate limiting
            if (checkLoginAttempts($username)) {
                $error = 'Too many login attempts. Please try again in 15 minutes.';
            } else {
                try {
                    $conn = getDBConnection();

                    $stmt = $conn->prepare("SELECT user_id, username, full_name, password, role, role_id, email, email_verified, is_active FROM users WHERE username = ?");
                    $stmt->bind_param("s", $username);
                    $stmt->execute();
                    $result = $stmt->get_result();
                } catch (Exception $e) {
                    // Check if it's a table/column not found error
                    if (strpos($e->getMessage(), "doesn't exist") !== false || strpos($e->getMessage(), "Unknown column") !== false) {
                        $error = 'Database not set up. Please run <a href="../system/setup.php" class="login-link">setup.php</a> first.';
                        $error_is_html = true;
                    } else {
                        $error = 'Database error. Please contact administrator.';
                        error_log("Login error: " . $e->getMessage());
                    }
                    if (isset($stmt)) $stmt->close();
                    goto skip_login;
                }

                if ($result->num_rows == 1) {
                    $user = $result->fetch_assoc();

                    if (password_verify($password, $user['password'])) {
                        // Check if account is active
                        if (!$user['is_active']) {
                            $error = 'Your account has been deactivated. Please contact an administrator.';
                            $stmt->close();
                            goto skip_login;
                        }

                        // Block non-admin users during maintenance mode
                        if ($is_maintenance && $user['role'] !== \Core\Permissions::ROLE_ADMIN) {
                            $error = 'Only administrators can login during maintenance mode.';
                            $stmt->close();
                            goto skip_login;
                        }

                        // Check if email is verified (when verification is enabled)
                        $verification_required = getSetting('email_verification_enabled', '0') === '1';
                        $email_verified = isset($user['email_verified']) ? $user['email_verified'] : 1;

                        if ($verification_required && !$email_verified) {
                            // Resend OTP and redirect to verification page
                            $otp = createEmailVerification($user['user_id'], $user['email']);
                            $emailBody = getOTPEmailTemplate($otp, 'verify');
                            sendEmail($user['email'], 'Verify Your Email - ' . $branding['site_name'], $emailBody);

                            $stmt->close();
                            header("Location: verify_otp.php?email=" . urlencode($user['email']));
                            exit();
                        }

                        // Clear failed login attempts
                        clearLoginAttempts($username);

                        // Regenerate session ID to prevent session fixation
                        session_regenerate_id(true);

                        $_SESSION['user_id'] = $user['user_id'];
                        $_SESSION['username'] = $user['username'];
                        $_SESSION['full_name'] = $user['full_name'];
                        $_SESSION['role'] = $user['role'];
                        $_SESSION['role_id'] = $user['role_id'];
                        loadUserPermissions($user['user_id']);
                        $_SESSION['LAST_ACTIVITY'] = time();

                        // Update last_login and login_count
                        $login_update = $conn->prepare("UPDATE users SET last_login = NOW(), login_count = login_count + 1 WHERE user_id = ?");
                        $login_update->bind_param("i", $user['user_id']);
                        $login_update->execute();
                        $login_update->close();

                        // Handle Remember Me
                        $remember_me = isset($_POST['remember_me']) && $_POST['remember_me'] === '1';
                        if ($remember_me) {
                            try {
                                createRememberToken($user['user_id']);
                            } catch (Exception $e) {
                                // Remember me table may not exist yet, skip
                            }
                        }

                        // Log successful login
                        logActivity($user['user_id'], $user['username'], 'Login', 'User logged in successfully');

                        // Track session
                        try { trackUserSession($user['user_id']); } catch (Exception $e) {}

                        $stmt->close();

                        // route by role + onboarding check
                        $onboarding = getSetting('onboarding_complete', '1');
                        if ($user['role'] === \Core\Permissions::ROLE_ADMIN && $onboarding === '0') {
                            header("Location: ../operations/wizard.php");
                        } else {
                            \Core\Services\DashboardRouter::route();
                        }
                        exit();
                    } else {
                        recordLoginAttempt($username);
                        // Alert admins on login attempt spike
                        try {
                            $conn_la = getDBConnection();
                            $stmt_la = $conn_la->prepare("SELECT COUNT(*) as attempts FROM login_attempts WHERE username = ? AND attempt_time > DATE_SUB(NOW(), INTERVAL 15 MINUTE)");
                            $stmt_la->bind_param("s", $username);
                            $stmt_la->execute();
                            $la_count = $stmt_la->get_result()->fetch_assoc()['attempts'];
                            $stmt_la->close();
                            if ($la_count >= 5) {
                                $dedup = $conn_la->prepare("SELECT id FROM notifications WHERE title = 'Login Alert: Failed Attempts' AND message LIKE ? AND created_at > DATE_SUB(NOW(), INTERVAL 15 MINUTE) LIMIT 1");
                                $like_str = '%"' . $conn_la->real_escape_string($username) . '"%';
                                $dedup->bind_param("s", $like_str);
                                $dedup->execute();
                                if ($dedup->get_result()->num_rows == 0) {
                                    createNotificationForAdmins('Login Alert: Failed Attempts', $la_count . ' failed login attempts for "' . $username . '" in last 15 min from IP ' . ($_SERVER['REMOTE_ADDR'] ?? 'unknown'), 'danger', 'modules/operations/logs.php');
                                }
                                $dedup->close();
                            }
                        } catch (Exception $e) {}
                        $error = 'Invalid username or password';
                    }
                } else {
                    recordLoginAttempt($username);
                    $error = 'Invalid username or password';
                }

                $stmt->close();
            }
        }
        skip_login:
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0, user-scalable=no">
    <meta name="apple-mobile-web-app-capable" content="yes">
    <meta name="mobile-web-app-capable" content="yes">
    <title>Login - <?php echo htmlspecialchars($branding['site_name']); ?></title>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css">
    <link rel="stylesheet" href="../../assets/css/main.css?v=7.0">
</head>
<body>
<?php
$logoSrc = preg_match('#^(https?://|/)#i', (string)$branding['site_logo']) ? $branding['site_logo'] : BASE_URL . ltrim((string)$branding['site_logo'], '/');
?>
    <div class="login-container">
        <div class="login-box">
            <img src="<?php echo htmlspecialchars($logoSrc, ENT_QUOTES, 'UTF-8'); ?>" alt="Logo" class="login-logo">
            <h2><?php echo htmlspecialchars($branding['site_name']); ?></h2>

            <?php if ($success): ?>
                <div class="success">
                    <i class="fas fa-check-circle"></i> <?php echo htmlspecialchars($success, ENT_QUOTES, 'UTF-8'); ?>
                </div>
            <?php endif; ?>

            <?php if ($error): ?>
                <div class="error"><i class="fas fa-exclamation-circle"></i> <?php echo $error_is_html ? $error : htmlspecialchars($error, ENT_QUOTES, 'UTF-8'); ?></div>
            <?php endif; ?>

            <?php if ($is_maintenance && $maintenance_login): ?>
            <div class="info-banner info-banner-warning" style="margin-bottom:16px;text-align:left;">
                <i class="fas fa-exclamation-triangle"></i>
                <span>Maintenance Mode Active - Admin Login Only</span>
            </div>
            <?php else: ?>
                <?php if ($google_oauth_enabled): ?>
                <a href="<?php echo htmlspecialchars($google_login_url); ?>" class="google-oauth-btn" style="margin-bottom: 1.5rem;">
                    <svg width="20" height="20" viewBox="0 0 48 48"><path fill="#EA4335" d="M24 9.5c3.54 0 6.71 1.22 9.21 3.6l6.85-6.85C35.9 2.38 30.47 0 24 0 14.62 0 6.51 5.38 2.56 13.22l7.98 6.19C12.43 13.72 17.74 9.5 24 9.5z"/><path fill="#FF7A00" d="M46.98 24.55c0-1.57-.15-3.09-.38-4.55H24v9.02h12.94c-.58 2.96-2.26 5.48-4.78 7.18l7.73 6c4.51-4.18 7.09-10.36 7.09-17.65z"/><path fill="#FBBC05" d="M10.53 28.59c-.48-1.45-.76-2.99-.76-4.59s.27-3.14.76-4.59l-7.98-6.19C.92 16.46 0 20.12 0 24c0 3.88.92 7.54 2.56 10.78l7.97-6.19z"/><path fill="#34A853" d="M24 48c6.48 0 11.93-2.13 15.89-5.81l-7.73-6c-2.15 1.45-4.92 2.3-8.16 2.3-6.26 0-11.57-4.22-13.47-9.91l-7.98 6.19C6.51 42.62 14.62 48 24 48z"/></svg>
                    Login with Google
                </a>
                <div class="oauth-divider" style="margin-bottom: 1.5rem;">
                    <hr>
                    <span>or login with email</span>
                    <hr>
                </div>
                <?php endif; ?>
            <?php endif; ?>

            <form method="POST" action="">
                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrf_token); ?>">

                <div class="form-group">
                    <label><i class="fas fa-user"></i> Username</label>
                    <input type="text" id="username" name="username" required autofocus autocomplete="username" minlength="3" maxlength="50">
                </div>

                <div class="form-group">
                    <label><i class="fas fa-lock"></i> Password</label>
                    <input type="password" id="password" name="password" required autocomplete="current-password" minlength="6">
                </div>

                <div class="login-options-row">
                    <label class="remember-me-label">
                        <input type="checkbox" name="remember_me" value="1">
                        Remember Me
                    </label>
                    <?php if ($show_forgot_password && !($is_maintenance && $maintenance_login)): ?>
                    <a href="forgot.php" class="login-link">Forgot Password?</a>
                    <?php endif; ?>
                </div>

                <button type="submit" class="btn btn-primary btn-block">
                    <i class="fas fa-sign-in-alt"></i> Login
                </button>
            </form>

            <div class="login-footer">
                <p><?php echo $branding['copyright_text']; ?></p>
            </div>
        </div>

        <!-- Theme Toggle Button -->
        <button class="login-theme-toggle" onclick="toggleTheme()" title="Toggle Theme">
            <i class="fas fa-moon" id="themeIcon"></i>
        </button>
    </div>

    <script>
    // Theme Toggle for Login Page
    function initTheme() {
        const savedTheme = localStorage.getItem('theme');
        const prefersDark = window.matchMedia('(prefers-color-scheme: dark)').matches;

        if (savedTheme === 'dark' || (!savedTheme && prefersDark)) {
            document.body.classList.add('dark-mode');
            updateThemeIcon(true);
        }
    }

    function toggleTheme() {
        const isDark = document.body.classList.toggle('dark-mode');
        localStorage.setItem('theme', isDark ? 'dark' : 'light');
        updateThemeIcon(isDark);
    }

    function updateThemeIcon(isDark) {
        const icon = document.getElementById('themeIcon');
        if (icon) {
            icon.className = isDark ? 'fas fa-sun' : 'fas fa-moon';
        }
    }

    initTheme();
    </script>
</body>
</html>
