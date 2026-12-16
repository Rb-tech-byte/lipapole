<?php
/**
 * Developed by Renatus Bernard
 * Website: https://wolinet.com
 *
 * Forgot Password Page
 */

require_once '../../core/config.php';

// Check maintenance mode - block forgot password
if (isMaintenanceMode()) {
    header("Location: ../system/maintenance.php");
    exit();
}

// If already logged in, redirect to dashboard
if (isset($_SESSION['user_id'])) {
    header("Location: ../dashboard/");
    exit();
}

$error = '';
$success = '';

// Get site branding
$branding = getSiteBranding();

// Handle form submission
if ($_SERVER['REQUEST_METHOD'] == 'POST') {
    $csrf = $_POST['csrf_token'] ?? '';
    $email = isset($_POST['email']) ? trim($_POST['email']) : '';

    if (!validateCSRFToken($csrf)) {
        $error = 'Invalid request. Please try again.';
    } elseif (empty($email) || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $error = 'Please enter a valid email address.';
    } else {
        // Check if SMTP is enabled
        $smtp_enabled = getSetting('smtp_enabled', '0');
        if ($smtp_enabled !== '1') {
            $error = 'Password reset is not available. Contact administrator.';
        } else {
            $otp = \Core\Services\OTPService::createPasswordReset($email);

            if ($otp !== false) {
                // Send OTP email
                $emailBody = \Core\Services\EmailService::getOTPEmailTemplate($otp, 'reset');
                $result = \Core\Services\EmailService::sendEmail($email, 'Password Reset - ' . $branding['site_name'], $emailBody);

                if ($result['success']) {
                    // Redirect to reset page
                    header("Location: reset.php?email=" . urlencode($email));
                    exit();
                } else {
                    $error = 'Failed to send reset email. Please try again.';
                    error_log("Password reset email failed: " . ($result['message'] ?? 'Unknown error'));
                }
            } else {
                // Don't reveal if email exists or not (security best practice)
                header("Location: reset.php?email=" . urlencode($email));
                exit();
            }
        }
    }
}
$logoSrc = preg_match('#^(https?://|/)#i', (string)$branding['site_logo']) ? $branding['site_logo'] : BASE_URL . ltrim((string)$branding['site_logo'], '/');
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
    <title>Forgot Password - <?php echo htmlspecialchars($branding['site_name']); ?></title>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css">
    <link rel="stylesheet" href="<?php echo BASE_URL; ?>assets/css/main.css?v=7.0">
</head>
<body>
    <div class="login-container">
        <div class="login-box">
            <img src="<?php echo htmlspecialchars($logoSrc, ENT_QUOTES, 'UTF-8'); ?>" alt="Logo" class="login-logo">
            <h2>Forgot Password</h2>
            <p class="login-subtitle">
                Enter your email address and we'll send you an OTP to reset your password.
            </p>

            <?php if ($error): ?>
                <div class="error"><i class="fas fa-exclamation-circle"></i> <?php echo htmlspecialchars($error, ENT_QUOTES, 'UTF-8'); ?></div>
            <?php endif; ?>

            <form method="POST" action="">
                <input type="hidden" name="csrf_token" value="<?php echo generateCSRFToken(); ?>">
                <div class="form-group">
                    <label><i class="fas fa-envelope"></i> Email Address</label>
                    <input type="email" name="email" required autofocus autocomplete="email" maxlength="100" placeholder="Enter your registered email" value="<?php echo isset($_POST['email']) ? htmlspecialchars($_POST['email']) : ''; ?>">
                </div>

                <button type="submit" class="btn btn-primary btn-block">
                    <i class="fas fa-paper-plane"></i> Send Reset OTP
                </button>
            </form>

            <div class="login-footer">
                <p class="login-footer-link"><a href="../auth/login.php" class="login-link"><i class="fas fa-arrow-left"></i> Back to Login</a></p>
                <p><?php echo $branding['copyright_text']; ?></p>
            </div>
        </div>

        <!-- Theme Toggle Button -->
        <button class="login-theme-toggle" onclick="toggleTheme()" title="Toggle Theme">
            <i class="fas fa-moon" id="themeIcon"></i>
        </button>
    </div>

    <script>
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
        if (icon) icon.className = isDark ? 'fas fa-sun' : 'fas fa-moon';
    }

    initTheme();
    </script>
</body>
</html>
