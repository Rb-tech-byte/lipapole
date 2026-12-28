<?php
/**
 * Developed by Renatus Bernard
 * Website: https://wolinet.com
 */

require_once '../../core/config.php';

// Check if user is logged in
use Core\Middleware\AuthMiddleware;

AuthMiddleware::requireAuth();
AuthMiddleware::requirePermission('manage_settings');

// Check session timeout
$username = $_SESSION['username'];
$user_id = $_SESSION['user_id'];
$full_name = isset($_SESSION['full_name']) ? $_SESSION['full_name'] : $username;
$current_page = 'smtp_setup';

// Only admins can access this page
// Handle AJAX requests
if (isset($_POST['action'])) {
    header('Content-Type: application/json');

    if (in_array($_POST['action'], ['saveSmtpSettings', 'testSmtpEmail', 'clearSmtpCredentials'], true)) {
        \Core\Helpers\SecurityHelper::requireValidCSRF();
    }

    if ($_POST['action'] === 'getSmtpSettings') {
        try {
            $enabled = getSetting('smtp_enabled', '0');
            $host = getSetting('smtp_host', '');
            $port = getSetting('smtp_port', '587');
            $smtp_user = getSetting('smtp_username', '');
            $smtp_pass = getSetting('smtp_password', '');
            $from_email = getSetting('smtp_from_email', '');
            $from_name = getSetting('smtp_from_name', 'Dashboard System');
            $encryption = getSetting('smtp_encryption', 'tls');
            $verification_enabled = getSetting('email_verification_enabled', '0');
            $show_forgot_password = getSetting('show_forgot_password', '1');

            echo json_encode([
                'success' => true,
                'data' => [
                    'smtp_enabled' => $enabled,
                    'smtp_host' => $host,
                    'smtp_port' => $port,
                    'has_username' => !empty($smtp_user),
                    'has_password' => !empty($smtp_pass),
                    'smtp_from_email' => $from_email,
                    'smtp_from_name' => $from_name,
                    'smtp_encryption' => $encryption,
                    'email_verification_enabled' => $verification_enabled,
                    'show_forgot_password' => $show_forgot_password
                ]
            ]);
            exit();
        } catch (Exception $e) {
            echo json_encode(\Core\Helpers\ErrorHelper::logAndRespond($e, 'SMTP Settings'));
            exit();
        }
    }

    if ($_POST['action'] === 'saveSmtpSettings') {
        try {
            if (isset($_POST['smtp_port']) && trim($_POST['smtp_port']) !== '') {
                $portNum = intval($_POST['smtp_port']);
                if ($portNum < 1 || $portNum > 65535) {
                    echo json_encode(['success' => false, 'message' => 'SMTP port must be between 1 and 65535']);
                    exit();
                }
            }
            if (isset($_POST['smtp_from_email']) && trim($_POST['smtp_from_email']) !== '') {
                if (!filter_var(trim($_POST['smtp_from_email']), FILTER_VALIDATE_EMAIL)) {
                    echo json_encode(['success' => false, 'message' => 'Invalid From Email address']);
                    exit();
                }
            }
            if (isset($_POST['smtp_encryption'])) {
                $enc = strtolower(trim($_POST['smtp_encryption']));
                if (!in_array($enc, ['tls', 'ssl', ''], true)) {
                    echo json_encode(['success' => false, 'message' => 'Invalid SMTP encryption mode']);
                    exit();
                }
            }

            $fields = ['smtp_enabled', 'smtp_host', 'smtp_port', 'smtp_username', 'smtp_password', 'smtp_from_email', 'smtp_from_name', 'smtp_encryption', 'email_verification_enabled', 'show_forgot_password'];

            foreach ($fields as $field) {
                if (isset($_POST[$field])) {
                    $value = trim($_POST[$field]);
                    // Only update username/password if provided and not empty/masked placeholder
                    if (($field === 'smtp_username' || $field === 'smtp_password') && ($value === '' || $value === '********')) {
                        continue;
                    }
                    setSetting($field, $value, $user_id);
                }
            }

            logActivity($user_id, $username, 'SMTP Updated', 'SMTP settings updated');

            echo json_encode(['success' => true, 'message' => 'SMTP settings saved successfully']);
            exit();
        } catch (Exception $e) {
            echo json_encode(\Core\Helpers\ErrorHelper::logAndRespond($e, 'SMTP Settings'));
            exit();
        }
    }

    if ($_POST['action'] === 'testSmtpEmail') {
        try {
            $test_email = isset($_POST['test_email']) ? trim($_POST['test_email']) : '';
            if (empty($test_email) || !filter_var($test_email, FILTER_VALIDATE_EMAIL)) {
                echo json_encode(['success' => false, 'message' => 'Please enter a valid email address']);
                exit();
            }

            $branding = getSiteBranding();
            $htmlBody = '<div style="font-family:Arial,sans-serif;max-width:500px;margin:0 auto;padding:20px;">'
                . '<div style="background:#111111;padding:20px;text-align:center;border-radius:8px 8px 0 0;">'
                . '<h1 style="color:#fff;margin:0;font-size:22px;">' . htmlspecialchars($branding['site_name']) . '</h1>'
                . '</div>'
                . '<div style="background:#fff;padding:30px;border:1px solid #e9ecef;border-top:none;">'
                . '<h2 style="color:#333;margin-top:0;">SMTP Test Successful!</h2>'
                . '<p style="color:#666;">If you are reading this email, your SMTP configuration is working correctly.</p>'
                . '<div style="background:#FFE8D1;padding:15px;border-radius:8px;margin:20px 0;border:1px solid #FFCC99;">'
                . '<p style="color:#7A3B00;margin:0;font-weight:bold;"><i>&#10004;</i> SMTP Connection Verified</p>'
                . '</div>'
                . '<p style="color:#999;font-size:13px;">Sent from ' . htmlspecialchars($branding['site_name']) . ' admin panel.</p>'
                . '</div></div>';

            $result = sendEmail($test_email, 'SMTP Test - ' . $branding['site_name'], $htmlBody);

            logActivity($user_id, $username, 'SMTP Test', 'Test email sent to ' . $test_email . ': ' . ($result['success'] ? 'Success' : 'Failed'));

            echo json_encode($result);
            exit();
        } catch (Exception $e) {
            echo json_encode(['success' => false, 'message' => 'Error: ' . $e->getMessage()]);
            exit();
        }
    }

    if ($_POST['action'] === 'clearSmtpCredentials') {
        try {
            $clear_fields = ['smtp_host', 'smtp_port', 'smtp_username', 'smtp_password', 'smtp_from_email', 'smtp_from_name'];
            foreach ($clear_fields as $field) {
                setSetting($field, '', $user_id);
            }
            setSetting('smtp_port', '587', $user_id);
            setSetting('smtp_from_name', 'Dashboard System', $user_id);
            setSetting('smtp_encryption', 'tls', $user_id);
            setSetting('smtp_enabled', '0', $user_id);
            setSetting('email_verification_enabled', '0', $user_id);
            setSetting('show_forgot_password', '1', $user_id);

            logActivity($user_id, $username, 'SMTP Cleared', 'SMTP credentials cleared');

            echo json_encode(['success' => true, 'message' => 'SMTP credentials cleared successfully']);
            exit();
        } catch (Exception $e) {
            echo json_encode(\Core\Helpers\ErrorHelper::logAndRespond($e, 'SMTP Settings'));
            exit();
        }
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
    <title>SMTP Setup - Dashboard System</title>

    <!-- CDN Dependencies -->
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css">
    <link rel="stylesheet" href="<?php echo BASE_URL; ?>assets/css/main.css?v=7.0">

    <!-- Mobile-First SMTP Styles -->
    <style>
        :root {
            --smtp-primary: #FF7A00;
            --smtp-success: #10b981;
            --smtp-danger: #ef4444;
            --smtp-bg: #f8fafc;
            --smtp-card-bg: #ffffff;
            --smtp-border: #e2e8f0;
            --smtp-text: #1e293b;
            --smtp-text-muted: #64748b;
        }

        .smtp-cards {
            display: flex;
            flex-direction: column;
            gap: 16px;
            padding-bottom: 100px;
        }

        .smtp-card {
            background: var(--smtp-card-bg);
            border-radius: 16px;
            padding: 20px;
            box-shadow: 0 1px 3px rgba(0,0,0,0.08);
            border: 1px solid var(--smtp-border);
        }

        .smtp-card--highlight {
            border: 2px solid var(--smtp-primary);
            background: linear-gradient(135deg, #fff 0%, #f8fafc 100%);
        }

        .smtp-card__header {
            display: flex;
            align-items: center;
            gap: 12px;
            margin-bottom: 12px;
        }

        .smtp-card__icon {
            width: 44px;
            height: 44px;
            border-radius: 12px;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 20px;
            flex-shrink: 0;
        }

        .smtp-card__icon--mail {
            background: linear-gradient(135deg, #FF7A00, #FF9500);
            color: white;
        }

        .smtp-card__icon--key {
            background: linear-gradient(135deg, #0F172A, #334155);
            color: white;
        }

        .smtp-card__icon--test {
            background: linear-gradient(135deg, #10b981, #059669);
            color: white;
        }

        .smtp-card__title-wrap {
            flex: 1;
            min-width: 0;
        }

        .smtp-card__title {
            font-size: 16px;
            font-weight: 700;
            color: var(--smtp-text);
            margin: 0;
        }

        .smtp-card__status {
            font-size: 12px;
            color: var(--smtp-text-muted);
            display: flex;
            align-items: center;
            gap: 6px;
            margin-top: 2px;
        }

        .smtp-card__desc {
            font-size: 13px;
            color: var(--smtp-text-muted);
            margin: 0 0 16px 0;
            line-height: 1.5;
        }

        .smtp-toggle {
            position: relative;
            display: inline-block;
            width: 52px;
            height: 30px;
            flex-shrink: 0;
        }

        .smtp-toggle input {
            opacity: 0;
            width: 0;
            height: 0;
        }

        .smtp-toggle__slider {
            position: absolute;
            cursor: pointer;
            top: 0; left: 0; right: 0; bottom: 0;
            background-color: #cbd5e1;
            transition: 0.3s;
            border-radius: 30px;
        }

        .smtp-toggle__slider:before {
            position: absolute;
            content: "";
            height: 24px;
            width: 24px;
            left: 3px;
            bottom: 3px;
            background-color: white;
            transition: 0.3s;
            border-radius: 50%;
            box-shadow: 0 2px 4px rgba(0,0,0,0.2);
        }

        .smtp-toggle input:checked + .smtp-toggle__slider {
            background-color: var(--smtp-success);
        }

        .smtp-toggle input:checked + .smtp-toggle__slider:before {
            transform: translateX(22px);
        }

        .smtp-toggles {
            display: flex;
            flex-direction: column;
            gap: 16px;
        }

        .smtp-toggle-item {
            display: flex;
            align-items: center;
            justify-content: space-between;
            padding: 12px 0;
            border-bottom: 1px solid var(--smtp-border);
        }

        .smtp-toggle-item:last-child {
            border-bottom: none;
        }

        .smtp-toggle-item__info {
            flex: 1;
            min-width: 0;
        }

        .smtp-toggle-item__title {
            font-size: 14px;
            font-weight: 600;
            color: var(--smtp-text);
        }

        .smtp-toggle-item__desc {
            font-size: 12px;
            color: var(--smtp-text-muted);
        }

        .smtp-form {
            display: flex;
            flex-direction: column;
            gap: 16px;
        }

        .smtp-field {
            display: flex;
            flex-direction: column;
            gap: 6px;
        }

        .smtp-field__label {
            font-size: 13px;
            font-weight: 600;
            color: var(--smtp-text);
            display: flex;
            align-items: center;
            gap: 8px;
        }

        .smtp-field__label i {
            color: var(--smtp-text-muted);
            width: 16px;
        }

        .smtp-field__input, .smtp-field__select {
            padding: 12px 14px;
            border: 2px solid var(--smtp-border);
            border-radius: 12px;
            font-size: 15px;
            background: #f8fafc;
            transition: all 0.2s;
        }

        .smtp-field__input:focus, .smtp-field__select:focus {
            outline: none;
            border-color: var(--smtp-primary);
            background: white;
        }

        .smtp-field__select {
            cursor: pointer;
        }

        .smtp-field__row {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 12px;
        }

        .smtp-test-form {
            display: flex;
            flex-direction: column;
            gap: 12px;
        }

        .smtp-test-result {
            padding: 16px;
            border-radius: 12px;
            font-size: 14px;
            display: none;
        }

        .smtp-test-result--success {
            background: #d1fae5;
            color: #065f46;
            display: block;
        }

        .smtp-test-result--error {
            background: #fee2e2;
            color: #991b1b;
            display: block;
        }

        .smtp-status-list {
            display: flex;
            flex-direction: column;
            gap: 12px;
        }

        .smtp-status-item {
            display: flex;
            align-items: center;
            gap: 12px;
            padding: 10px 0;
            border-bottom: 1px solid var(--smtp-border);
        }

        .smtp-status-item:last-child {
            border-bottom: none;
        }

        .smtp-status-item__icon {
            font-size: 18px;
            color: var(--smtp-danger);
            width: 24px;
            text-align: center;
        }

        .smtp-status-item__icon--success {
            color: var(--smtp-success);
        }

        .smtp-status-item__name {
            flex: 1;
            font-size: 14px;
            font-weight: 500;
            color: var(--smtp-text);
        }

        .smtp-status-item__badge {
            font-size: 11px;
            font-weight: 700;
            padding: 4px 10px;
            border-radius: 20px;
            background: #fee2e2;
            color: var(--smtp-danger);
        }

        .smtp-status-item__badge--success {
            background: #d1fae5;
            color: var(--smtp-success);
        }

        .smtp-actions {
            position: fixed;
            bottom: 0;
            left: 0;
            right: 0;
            background: white;
            padding: 16px 20px;
            padding-bottom: calc(16px + env(safe-area-inset-bottom));
            display: flex;
            gap: 12px;
            box-shadow: 0 -4px 20px rgba(0,0,0,0.08);
            z-index: 100;
        }

        @media (min-width: 1024px) {
            .smtp-actions {
                position: sticky;
                bottom: 20px;
                left: auto;
                right: auto;
                border-radius: 16px;
                margin-top: 24px;
                box-shadow: 0 4px 20px rgba(0,0,0,0.1);
            }
        }

        .smtp-btn {
            flex: 1;
            padding: 14px 20px;
            border-radius: 12px;
            font-size: 15px;
            font-weight: 700;
            border: none;
            cursor: pointer;
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 8px;
            transition: all 0.2s;
        }

        .smtp-btn--primary {
            background: linear-gradient(135deg, #10b981, #059669);
            color: white;
            box-shadow: 0 4px 12px rgba(16,185,129,0.3);
        }

        .smtp-btn--primary:active {
            transform: scale(0.98);
        }

        .smtp-btn--secondary {
            background: #f1f5f9;
            color: var(--smtp-danger);
        }

        .status-dot {
            width: 8px;
            height: 8px;
            border-radius: 50%;
            display: inline-block;
        }

        .status-dot--disabled { background: #94a3b8; }
        .status-dot--enabled { background: var(--smtp-success); }

        @media (min-width: 768px) {
            .smtp-cards {
                display: grid;
                grid-template-columns: 1fr 1fr;
                gap: 20px;
            }
            .smtp-card:first-child {
                grid-column: 1 / -1;
            }
        }

        @media (min-width: 1024px) {
            .smtp-cards {
                grid-template-columns: 1fr 1fr 1fr;
            }
        }
    </style>
</head>
<body>
    <?php include '../system/mobile-menu.php'; ?>

    <div class="app-container">
        <?php include '../system/sidebar.php'; ?>

        <!-- Main Content -->
        <div class="main-content">
            <div class="breadcrumb">
                <a href="../dashboard/"><i class="fas fa-home"></i> Dashboard</a>
                <span class="breadcrumb-sep">/</span>
                <span>System</span>
                <span class="breadcrumb-sep">/</span>
                <span>SMTP Setup</span>
            </div>
            <div class="header">
                <h1><i class="fas fa-envelope"></i> SMTP Email Setup</h1>
                <?php include '../system/notifications_bell.php'; ?>
            </div>

            <!-- Loading Skeleton -->
            <div id="loadingSkeleton">
                <div class="skeleton-card skeleton-card-mb">
                    <div class="skeleton skeleton-text-large skeleton-w-50 skeleton-mb-md"></div>
                    <div class="skeleton skeleton-text skeleton-w-70"></div>
                </div>
            </div>

            <!-- SMTP Content -->
            <div id="smtpContent" class="initially-hidden">

                <!-- Mobile-First Card Stack -->
                <div class="smtp-cards">

                    <!-- Card 1: Master Toggle with All Settings -->
                    <div class="smtp-card smtp-card--highlight">
                        <div class="smtp-card__header">
                            <div class="smtp-card__icon smtp-card__icon--mail">
                                <i class="fas fa-envelope"></i>
                            </div>
                            <div class="smtp-card__title-wrap">
                                <h3 class="smtp-card__title">SMTP Email</h3>
                                <span class="smtp-card__status" id="smtpToggleStatus">
                                    <span class="status-dot status-dot--disabled"></span> Disabled
                                </span>
                            </div>
                            <label class="smtp-toggle">
                                <input type="checkbox" id="smtpEnabled">
                                <span class="smtp-toggle__slider"></span>
                            </label>
                        </div>
                        <p class="smtp-card__desc">Send OTP verification and password reset emails</p>

                        <div class="smtp-toggles">
                            <div class="smtp-toggle-item">
                                <div class="smtp-toggle-item__info">
                                    <div class="smtp-toggle-item__title">Email Verification</div>
                                    <div class="smtp-toggle-item__desc">Require OTP on signup</div>
                                </div>
                                <label class="smtp-toggle">
                                    <input type="checkbox" id="emailVerificationEnabled">
                                    <span class="smtp-toggle__slider"></span>
                                </label>
                            </div>
                            <div class="smtp-toggle-item">
                                <div class="smtp-toggle-item__info">
                                    <div class="smtp-toggle-item__title">Forgot Password</div>
                                    <div class="smtp-toggle-item__desc">Show link on login page</div>
                                </div>
                                <label class="smtp-toggle">
                                    <input type="checkbox" id="showForgotPassword">
                                    <span class="smtp-toggle__slider"></span>
                                </label>
                            </div>
                        </div>
                    </div>

                    <!-- Card 2: Credentials -->
                    <div class="smtp-card">
                        <div class="smtp-card__header">
                            <div class="smtp-card__icon smtp-card__icon--key">
                                <i class="fas fa-key"></i>
                            </div>
                            <h3 class="smtp-card__title">Credentials</h3>
                        </div>

                        <div class="smtp-form">
                            <div class="smtp-field">
                                <label class="smtp-field__label"><i class="fas fa-server"></i> SMTP Host</label>
                                <input type="text" id="smtpHost" class="smtp-field__input" placeholder="e.g. smtp.gmail.com">
                            </div>

                            <div class="smtp-field__row">
                                <div class="smtp-field">
                                    <label class="smtp-field__label"><i class="fas fa-hashtag"></i> Port</label>
                                    <input type="text" id="smtpPort" class="smtp-field__input" placeholder="587">
                                </div>
                                <div class="smtp-field">
                                    <label class="smtp-field__label"><i class="fas fa-lock"></i> Encryption</label>
                                    <select id="smtpEncryption" class="smtp-field__select">
                                        <option value="tls">TLS (587)</option>
                                        <option value="ssl">SSL (465)</option>
                                    </select>
                                </div>
                            </div>

                            <div class="smtp-field">
                                <label class="smtp-field__label"><i class="fas fa-user"></i> Username</label>
                                <input type="text" id="smtpUsername" class="smtp-field__input" placeholder="your@email.com">
                            </div>

                            <div class="smtp-field">
                                <label class="smtp-field__label"><i class="fas fa-key"></i> Password</label>
                                <input type="password" id="smtpPassword" class="smtp-field__input" placeholder="App password">
                            </div>

                            <div class="smtp-field__row">
                                <div class="smtp-field">
                                    <label class="smtp-field__label"><i class="fas fa-at"></i> From Email</label>
                                    <input type="text" id="smtpFromEmail" class="smtp-field__input" placeholder="noreply@domain.com">
                                </div>
                                <div class="smtp-field">
                                    <label class="smtp-field__label"><i class="fas fa-tag"></i> From Name</label>
                                    <input type="text" id="smtpFromName" class="smtp-field__input" placeholder="System Name">
                                </div>
                            </div>
                        </div>
                    </div>

                    <!-- Card 3: Test & Status -->
                    <div class="smtp-card">
                        <div class="smtp-card__header">
                            <div class="smtp-card__icon smtp-card__icon--test">
                                <i class="fas fa-plug"></i>
                            </div>
                            <h3 class="smtp-card__title">Status & Test</h3>
                        </div>

                        <div class="smtp-status-list">
                            <div class="smtp-status-item">
                                <i class="fas fa-server smtp-status-item__icon" id="statusHostIcon"></i>
                                <span class="smtp-status-item__name">SMTP Host</span>
                                <span class="smtp-status-item__badge" id="statusHost">Not Set</span>
                            </div>
                            <div class="smtp-status-item">
                                <i class="fas fa-user smtp-status-item__icon" id="statusCredsIcon"></i>
                                <span class="smtp-status-item__name">Credentials</span>
                                <span class="smtp-status-item__badge" id="statusCreds">Not Set</span>
                            </div>
                            <div class="smtp-status-item">
                                <i class="fas fa-lock smtp-status-item__icon" id="statusEncIcon"></i>
                                <span class="smtp-status-item__name">Encryption</span>
                                <span class="smtp-status-item__badge" id="statusEnc">TLS (587)</span>
                            </div>
                        </div>

                        <div class="smtp-test-form" style="margin-top: 20px; padding-top: 16px; border-top: 1px solid var(--smtp-border);">
                            <label class="smtp-field__label"><i class="fas fa-paper-plane"></i> Test Email</label>
                            <input type="email" id="testEmail" class="smtp-field__input" placeholder="Enter email to test">
                            <div id="testResult" class="smtp-test-result"></div>
                            <button class="smtp-btn smtp-btn--primary" onclick="testSmtpEmail()" style="margin-top: 8px;">
                                <i class="fas fa-paper-plane"></i> Send Test
                            </button>
                        </div>
                    </div>

                </div>

                <!-- Sticky Bottom Actions -->
                <div class="smtp-actions">
                    <button class="smtp-btn smtp-btn--secondary" onclick="clearSmtpCredentials()">
                        <i class="fas fa-trash"></i> Clear
                    </button>
                    <button class="smtp-btn smtp-btn--primary" onclick="saveSmtpSettings()">
                        <i class="fas fa-save"></i> Save Settings
                    </button>
                </div>

            </div>
        </div>
    </div>

    <script src="https://code.jquery.com/jquery-3.7.1.min.js"></script>
    <script src="<?php echo BASE_URL; ?>assets/vendor/sweetalert2/sweetalert2.all.min.js"></script>

    <script>
        $(document).ready(function() { loadSmtpSettings(); });

        function loadSmtpSettings() {
            $('#loadingSkeleton').show();
            $('#smtpContent').hide();

            $.ajax({
                url: '', method: 'POST',
                data: { action: 'getSmtpSettings' },
                dataType: 'json',
                success: function(response) {
                    setTimeout(() => {
                        $('#loadingSkeleton').hide();
                        $('#smtpContent').fadeIn(300);
                    }, 400);

                    if (response.success) {
                        const d = response.data;

                        // Toggles
                        $('#smtpEnabled').prop('checked', d.smtp_enabled === '1');
                        updateToggleStatus('smtpToggleStatus', d.smtp_enabled === '1');
                        $('#emailVerificationEnabled').prop('checked', d.email_verification_enabled === '1');
                        updateToggleStatus('verificationToggleStatus', d.email_verification_enabled === '1');
                        $('#showForgotPassword').prop('checked', d.show_forgot_password === '1');
                        updateToggleStatus('forgotPasswordToggleStatus', d.show_forgot_password === '1');

                        // Credentials (show host/port/from for convenience, mask sensitive)
                        if (d.smtp_host) $('#smtpHost').val(d.smtp_host);
                        if (d.smtp_port) $('#smtpPort').val(d.smtp_port);
                        $('#smtpEncryption').val(d.smtp_encryption || 'tls');
                        if (d.has_username) $('#smtpUsername').val('********');
                        if (d.has_password) $('#smtpPassword').val('********');
                        if (d.smtp_from_email) $('#smtpFromEmail').val(d.smtp_from_email);
                        if (d.smtp_from_name) $('#smtpFromName').val(d.smtp_from_name);

                        // Status card - mobile-first UI
                        $('#statusHost').text(d.smtp_host || 'Not Set');
                        $('#statusHost').toggleClass('smtp-status-item__badge--success', !!d.smtp_host);
                        $('#statusHostIcon').toggleClass('smtp-status-item__icon--success', !!d.smtp_host);

                        const credsConfigured = d.has_username && d.has_password;
                        $('#statusCreds').text(credsConfigured ? 'Configured' : 'Not Set');
                        $('#statusCreds').toggleClass('smtp-status-item__badge--success', credsConfigured);
                        $('#statusCredsIcon').toggleClass('smtp-status-item__icon--success', credsConfigured);

                        $('#statusEnc').text((d.smtp_encryption || 'tls').toUpperCase() + ' (' + (d.smtp_port || '587') + ')');
                    }
                },
                error: function() {
                    $('#loadingSkeleton').hide();
                    $('#smtpContent').show();
                }
            });
        }

        function saveSmtpSettings() {
            Swal.fire({ title: 'Saving...', allowOutsideClick: false, didOpen: () => Swal.showLoading() });

            $.ajax({
                url: '', method: 'POST',
                data: {
                    action: 'saveSmtpSettings',
                    smtp_enabled: $('#smtpEnabled').is(':checked') ? '1' : '0',
                    smtp_host: $('#smtpHost').val(),
                    smtp_port: $('#smtpPort').val(),
                    smtp_username: $('#smtpUsername').val(),
                    smtp_password: $('#smtpPassword').val(),
                    smtp_from_email: $('#smtpFromEmail').val(),
                    smtp_from_name: $('#smtpFromName').val(),
                    smtp_encryption: $('#smtpEncryption').val(),
                    email_verification_enabled: $('#emailVerificationEnabled').is(':checked') ? '1' : '0',
                    show_forgot_password: $('#showForgotPassword').is(':checked') ? '1' : '0'
                },
                dataType: 'json',
                success: function(response) {
                    Swal.close();
                    if (response.success) {
                        Swal.fire({ icon: 'success', title: 'Saved!', text: response.message, timer: 2000, showConfirmButton: false });
                        loadSmtpSettings();
                    } else {
                        Swal.fire({ icon: 'error', title: 'Error', text: response.message });
                    }
                },
                error: function() {
                    Swal.close();
                    Swal.fire({ icon: 'error', title: 'Error', text: 'Failed to save settings' });
                }
            });
        }

        function sendTestEmail() {
            const email = $('#testEmail').val().trim();
            if (!email) {
                Swal.fire({ icon: 'warning', title: 'Enter Email', text: 'Please enter an email address to send the test to.' });
                return;
            }

            Swal.fire({ title: 'Sending Test Email...', text: 'This may take a few seconds', allowOutsideClick: false, didOpen: () => Swal.showLoading() });

            $.ajax({
                url: '', method: 'POST',
                data: { action: 'testSmtpEmail', test_email: email },
                dataType: 'json',
                timeout: 30000,
                success: function(response) {
                    Swal.close();
                    if (response.success) {
                        Swal.fire({ icon: 'success', title: 'Test Email Sent!', text: 'Check your inbox at ' + email });
                    } else {
                        Swal.fire({ icon: 'error', title: 'Failed', text: response.message });
                    }
                },
                error: function() {
                    Swal.close();
                    Swal.fire({ icon: 'error', title: 'Error', text: 'Request timed out. Check your SMTP settings.' });
                }
            });
        }

        function clearSmtpCredentials() {
            Swal.fire({
                title: 'Clear SMTP Credentials?',
                text: 'This will remove all SMTP settings and disable email.',
                icon: 'warning',
                showCancelButton: true,
                confirmButtonColor: '#CC6200',
                confirmButtonText: 'Yes, Clear All'
            }).then((result) => {
                if (result.isConfirmed) {
                    $.ajax({
                        url: '', method: 'POST',
                        data: { action: 'clearSmtpCredentials' },
                        dataType: 'json',
                        success: function(response) {
                            if (response.success) {
                                Swal.fire({ icon: 'success', title: 'Cleared!', text: response.message, timer: 2000, showConfirmButton: false });
                                loadSmtpSettings();
                            }
                        }
                    });
                }
            });
        }

        function updateToggleStatus(elementId, isEnabled) {
            const el = document.getElementById(elementId);
            if (!el) return;

            const dot = el.querySelector('.status-dot');
            if (!dot) {
                // New UI structure - simple text update
                el.innerHTML = isEnabled
                    ? '<span class="status-dot status-dot--enabled"></span> Enabled'
                    : '<span class="status-dot status-dot--disabled"></span> Disabled';
                return;
            }

            // Legacy structure fallback
            const text = el.querySelector('.status-text');
            if (isEnabled) {
                dot.classList.remove('status-disabled');
                dot.classList.add('status-enabled');
                if (text) {
                    text.textContent = 'Enabled';
                    text.className = 'status-text text-success';
                }
            } else {
                dot.classList.remove('status-enabled');
                dot.classList.add('status-disabled');
                if (text) {
                    text.textContent = 'Disabled';
                    text.className = 'status-text text-muted';
                }
            }
        }

        $.ajaxSetup({
            headers: { 'X-CSRF-Token': $('meta[name="csrf-token"]').attr('content') }
        });

        // Toggle listeners for new mobile UI
        $(document).on('change', '#smtpEnabled', function() {
            const statusEl = document.getElementById('smtpToggleStatus');
            if (statusEl) {
                statusEl.innerHTML = this.checked
                    ? '<span class="status-dot status-dot--enabled"></span> Enabled'
                    : '<span class="status-dot status-dot--disabled"></span> Disabled';
            }
        });

        function testSmtpEmail() {
            const email = $('#testEmail').val().trim();
            const $result = $('#testResult');

            if (!email) {
                $result.removeClass('smtp-test-result--success').addClass('smtp-test-result--error').text('Please enter an email address');
                return;
            }

            $result.removeClass('smtp-test-result--success smtp-test-result--error').text('Sending...');

            $.ajax({
                url: '', method: 'POST',
                data: { action: 'testSmtpEmail', test_email: email },
                dataType: 'json',
                timeout: 30000,
                success: function(response) {
                    if (response.success) {
                        const safeEmail = $('<span>').text(email).html();
                        $result.removeClass('smtp-test-result--error').addClass('smtp-test-result--success')
                            .html('<i class="fas fa-check-circle"></i> Test email sent! Check ' + safeEmail);
                    } else {
                        const safeMsg = $('<span>').text(response.message || 'Failed to send test email').html();
                        $result.removeClass('smtp-test-result--success').addClass('smtp-test-result--error')
                            .html('<i class="fas fa-times-circle"></i> ' + safeMsg);
                    }
                },
                error: function() {
                    $result.removeClass('smtp-test-result--success').addClass('smtp-test-result--error')
                        .html('<i class="fas fa-times-circle"></i> Connection timeout. Check SMTP settings.');
                }
            });
        }
    </script>
</body>
</html>
