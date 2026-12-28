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
$current_page = 'oauth_setup';

// Only admins can access this page
// Handle AJAX requests
if (isset($_POST['action'])) {
    header('Content-Type: application/json');
    \Core\Helpers\SecurityHelper::requireValidCSRF();

    if ($_POST['action'] === 'getOAuthSettings') {
        try {
            $enabled = getSetting('google_oauth_enabled', '0');
            $client_id = getSetting('google_client_id', '');
            $client_secret = getSetting('google_client_secret', '');
            $redirect_uri = getSetting('google_redirect_uri', '');

            // Mask credentials - show only if they exist (as masked)
            $has_client_id = !empty($client_id);
            $has_client_secret = !empty($client_secret);
            $has_redirect_uri = !empty($redirect_uri);

            echo json_encode([
                'success' => true,
                'data' => [
                    'google_oauth_enabled' => $enabled,
                    'has_client_id' => $has_client_id,
                    'has_client_secret' => $has_client_secret,
                    'has_redirect_uri' => $has_redirect_uri,
                    'redirect_uri_display' => $has_redirect_uri ? str_repeat('*', strlen($redirect_uri)) : ''
                ]
            ]);
            exit();
        } catch (Exception $e) {
            echo json_encode(\Core\Helpers\ErrorHelper::logAndRespond($e, 'OAuth Settings'));
            exit();
        }
    }

    if ($_POST['action'] === 'saveOAuthSettings') {
        try {
            $enabled = (isset($_POST['google_oauth_enabled']) && $_POST['google_oauth_enabled'] === '1') ? '1' : '0';
            $client_id = isset($_POST['google_client_id']) ? trim($_POST['google_client_id']) : '';
            $client_secret = isset($_POST['google_client_secret']) ? trim($_POST['google_client_secret']) : '';
            $redirect_uri = isset($_POST['google_redirect_uri']) ? trim($_POST['google_redirect_uri']) : '';

            if ($redirect_uri !== '' && $redirect_uri !== '********') {
                $scheme = parse_url($redirect_uri, PHP_URL_SCHEME);
                if (!filter_var($redirect_uri, FILTER_VALIDATE_URL) || !in_array(strtolower((string)$scheme), ['http', 'https'], true)) {
                    echo json_encode(['success' => false, 'message' => 'Redirect URI must be a valid http:// or https:// URL']);
                    exit();
                }
            }

            // Save enabled/disabled toggle
            setSetting('google_oauth_enabled', $enabled, $user_id);

            // Only update credentials if new values are provided (not empty or masked placeholder)
            if ($client_id !== '' && $client_id !== '********') {
                setSetting('google_client_id', $client_id, $user_id);
            }
            if ($client_secret !== '' && $client_secret !== '********') {
                setSetting('google_client_secret', $client_secret, $user_id);
            }
            if ($redirect_uri !== '' && $redirect_uri !== '********') {
                setSetting('google_redirect_uri', $redirect_uri, $user_id);
            }

            // Log activity
            $statusText = $enabled === '1' ? 'enabled' : 'disabled';
            logActivity($user_id, $username, 'OAuth Settings Updated', "Google OAuth $statusText");

            echo json_encode([
                'success' => true,
                'message' => 'Google OAuth settings saved successfully'
            ]);
            exit();
        } catch (Exception $e) {
            echo json_encode(\Core\Helpers\ErrorHelper::logAndRespond($e, 'OAuth Settings'));
            exit();
        }
    }

    if ($_POST['action'] === 'clearOAuthCredentials') {
        try {
            setSetting('google_client_id', '', $user_id);
            setSetting('google_client_secret', '', $user_id);
            setSetting('google_redirect_uri', '', $user_id);
            setSetting('google_oauth_enabled', '0', $user_id);

            logActivity($user_id, $username, 'OAuth Credentials Cleared', 'Google OAuth credentials removed');

            echo json_encode([
                'success' => true,
                'message' => 'Google OAuth credentials cleared successfully'
            ]);
            exit();
        } catch (Exception $e) {
            echo json_encode(\Core\Helpers\ErrorHelper::logAndRespond($e, 'OAuth Settings'));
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
    <meta name="csrf-token" content="<?php echo htmlspecialchars(generateCSRFToken(), ENT_QUOTES, 'UTF-8'); ?>">
    <meta name="apple-mobile-web-app-capable" content="yes">
    <meta name="mobile-web-app-capable" content="yes">
    <title>Google OAuth Setup - Dashboard System</title>

    <!-- CDN Dependencies -->
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css">
    <link rel="stylesheet" href="<?php echo BASE_URL; ?>assets/css/main.css?v=7.0">

    <!-- Mobile-First OAuth Styles -->
    <style>
        :root {
            --oauth-google: #4285F4;
            --oauth-success: #10b981;
            --oauth-danger: #ef4444;
            --oauth-warning: #f59e0b;
            --oauth-bg: #f8fafc;
            --oauth-card-bg: #ffffff;
            --oauth-border: #e2e8f0;
            --oauth-text: #1e293b;
            --oauth-text-muted: #64748b;
        }

        /* Card Container */
        .oauth-cards {
            display: flex;
            flex-direction: column;
            gap: 16px;
            padding-bottom: 100px; /* Space for sticky actions */
        }

        /* Base Card Style */
        .oauth-card {
            background: var(--oauth-card-bg);
            border-radius: 16px;
            padding: 20px;
            box-shadow: 0 1px 3px rgba(0,0,0,0.08);
            border: 1px solid var(--oauth-border);
        }

        .oauth-card--highlight {
            border: 2px solid var(--oauth-google);
            background: linear-gradient(135deg, #fff 0%, #f8fafc 100%);
        }

        /* Card Header */
        .oauth-card__header {
            display: flex;
            align-items: center;
            gap: 12px;
            margin-bottom: 12px;
        }

        .oauth-card__icon {
            width: 44px;
            height: 44px;
            border-radius: 12px;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 20px;
            flex-shrink: 0;
        }

        .oauth-card__icon--google {
            background: linear-gradient(135deg, #4285F4, #34A853);
            color: white;
        }

        .oauth-card__icon--key {
            background: linear-gradient(135deg, #FF7A00, #FF9500);
            color: white;
        }

        .oauth-card__icon--status {
            background: linear-gradient(135deg, #0F172A, #334155);
            color: white;
        }

        .oauth-card__title-wrap {
            flex: 1;
            min-width: 0;
        }

        .oauth-card__title {
            font-size: 16px;
            font-weight: 700;
            color: var(--oauth-text);
            margin: 0;
        }

        .oauth-card__status {
            font-size: 12px;
            color: var(--oauth-text-muted);
            display: flex;
            align-items: center;
            gap: 6px;
            margin-top: 2px;
        }

        .oauth-card__desc {
            font-size: 13px;
            color: var(--oauth-text-muted);
            margin: 0;
            line-height: 1.5;
        }

        /* Toggle Switch */
        .oauth-toggle {
            position: relative;
            display: inline-block;
            width: 52px;
            height: 30px;
            flex-shrink: 0;
        }

        .oauth-toggle input {
            opacity: 0;
            width: 0;
            height: 0;
        }

        .oauth-toggle__slider {
            position: absolute;
            cursor: pointer;
            top: 0;
            left: 0;
            right: 0;
            bottom: 0;
            background-color: #cbd5e1;
            transition: 0.3s;
            border-radius: 30px;
        }

        .oauth-toggle__slider:before {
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

        .oauth-toggle input:checked + .oauth-toggle__slider {
            background-color: var(--oauth-success);
        }

        .oauth-toggle input:checked + .oauth-toggle__slider:before {
            transform: translateX(22px);
        }

        /* Form Styles */
        .oauth-form {
            display: flex;
            flex-direction: column;
            gap: 16px;
        }

        .oauth-field {
            display: flex;
            flex-direction: column;
            gap: 6px;
        }

        .oauth-field__label {
            font-size: 13px;
            font-weight: 600;
            color: var(--oauth-text);
            display: flex;
            align-items: center;
            gap: 8px;
        }

        .oauth-field__label i {
            color: var(--oauth-text-muted);
            width: 16px;
        }

        .oauth-field__status {
            margin-left: auto;
        }

        .oauth-field__input {
            padding: 12px 14px;
            border: 2px solid var(--oauth-border);
            border-radius: 12px;
            font-size: 15px;
            font-family: 'Courier New', monospace;
            background: #f8fafc;
            transition: all 0.2s;
        }

        .oauth-field__input:focus {
            outline: none;
            border-color: var(--oauth-google);
            background: white;
        }

        .oauth-field__hint {
            font-size: 11px;
            color: var(--oauth-danger);
            display: flex;
            align-items: center;
            gap: 4px;
        }

        /* Status List */
        .oauth-status-list {
            display: flex;
            flex-direction: column;
            gap: 12px;
        }

        .oauth-status-item {
            display: flex;
            align-items: center;
            gap: 12px;
            padding: 10px 0;
            border-bottom: 1px solid var(--oauth-border);
        }

        .oauth-status-item:last-child {
            border-bottom: none;
        }

        .oauth-status-item__icon {
            font-size: 18px;
            color: var(--oauth-danger);
            width: 24px;
            text-align: center;
        }

        .oauth-status-item__icon.text-success {
            color: var(--oauth-success);
        }

        .oauth-status-item__name {
            flex: 1;
            font-size: 14px;
            font-weight: 500;
            color: var(--oauth-text);
        }

        .oauth-status-item__badge {
            font-size: 11px;
            font-weight: 700;
            padding: 4px 10px;
            border-radius: 20px;
            background: #fee2e2;
            color: var(--oauth-danger);
        }

        .oauth-status-item__badge.active {
            background: #d1fae5;
            color: var(--oauth-success);
        }

        /* Sticky Action Bar */
        .oauth-actions {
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
            .oauth-actions {
                position: sticky;
                bottom: 20px;
                left: auto;
                right: auto;
                border-radius: 16px;
                margin-top: 24px;
                box-shadow: 0 4px 20px rgba(0,0,0,0.1);
            }
        }

        .oauth-btn {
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

        .oauth-btn--primary {
            background: linear-gradient(135deg, #10b981, #059669);
            color: white;
            box-shadow: 0 4px 12px rgba(16,185,129,0.3);
        }

        .oauth-btn--primary:active {
            transform: scale(0.98);
            box-shadow: 0 2px 8px rgba(16,185,129,0.3);
        }

        .oauth-btn--secondary {
            background: #f1f5f9;
            color: var(--oauth-danger);
        }

        .oauth-btn--secondary:active {
            background: #fee2e2;
        }

        /* Status Dots */
        .status-dot {
            width: 8px;
            height: 8px;
            border-radius: 50%;
            display: inline-block;
        }

        .status-dot.status-disabled {
            background: #94a3b8;
        }

        .status-dot.status-enabled {
            background: var(--oauth-success);
        }

        /* Desktop Layout */
        @media (min-width: 768px) {
            .oauth-cards {
                display: grid;
                grid-template-columns: 1fr 1fr;
                gap: 20px;
            }

            .oauth-card:first-child {
                grid-column: 1 / -1;
            }

            .oauth-card__title {
                font-size: 18px;
            }
        }

        @media (min-width: 1024px) {
            .oauth-cards {
                grid-template-columns: 1fr 1fr 1fr;
                gap: 24px;
            }

            .oauth-card:first-child {
                grid-column: 1 / -1;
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
                <span>OAuth Setup</span>
            </div>
            <div class="header">
                <h1><i class="fab fa-google"></i> Google OAuth Setup</h1>
                <?php include '../system/notifications_bell.php'; ?>
            </div>

            <!-- Loading Skeleton -->
            <div id="loadingSkeleton">
                <div class="skeleton-card skeleton-card-mb">
                    <div class="skeleton skeleton-text-large skeleton-w-60 skeleton-mb-md"></div>
                    <div class="skeleton skeleton-text skeleton-w-80 skeleton-mb-sm"></div>
                    <div class="skeleton skeleton-text skeleton-w-70"></div>
                </div>
                <div class="dashboard-grid-4 skeleton-grid-mb">
                    <div class="skeleton-card">
                        <div class="skeleton skeleton-icon skeleton-mb-md"></div>
                        <div class="skeleton skeleton-text skeleton-w-60"></div>
                    </div>
                    <div class="skeleton-card">
                        <div class="skeleton skeleton-icon skeleton-mb-md"></div>
                        <div class="skeleton skeleton-text skeleton-w-60"></div>
                    </div>
                </div>
            </div>

            <!-- OAuth Settings Content -->
            <div id="oauthContent" class="initially-hidden">

                <!-- Mobile-First Card Stack -->
                <div class="oauth-cards">

                    <!-- Card 1: Master Toggle -->
                    <div class="oauth-card oauth-card--highlight">
                        <div class="oauth-card__header">
                            <div class="oauth-card__icon oauth-card__icon--google">
                                <i class="fab fa-google"></i>
                            </div>
                            <div class="oauth-card__title-wrap">
                                <h3 class="oauth-card__title">Google Login</h3>
                                <span class="oauth-card__status" id="oauthToggleStatus">
                                    <span class="status-dot status-disabled"></span> Disabled
                                </span>
                            </div>
                            <label class="oauth-toggle">
                                <input type="checkbox" id="googleOAuthEnabled">
                                <span class="oauth-toggle__slider"></span>
                            </label>
                        </div>
                        <p class="oauth-card__desc">Allow users to sign in with their Google account</p>
                    </div>

                    <!-- Card 2: Credentials -->
                    <div class="oauth-card">
                        <div class="oauth-card__header">
                            <div class="oauth-card__icon oauth-card__icon--key">
                                <i class="fas fa-key"></i>
                            </div>
                            <h3 class="oauth-card__title">Credentials</h3>
                        </div>

                        <div class="oauth-form">
                            <div class="oauth-field">
                                <label class="oauth-field__label">
                                    <i class="fas fa-id-card"></i> Client ID
                                    <span class="oauth-field__status" id="clientIdStatus"></span>
                                </label>
                                <input type="text" id="googleClientId" class="oauth-field__input" placeholder="Enter Google Client ID" autocomplete="off">
                            </div>

                            <div class="oauth-field">
                                <label class="oauth-field__label">
                                    <i class="fas fa-lock"></i> Client Secret
                                    <span class="oauth-field__status" id="clientSecretStatus"></span>
                                </label>
                                <input type="password" id="googleClientSecret" class="oauth-field__input" placeholder="Enter Google Client Secret" autocomplete="off">
                            </div>

                            <div class="oauth-field">
                                <label class="oauth-field__label">
                                    <i class="fas fa-link"></i> Redirect URI
                                    <span class="oauth-field__status" id="redirectUriStatus"></span>
                                </label>
                                <input type="text" id="googleRedirectUri" class="oauth-field__input" placeholder="<?php echo BASE_URL; ?>modules/auth/callback.php" autocomplete="off">
                                <small class="oauth-field__hint">
                                    <i class="fas fa-exclamation-triangle"></i> Must match exactly in Google Cloud Console
                                </small>
                            </div>
                        </div>
                    </div>

                    <!-- Card 3: Status Overview -->
                    <div class="oauth-card">
                        <div class="oauth-card__header">
                            <div class="oauth-card__icon oauth-card__icon--status">
                                <i class="fas fa-clipboard-check"></i>
                            </div>
                            <h3 class="oauth-card__title">Status</h3>
                        </div>
                        <div class="oauth-status-list">
                            <div class="oauth-status-item" id="statusOAuth">
                                <i class="fas fa-times-circle oauth-status-item__icon"></i>
                                <span class="oauth-status-item__name">OAuth Feature</span>
                                <span class="oauth-status-item__badge">Disabled</span>
                            </div>
                            <div class="oauth-status-item" id="statusClientId">
                                <i class="fas fa-times-circle oauth-status-item__icon"></i>
                                <span class="oauth-status-item__name">Client ID</span>
                                <span class="oauth-status-item__badge">Not Set</span>
                            </div>
                            <div class="oauth-status-item" id="statusClientSecret">
                                <i class="fas fa-times-circle oauth-status-item__icon"></i>
                                <span class="oauth-status-item__name">Client Secret</span>
                                <span class="oauth-status-item__badge">Not Set</span>
                            </div>
                            <div class="oauth-status-item" id="statusRedirectUri">
                                <i class="fas fa-times-circle oauth-status-item__icon"></i>
                                <span class="oauth-status-item__name">Redirect URI</span>
                                <span class="oauth-status-item__badge">Not Set</span>
                            </div>
                        </div>
                    </div>

                </div>

                <!-- Sticky Bottom Action Bar -->
                <div class="oauth-actions">
                    <button class="oauth-btn oauth-btn--secondary" onclick="clearCredentials()">
                        <i class="fas fa-trash"></i> Clear
                    </button>
                    <button class="oauth-btn oauth-btn--primary" onclick="saveOAuthSettings()">
                        <i class="fas fa-save"></i> Save Settings
                    </button>
                </div>

            </div>
        </div>
    </div>

    <script src="https://code.jquery.com/jquery-3.7.1.min.js"></script>
    <script src="<?php echo BASE_URL; ?>assets/vendor/sweetalert2/sweetalert2.all.min.js"></script>

    <script>
        $(document).ready(function() {
            const csrfToken = $('meta[name="csrf-token"]').attr('content');
            if (csrfToken) {
                $.ajaxSetup({ headers: { 'X-CSRF-Token': csrfToken } });
            }
            loadOAuthSettings();
        });

        function loadOAuthSettings() {
            $('#loadingSkeleton').show();
            $('#oauthContent').hide();

            $.ajax({
                url: '',
                method: 'POST',
                data: { action: 'getOAuthSettings' },
                dataType: 'json',
                success: function(response) {
                    setTimeout(() => {
                        $('#loadingSkeleton').hide();
                        $('#oauthContent').fadeIn(300);
                    }, 500);

                    if (response.success) {
                        const data = response.data;

                        // Set toggle
                        const isEnabled = data.google_oauth_enabled === '1';
                        document.getElementById('googleOAuthEnabled').checked = isEnabled;
                        updateOAuthToggleStatus(isEnabled);

                        // Clear input fields (credentials stay hidden)
                        document.getElementById('googleClientId').value = '';
                        document.getElementById('googleClientSecret').value = '';
                        document.getElementById('googleRedirectUri').value = '';

                        // Update placeholders to show status
                        document.getElementById('googleClientId').placeholder = data.has_client_id ? '••••••••••••••••••••••• (saved)' : 'Enter Google Client ID';
                        document.getElementById('googleClientSecret').placeholder = data.has_client_secret ? '••••••••••••••••••••••• (saved)' : 'Enter Google Client Secret';
                        document.getElementById('googleRedirectUri').placeholder = data.has_redirect_uri ? '••••••••••••••••••••••• (saved)' : 'e.g. http://localhost/lipa/modules/auth/callback.php';

                        // Update status badges
                        updateStatusBadge('statusOAuth', isEnabled);
                        updateStatusBadge('statusClientId', data.has_client_id);
                        updateStatusBadge('statusClientSecret', data.has_client_secret);
                        updateStatusBadge('statusRedirectUri', data.has_redirect_uri);

                        // Update credential status indicators
                        updateCredentialStatus('clientIdStatus', data.has_client_id);
                        updateCredentialStatus('clientSecretStatus', data.has_client_secret);
                        updateCredentialStatus('redirectUriStatus', data.has_redirect_uri);
                    } else {
                        Swal.fire({ icon: 'error', title: 'Error', text: response.message || 'Failed to load settings' });
                    }
                },
                error: function() {
                    $('#loadingSkeleton').hide();
                    $('#oauthContent').show();
                    Swal.fire({ icon: 'error', title: 'Connection Error', text: 'Could not connect to server.' });
                }
            });
        }

        function saveOAuthSettings() {
            const enabled = document.getElementById('googleOAuthEnabled').checked ? '1' : '0';
            const clientId = document.getElementById('googleClientId').value.trim();
            const clientSecret = document.getElementById('googleClientSecret').value.trim();
            const redirectUri = document.getElementById('googleRedirectUri').value.trim();

            Swal.fire({
                title: 'Saving OAuth Settings...',
                allowOutsideClick: false,
                didOpen: () => { Swal.showLoading(); }
            });

            $.ajax({
                url: '',
                method: 'POST',
                data: {
                    action: 'saveOAuthSettings',
                    google_oauth_enabled: enabled,
                    google_client_id: clientId,
                    google_client_secret: clientSecret,
                    google_redirect_uri: redirectUri
                },
                dataType: 'json',
                success: function(response) {
                    Swal.close();
                    if (response.success) {
                        Swal.fire({
                            icon: 'success',
                            title: 'Success!',
                            text: response.message,
                            timer: 2000,
                            showConfirmButton: false
                        });
                        // Reload to update status
                        setTimeout(() => loadOAuthSettings(), 2100);
                    } else {
                        Swal.fire({ icon: 'error', title: 'Error', text: response.message });
                    }
                },
                error: function() {
                    Swal.close();
                    Swal.fire({ icon: 'error', title: 'Error', text: 'Failed to save settings.' });
                }
            });
        }

        function clearCredentials() {
            Swal.fire({
                title: 'Clear All Credentials?',
                text: 'This will remove all Google OAuth credentials and disable the feature.',
                icon: 'warning',
                showCancelButton: true,
                confirmButtonColor: 'var(--danger)',
                confirmButtonText: 'Yes, clear all!',
                cancelButtonText: 'Cancel'
            }).then((result) => {
                if (result.isConfirmed) {
                    $.ajax({
                        url: '',
                        method: 'POST',
                        data: { action: 'clearOAuthCredentials' },
                        dataType: 'json',
                        success: function(response) {
                            if (response.success) {
                                Swal.fire({
                                    icon: 'success',
                                    title: 'Cleared!',
                                    text: response.message,
                                    timer: 2000,
                                    showConfirmButton: false
                                });
                                setTimeout(() => loadOAuthSettings(), 2100);
                            } else {
                                Swal.fire({ icon: 'error', title: 'Error', text: response.message });
                            }
                        }
                    });
                }
            });
        }

        function updateOAuthToggleStatus(isEnabled) {
            const statusElement = document.getElementById('oauthToggleStatus');
            const statusDot = statusElement.querySelector('.status-dot');

            if (isEnabled) {
                statusDot.classList.remove('status-disabled');
                statusDot.classList.add('status-enabled');
                statusElement.innerHTML = '<span class="status-dot status-enabled"></span> Enabled';
            } else {
                statusDot.classList.remove('status-enabled');
                statusDot.classList.add('status-disabled');
                statusElement.innerHTML = '<span class="status-dot status-disabled"></span> Disabled';
            }
        }

        function updateStatusBadge(elementId, isActive) {
            const item = document.getElementById(elementId);
            const icon = item.querySelector('.oauth-status-item__icon');
            const badge = item.querySelector('.oauth-status-item__badge');

            if (isActive) {
                icon.className = 'fas fa-check-circle oauth-status-item__icon text-success';
                badge.className = 'oauth-status-item__badge active';
                badge.textContent = elementId === 'statusOAuth' ? 'Enabled' : 'Configured';
            } else {
                icon.className = 'fas fa-times-circle oauth-status-item__icon';
                badge.className = 'oauth-status-item__badge';
                badge.textContent = elementId === 'statusOAuth' ? 'Disabled' : 'Not Set';
            }
        }

        function updateCredentialStatus(elementId, hasValue) {
            const el = document.getElementById(elementId);
            if (hasValue) {
                el.innerHTML = '<i class="fas fa-check-circle text-success"></i>';
            } else {
                el.innerHTML = '<i class="fas fa-exclamation-circle text-warning"></i>';
            }
        }

        // Toggle event listener
        $(document).on('change', '#googleOAuthEnabled', function() {
            updateOAuthToggleStatus(this.checked);
        });
    </script>
</body>
</html>
