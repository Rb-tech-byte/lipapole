<?php
/**
 * Developed by Renatus Bernard
 * Website: https://wolinet.com
 *
 * System Settings Page - Admin Only
 */

require_once '../../core/config.php';

use Core\Middleware\AuthMiddleware;
use Core\Services\SMSService;

// Auth guard
AuthMiddleware::requireAuth();
AuthMiddleware::requirePermission('manage_settings');
$username  = $_SESSION['username'];
$user_id   = $_SESSION['user_id'];
$full_name = isset($_SESSION['full_name']) ? $_SESSION['full_name'] : $username;
$current_page = 'settings';

// ============================================================
// AJAX HANDLERS
// ============================================================
if (isset($_POST['action'])) {
    header('Content-Type: application/json');
    \Core\Helpers\SecurityHelper::requireValidCSRF();

    // --------------------------------------------------------
    // getSettings
    // --------------------------------------------------------
    if ($_POST['action'] === 'getSettings') {
        try {
            echo json_encode([
                'success' => true,
                'data'    => [
                    'company_name'               => getSetting('company_name',               'Lipa Pole'),
                    'company_email'              => getSetting('company_email',              'admin@lipapole.com'),
                    'copyright_text'             => getSetting('copyright_text',             '&copy; 2026 Lipa Pole. All rights reserved.'),
                    'company_logo_url'           => getSetting('company_logo_url',           '') ?: getSetting('site_logo', 'https://wolinet.com/logo.png'),
                    'currency'                   => getSetting('currency',                   'Tsh'),
                    'tax_percentage'             => getSetting('tax_percentage',             '0'),
                    'notification_days_before'   => getSetting('notification_days_before',   '30,15,7,3,1,0'),
                    'date_format'                => getSetting('date_format',                'MM/DD/YYYY'),
                    'timezone'                   => getSetting('timezone',                   'Africa/Dar_es_Salaam'),
                    'allow_user_profile_uploads' => getSetting('allow_user_profile_uploads', '1'),
                    'show_forgot_password'       => getSetting('show_forgot_password',       '1'),
                    'maintenance_mode'           => getSetting('maintenance_mode',           '0'),
                    'default_language'           => getSetting('default_language',           'en'),
                    'gemini_api_key'             => '',
                    'has_gemini_api_key'         => !empty(getSetting('gemini_api_key', '')),
                    'selcom_api_key'             => '',
                    'has_selcom_api_key'         => !empty(getSetting('selcom_api_key', '')),
                    'selcom_vendor'              => getSetting('selcom_vendor',              ''),
                    'selcom_api_secret'          => '',
                    'has_selcom_api_secret'      => !empty(getSetting('selcom_api_secret', '')),
                    'selcom_base_url'            => getSetting('selcom_base_url',            'https://apigw.selcommobile.com/v1'),
                    'sms_enabled'                => getSetting('sms_enabled', '0'),
                    'sms_provider'             => getSetting('sms_provider',             'twilio'),
                    'sms_africastalking_username' => getSetting('sms_africastalking_username', 'sandbox'),
                    'sms_africastalking_apikey'   => '',
                    'sms_africastalking_senderid' => getSetting('sms_africastalking_senderid', 'LIPAPOLE'),
                    'sms_africastalking_sandbox'  => getSetting('sms_africastalking_sandbox',  '1'),
                    'sms_twilio_account_sid'     => getSetting('sms_twilio_account_sid',     getSetting('twilio_sid', '')),  // Legacy fallback
                    'sms_twilio_auth_token'      => '',
                    'sms_twilio_from_number'     => getSetting('sms_twilio_from_number',     getSetting('twilio_from_number', '')),  // Legacy fallback
                    'has_africastalking_apikey'   => !empty(getSetting('sms_africastalking_apikey', '')),
                    'has_twilio_auth_token'       => !empty(getSetting('sms_twilio_auth_token', getSetting('twilio_auth_token', ''))),
                    'ak23_api_base'              => getSetting('ak23_api_base',              'https://ak23studiokits.com'),
                    'google_translate_api_key'   => '',
                    'has_google_translate_api_key' => !empty(getSetting('google_translate_api_key', '')),
                    'auto_translate_enabled'     => getSetting('auto_translate_enabled',     '0'),
                ]
            ]);
        } catch (Exception $e) {
            echo json_encode(\Core\Helpers\ErrorHelper::logAndRespond($e, 'Load Settings'));
        }
        exit();
    }

    // --------------------------------------------------------
    // saveSettings
    // --------------------------------------------------------
    if ($_POST['action'] === 'saveSettings') {
        try {
            // Collect & sanitize
            // Only include general settings here. 
            // OAuth settings are handled by oauth.php
            // SMTP settings are handled by smtp.php
            $fields = [
                'company_name', 'company_email', 'copyright_text', 'currency', 'tax_percentage',
                'notification_days_before', 'date_format',
                'timezone', 'allow_user_profile_uploads', 'show_forgot_password', 'maintenance_mode',
                'default_language', 'gemini_api_key', 'selcom_api_key', 'selcom_vendor',
                'selcom_api_secret', 'selcom_base_url',
                'sms_enabled', 'sms_provider', 'sms_africastalking_username', 'sms_africastalking_apikey', 
                'sms_africastalking_senderid', 'sms_africastalking_sandbox',
                'sms_twilio_account_sid', 'sms_twilio_auth_token', 'sms_twilio_from_number',
                'ak23_api_base', 'google_translate_api_key', 'auto_translate_enabled'
            ];

            $secretFields = [
                'gemini_api_key', 'selcom_api_key', 'selcom_api_secret',
                'sms_africastalking_apikey', 'sms_twilio_auth_token', 'google_translate_api_key'
            ];

            foreach ($fields as $f) {
                if (isset($_POST[$f])) {
                    $val = trim($_POST[$f]);
                    if (in_array($f, $secretFields, true) && ($val === '' || $val === '********')) {
                        continue;
                    }
                    setSetting($f, $val, $user_id);
                }
            }

            // Sync legacy aliases
            if (isset($_POST['company_name'])) setSetting('site_name', trim($_POST['company_name']), $user_id);
            if (isset($_POST['selcom_vendor'])) setSetting('selcomVendor', trim($_POST['selcom_vendor']), $user_id);
            if (isset($_POST['selcom_api_key']) && trim($_POST['selcom_api_key']) !== '' && trim($_POST['selcom_api_key']) !== '********') {
                setSetting('selcomApiKey', trim($_POST['selcom_api_key']), $user_id);
            }
            if (isset($_POST['selcom_api_secret']) && trim($_POST['selcom_api_secret']) !== '' && trim($_POST['selcom_api_secret']) !== '********') {
                setSetting('selcomApiSecret', trim($_POST['selcom_api_secret']), $user_id);
            }
            if (isset($_POST['selcom_base_url'])) setSetting('selcomBaseUrl', trim($_POST['selcom_base_url']), $user_id);

            logActivity($user_id, $username, 'Settings Updated', 'System settings updated');
            echo json_encode(['success' => true, 'message' => 'Settings saved successfully.']);
        } catch (Exception $e) {
            echo json_encode(\Core\Helpers\ErrorHelper::logAndRespond($e, 'Save Settings'));
        }
        exit();
    }

    // --------------------------------------------------------
    // testSms
    // --------------------------------------------------------
    if ($_POST['action'] === 'testSms') {
        try {
            require_once '../../core/Services/SMSService.php';
            
            $test_phone = isset($_POST['test_phone']) ? trim($_POST['test_phone']) : '';
            if (empty($test_phone)) {
                echo json_encode(['success' => false, 'message' => 'Please enter a valid phone number']);
                exit;
            }
            
            // Format phone number
            if (!str_starts_with($test_phone, '+')) {
                if (str_starts_with($test_phone, '0')) {
                    $test_phone = '+255' . substr($test_phone, 1);
                } else {
                    $test_phone = '+255' . $test_phone;
                }
            }
            
            $result = SMSService::send($test_phone, 'This is a test SMS from LipaPole. Your SMS configuration is working correctly!');
            
            if ($result['success']) {
                logActivity($user_id, $username, 'SMS Test', 'Test SMS sent successfully to ' . $test_phone);
                echo json_encode(['success' => true, 'message' => 'Test SMS sent successfully!']);
            } else {
                echo json_encode(['success' => false, 'message' => $result['message']]);
            }
            exit;
        } catch (Exception $e) {
            echo json_encode(\Core\Helpers\ErrorHelper::logAndRespond($e, 'Test SMS'));
            exit;
        }
    }

    // --------------------------------------------------------
    // uploadCompanyLogo
    // --------------------------------------------------------
    if ($_POST['action'] === 'uploadCompanyLogo') {
        try {
            if (!isset($_FILES['logo_file']) || $_FILES['logo_file']['error'] !== UPLOAD_ERR_OK) {
                $upload_err = $_FILES['logo_file']['error'] ?? 99;
                echo json_encode(['success' => false, 'message' => 'No file uploaded or upload error (code ' . $upload_err . ').']);
                exit();
            }

            $file = $_FILES['logo_file'];

            // Max 2 MB
            if ($file['size'] > 2 * 1024 * 1024) {
                echo json_encode(['success' => false, 'message' => 'File size must be less than 2MB.']);
                exit();
            }

            // Validate MIME type (SVG disallowed for XSS protection)
            $allowed_mimes = ['image/jpeg', 'image/png', 'image/gif', 'image/webp'];
            $finfo     = finfo_open(FILEINFO_MIME_TYPE);
            $mime_type = finfo_file($finfo, $file['tmp_name']);
            finfo_close($finfo);

            if (!in_array($mime_type, $allowed_mimes, true)) {
                echo json_encode(['success' => false, 'message' => 'Invalid file type. Allowed: JPG, PNG, GIF, WEBP.']);
                exit();
            }

            // Validate extension
            $extension        = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
            $allowed_exts     = ['jpg', 'jpeg', 'png', 'gif', 'webp'];
            if (!in_array($extension, $allowed_exts, true)) {
                echo json_encode(['success' => false, 'message' => 'Invalid file extension.']);
                exit();
            }

            // Ensure upload directory exists
            $upload_dir = UPLOADS_PATH . 'branding/';
            if (!is_dir($upload_dir)) {
                mkdir($upload_dir, 0755, true);
            }

            $filename     = 'site_logo_' . time() . '.' . $extension;
            $filepath_abs = $upload_dir . $filename;
            $filepath_rel = 'uploads/branding/' . $filename;

            if (!move_uploaded_file($file['tmp_name'], $filepath_abs)) {
                echo json_encode(['success' => false, 'message' => 'Failed to save uploaded file.']);
                exit();
            }

            // Delete old local logo if it was a local path
            $old_logo = getSetting('company_logo_url', '') ?: getSetting('site_logo', '');
            if (!empty($old_logo) && strpos($old_logo, 'uploads/') === 0) {
                $old_abs = UPLOADS_PATH . ltrim(substr($old_logo, strlen('uploads/')), '/');
                if (file_exists($old_abs)) {
                    @unlink($old_abs);
                } elseif (file_exists(__DIR__ . '/' . $old_logo)) {
                    @unlink(__DIR__ . '/' . $old_logo);
                }
            }

            // Persist
            setSetting('company_logo_url', $filepath_rel, $user_id);
            setSetting('site_logo',        $filepath_rel, $user_id);

            logActivity($user_id, $username, 'Logo Updated', 'Company logo uploaded: ' . $filename);

            echo json_encode([
                'success'   => true,
                'message'   => 'Logo uploaded successfully.',
                'logo_path' => $filepath_rel
            ]);
        } catch (Exception $e) {
            echo json_encode(\Core\Helpers\ErrorHelper::logAndRespond($e, 'Logo Upload'));
        }
        exit();
    }
    // ... roles handlers truncated for brevity, assume they are handled by a dedicated page or similar ...
    echo json_encode(['success' => false, 'message' => 'Action not implemented in this view.']);
    exit();
}

$page_title = 'Site Settings';
$breadcrumbs = ['System' => null, 'Settings' => null];

// Capture content
ob_start();
?>

<style>
    :root {
        --brand-navy: #111111;
        --brand-orange: #FF7A00;
    }

    /* Settings Hub Styles */
    .settings-hub { display: flex; gap: 30px; min-height: 600px; }
    .settings-nav { width: 280px; background: #fff; border-radius: 12px; padding: 15px; box-shadow: 0 2px 10px rgba(0,0,0,0.05); align-self: flex-start; }
    .settings-nav-item { display: flex; align-items: center; gap: 12px; padding: 12px 16px; border-radius: 8px; color: #64748b; font-weight: 500; cursor: pointer; transition: all 0.3s; margin-bottom: 5px; }
    .settings-nav-item i { width: 20px; text-align: center; font-size: 16px; }
    .settings-nav-item:hover { background: #f8fafc; color: var(--brand-navy); }
    .settings-nav-item.active { background: var(--brand-navy); color: #fff; }
    
    .settings-content { flex: 1; }
    .settings-pane { display: none; animation: fadeIn 0.3s ease-out; }
    .settings-pane.active { display: block; }
    
    @keyframes fadeIn { from { opacity: 0; transform: translateY(5px); } to { opacity: 1; transform: translateY(0); } }
    
    .settings-card { background: #fff; border-radius: 12px; padding: 30px; box-shadow: 0 2px 10px rgba(0,0,0,0.05); margin-bottom: 24px; }
    .settings-card-header { display: flex; align-items: center; gap: 15px; margin-bottom: 25px; border-bottom: 1px solid #f1f5f9; padding-bottom: 15px; }
    .settings-card-header i { font-size: 24px; color: var(--brand-orange); }
    .settings-card-header h3 { margin: 0; font-size: 18px; color: var(--brand-navy); }
    
    .logo-preview-wrap { display: flex; align-items: center; gap: 20px; margin-top: 10px; }
    .logo-preview { max-width: 150px; max-height: 80px; padding: 10px; border: 1px dashed #cbd5e1; border-radius: 8px; background: #f8fafc; }
    .logo-upload-btn { background: #f1f5f9; color: #475569; padding: 10px 20px; border-radius: 6px; cursor: pointer; font-weight: 600; font-size: 14px; border: 1px solid #e2e8f0; }
    .logo-upload-btn:hover { background: #e2e8f0; }
    
    .save-bar { position: sticky; bottom: 20px; left: 0; right: 0; display: flex; justify-content: flex-end; z-index: 100; }
    .btn-save-all { background: #000; color: #fff; padding: 12px 35px; border-radius: 8px; font-weight: 700; border: 1px solid #333; box-shadow: 0 4px 15px rgba(0,0,0,0.2); cursor: pointer; transition: all 0.3s; display: flex; align-items: center; gap: 10px; }
    .btn-save-all:hover { background: var(--brand-orange); border-color: var(--brand-orange); transform: translateY(-2px); box-shadow: 0 6px 20px rgba(255,122,0,0.3); }
    
    .form-section-title { font-size: 14px; font-weight: 700; color: #94a3b8; text-transform: uppercase; letter-spacing: 0.5px; margin: 25px 0 15px 0; }
    .toggle-group { display: flex; justify-content: space-between; align-items: center; padding: 12px 15px; background: #f8fafc; border-radius: 8px; margin-bottom: 10px; }
    .toggle-info h4 { margin: 0; font-size: 15px; color: var(--brand-navy); }
    .toggle-info p { margin: 2px 0 0 0; font-size: 12px; color: #64748b; }

    @media (max-width: 992px) {
        .settings-hub { flex-direction: column; }
        .settings-nav { width: 100%; display: flex; overflow-x: auto; padding: 10px; gap: 10px; }
        .settings-nav-item { white-space: nowrap; margin-bottom: 0; }
    }
</style>

<div id="skeletonWrap">
    <div class="skeleton-card-settings">
        <div class="skeleton skeleton-text-large skeleton-w-50 skeleton-mb-md"></div>
        <div class="skeleton skeleton-text skeleton-w-70"></div>
    </div>
</div>

<div id="settingsWrap" style="display:none;">
    <div class="settings-hub">
        <!-- Sidebar Nav -->
        <div class="settings-nav">
            <div class="settings-nav-item active" data-tab="general">
                <i class="fas fa-cog"></i> General
            </div>
            <div class="settings-nav-item" data-tab="branding">
                <i class="fas fa-paint-brush"></i> Branding
            </div>
            <div class="settings-nav-item" data-tab="payments">
                <i class="fas fa-credit-card"></i> Payments
            </div>
            <div class="settings-nav-item" data-tab="integrations">
                <i class="fas fa-plug"></i> Integrations
            </div>
            <div class="settings-nav-item" data-tab="advanced">
                <i class="fas fa-microchip"></i> Advanced
            </div>
            <hr style="margin: 10px 0; border: none; border-top: 1px solid #f1f5f9;">
            <a href="smtp.php" class="settings-nav-item" style="text-decoration: none;">
                <i class="fas fa-envelope"></i> SMTP Setup
            </a>
            <a href="oauth.php" class="settings-nav-item" style="text-decoration: none;">
                <i class="fab fa-google"></i> Google OAuth
            </a>
            <a href="currencies.php" class="settings-nav-item" style="text-decoration: none;">
                <i class="fas fa-coins"></i> Currencies
            </a>
        </div>

        <!-- Content Area -->
        <div class="settings-content">
            <form id="settingsForm">
                <!-- Tab: General -->
                <div class="settings-pane active" id="tab-general">
                    <div class="settings-card">
                        <div class="settings-card-header">
                            <i class="fas fa-building"></i>
                            <h3>Company Information</h3>
                        </div>
                        <div class="row">
                            <div class="col-md-6 form-group">
                                <label>Company Name</label>
                                <input type="text" name="company_name" id="company_name" class="form-control">
                            </div>
                            <div class="col-md-6 form-group">
                                <label>Support Email</label>
                                <input type="email" name="company_email" id="company_email" class="form-control">
                            </div>
                            <div class="col-12 form-group">
                                <label>Copyright Footer Text</label>
                                <input type="text" name="copyright_text" id="copyright_text" class="form-control">
                            </div>
                        </div>

                        <div class="form-section-title">Localization</div>
                        <div class="row">
                            <div class="col-md-6 form-group">
                                <label>System Timezone</label>
                                <select name="timezone" id="timezone" class="form-control">
                                    <?php foreach(DateTimeZone::listIdentifiers() as $tz): ?>
                                        <option value="<?= $tz ?>"><?= $tz ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="col-md-6 form-group">
                                <label>Default Language</label>
                                <select name="default_language" id="default_language" class="form-control">
                                    <option value="en">English</option>
                                    <option value="sw">Swahili</option>
                                    <option value="fr">French</option>
                                    <option value="es">Spanish</option>
                                </select>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Tab: Branding -->
                <div class="settings-pane" id="tab-branding">
                    <div class="settings-card">
                        <div class="settings-card-header">
                            <i class="fas fa-image"></i>
                            <h3>Visual Branding</h3>
                        </div>
                        <div class="form-group">
                            <label>Site Logo</label>
                            <div class="logo-preview-wrap">
                                <img id="logoPreview" src="" class="logo-preview" alt="Logo">
                                <div>
                                    <label class="logo-upload-btn" for="logoFile">
                                        <i class="fas fa-cloud-upload-alt"></i> Upload New Logo
                                    </label>
                                    <input type="file" id="logoFile" accept="image/*" style="display:none;">
                                    <p style="font-size:12px; color:#94a3b8; margin-top:8px;">Recommended: 400x120px PNG or SVG</p>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Tab: Payments -->
                <div class="settings-pane" id="tab-payments">
                    <div class="settings-card">
                        <div class="settings-card-header">
                            <i class="fas fa-shield-alt"></i>
                            <h3>Selcom Gateway (Tanzania)</h3>
                        </div>
                        <div class="row">
                            <div class="col-md-6 form-group">
                                <label>Vendor ID</label>
                                <input type="text" name="selcom_vendor" id="selcom_vendor" class="form-control" placeholder="e.g. VEND001">
                            </div>
                            <div class="col-md-6 form-group">
                                <label>API Base URL</label>
                                <input type="text" name="selcom_base_url" id="selcom_base_url" class="form-control">
                            </div>
                            <div class="col-md-12 form-group">
                                <label>API Key</label>
                                <input type="password" name="selcom_api_key" id="selcom_api_key" class="form-control" autocomplete="new-password">
                            </div>
                            <div class="col-md-12 form-group">
                                <label>API Secret</label>
                                <input type="password" name="selcom_api_secret" id="selcom_api_secret" class="form-control" autocomplete="new-password">
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Tab: Integrations -->
                <div class="settings-pane" id="tab-integrations">
                    <div class="settings-card">
                        <div class="settings-card-header">
                            <i class="fas fa-robot"></i>
                            <h3>AI & Cloud Services</h3>
                        </div>
                        
                        <div class="form-section-title">Google Cloud Translation</div>
                        <div class="form-group">
                            <label>Cloud Translation API Key</label>
                            <input type="password" name="google_translate_api_key" id="google_translate_api_key" class="form-control" autocomplete="new-password">
                        </div>
                        <div class="toggle-group">
                            <div class="toggle-info">
                                <h4>Auto-Translate Notifications</h4>
                                <p>Automatically translate alerts to user's preferred language</p>
                            </div>
                            <div class="custom-control custom-switch">
                                <input type="checkbox" class="custom-control-input" id="auto_translate_enabled" name="auto_translate_enabled" value="1">
                                <label class="custom-control-label" for="auto_translate_enabled"></label>
                            </div>
                        </div>

                        <div class="form-section-title">Google Gemini AI</div>
                        <div class="form-group">
                            <label>Gemini API Key</label>
                            <input type="password" name="gemini_api_key" id="gemini_api_key" class="form-control" autocomplete="new-password">
                        </div>

                        <div class="form-section-title">SMS Configuration</div>
                        
                        <!-- Enable SMS -->
                        <div class="form-group mb-3">
                            <div class="form-check form-switch">
                                <input type="checkbox" class="form-check-input" id="sms_enabled" name="sms_enabled" value="1" onchange="toggleSmsEnabled()">
                                <label class="form-check-label" for="sms_enabled">Enable SMS Service</label>
                            </div>
                            <small class="form-text text-muted">Turn on to send SMS notifications to users</small>
                        </div>
                        
                        <!-- SMS Provider Selection -->
                        <div class="form-group mb-3" id="smsProviderSection">
                            <label>Active SMS Provider</label>
                            <select class="form-control" id="sms_provider" name="sms_provider" onchange="toggleSmsProvider()">
                                <option value="twilio">Twilio (Global)</option>
                                <option value="africastalking">Africa's Talking (Africa)</option>
                            </select>
                            <small class="form-text text-muted">Choose your SMS gateway provider</small>
                        </div>

                        <!-- Africa's Talking Settings -->
                        <div id="africastalkingSettings" style="display: none;">
                            <div class="row">
                                <div class="col-md-6 form-group">
                                    <label>Username</label>
                                    <input type="text" name="sms_africastalking_username" id="sms_africastalking_username" class="form-control" placeholder="sandbox">
                                </div>
                                <div class="col-md-6 form-group">
                                    <label>API Key</label>
                                    <input type="password" name="sms_africastalking_apikey" id="sms_africastalking_apikey" class="form-control" placeholder="atsk_...">
                                </div>
                                <div class="col-md-6 form-group">
                                    <label>Sender ID</label>
                                    <input type="text" name="sms_africastalking_senderid" id="sms_africastalking_senderid" class="form-control" placeholder="LIPAPOLE">
                                    <small class="form-text text-muted">Your registered shortcode or alphanumeric</small>
                                </div>
                                <div class="col-md-6 form-group">
                                    <label>Environment</label>
                                    <select class="form-control" name="sms_africastalking_sandbox" id="sms_africastalking_sandbox">
                                        <option value="1">Sandbox (Test)</option>
                                        <option value="0">Live (Production)</option>
                                    </select>
                                </div>
                            </div>
                        </div>

                        <!-- Twilio Settings -->
                        <div id="twilioSettings">
                            <div class="row">
                                <div class="col-md-6 form-group">
                                    <label>Account SID</label>
                                    <input type="text" name="sms_twilio_account_sid" id="sms_twilio_account_sid" class="form-control" placeholder="AC...">
                                </div>
                                <div class="col-md-6 form-group">
                                    <label>Auth Token</label>
                                    <input type="password" name="sms_twilio_auth_token" id="sms_twilio_auth_token" class="form-control">
                                </div>
                                <div class="col-md-6 form-group">
                                    <label>From Number</label>
                                    <input type="text" name="sms_twilio_from_number" id="sms_twilio_from_number" class="form-control" placeholder="+1234567890">
                                </div>
                            </div>
                        </div>
                        
                        <!-- Test SMS -->
                        <div class="form-group mt-3 p-3 bg-light rounded">
                            <label>Test SMS</label>
                            <div class="input-group">
                                <input type="tel" id="testPhone" class="form-control" placeholder="07XX XXX XXX or +255...">
                                <div class="input-group-append">
                                    <button type="button" class="btn btn-outline-primary" onclick="testSms()">
                                        <i class="fas fa-paper-plane"></i> Send Test
                                    </button>
                                </div>
                            </div>
                            <small class="form-text text-muted">Enter your phone number to test SMS configuration</small>
                        </div>

                        <div class="form-section-title">Google OAuth Login</div>
                        <p style="color:#64748b;margin-bottom:15px;">Manage Google OAuth credentials, redirect URI, and login toggle in the dedicated OAuth setup page.</p>
                        <div style="margin-top:15px;">
                            <a href="oauth.php" class="btn btn-secondary" style="text-decoration:none;padding:8px 16px;border-radius:6px;">
                                <i class="fas fa-external-link-alt"></i> Open Google OAuth Setup &amp; Guide
                            </a>
                        </div>
                    </div>
                </div>

                <!-- Tab: Advanced -->
                <div class="settings-pane" id="tab-advanced">
                    <div class="settings-card">
                        <div class="settings-card-header">
                            <i class="fas fa-tools"></i>
                            <h3>Advanced Settings</h3>
                        </div>

                        <div class="toggle-group">
                            <div class="toggle-info">
                                <h4>Maintenance Mode</h4>
                                <p>Block public access and show a "Under Construction" page</p>
                            </div>
                            <div class="custom-control custom-switch">
                                <input type="checkbox" class="custom-control-input" id="maintenance_mode" name="maintenance_mode" value="1">
                                <label class="custom-control-label" for="maintenance_mode"></label>
                            </div>
                        </div>

                        <div class="toggle-group">
                            <div class="toggle-info">
                                <h4>Profile Image Uploads</h4>
                                <p>Allow users to upload their own profile pictures</p>
                            </div>
                            <div class="custom-control custom-switch">
                                <input type="checkbox" class="custom-control-input" id="allow_user_profile_uploads" name="allow_user_profile_uploads" value="1">
                                <label class="custom-control-label" for="allow_user_profile_uploads"></label>
                            </div>
                        </div>

                        <div class="form-group mt-20">
                            <label>Studio API Base</label>
                            <input type="text" name="ak23_api_base" id="ak23_api_base" class="form-control">
                        </div>
                    </div>
                </div>

                <div class="save-bar">
                    <button type="button" id="btnSaveAll" class="btn-save-all">
                        <i class="fas fa-save"></i> Save System Configuration
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>

<script>
$(document).ready(function() {
    loadSettings();

    // Tab Navigation
    $('.settings-nav-item[data-tab]').click(function() {
        const tab = $(this).data('tab');
        $('.settings-nav-item').removeClass('active');
        $(this).addClass('active');
        $('.settings-pane').removeClass('active');
        $('#tab-' + tab).addClass('active');
    });

    // Save Action
    $('#btnSaveAll').click(function() {
        saveSettings();
    });

    // Logo Upload
    $('#logoFile').change(function() {
        const file = this.files[0];
        if (file) {
            const reader = new FileReader();
            reader.onload = e => $('#logoPreview').attr('src', e.target.result);
            reader.readAsDataURL(file);
            uploadLogo(file);
        }
    });
});

function loadSettings() {
    $.post('', { action: 'getSettings' }, function(r) {
        if (r.success) {
            const s = r.data;
            // Loop through data and set values
            for (let key in s) {
                const el = $(`[name="${key}"]`);
                if (el.is(':checkbox')) {
                    el.prop('checked', s[key] == '1' || s[key] == 'true');
                } else {
                    el.val(s[key]);
                }
            }
            
            // Special handling for logo
            if (s.company_logo_url) {
                const logoSrc = /^https?:\/\//i.test(s.company_logo_url)
                    ? s.company_logo_url
                    : ('<?= BASE_URL ?>' + s.company_logo_url.replace(/^\/+/, ''));
                $('#logoPreview').attr('src', logoSrc);
            }

            $('#skeletonWrap').fadeOut(300, () => $('#settingsWrap').fadeIn(300));
            
            // Initialize SMS settings visibility
            toggleSmsEnabled();
            toggleSmsProvider();
        }
    }, 'json');
}

function toggleSmsEnabled() {
    const enabled = $('#sms_enabled').is(':checked');
    if (enabled) {
        $('#smsProviderSection, #africastalkingSettings, #twilioSettings').show();
        toggleSmsProvider();
    } else {
        $('#smsProviderSection, #africastalkingSettings, #twilioSettings').hide();
    }
}

function toggleSmsProvider() {
    const provider = $('#sms_provider').val();
    if (provider === 'africastalking') {
        $('#africastalkingSettings').show();
        $('#twilioSettings').hide();
    } else {
        $('#africastalkingSettings').hide();
        $('#twilioSettings').show();
    }
}

function testSms() {
    const phone = $('#testPhone').val();
    if (!phone) {
        Swal.fire('Error!', 'Please enter a phone number', 'error');
        return;
    }
    
    // First save current settings
    const formData = new FormData($('#settingsForm')[0]);
    formData.append('action', 'saveSettings');
    
    $('#settingsForm input[type="checkbox"]').each(function() {
        if (!$(this).is(':checked')) {
            formData.append($(this).attr('name'), '0');
        }
    });
    
    Swal.fire({
        title: 'Sending Test SMS...',
        text: 'Please wait while we save settings and send the test message.',
        allowOutsideClick: false,
        didOpen: () => {
            Swal.showLoading();
        }
    });
    
    // Save settings first
    $.ajax({
        url: '',
        type: 'POST',
        data: formData,
        processData: false,
        contentType: false,
        dataType: 'json',
        success: function(saveResponse) {
            if (saveResponse.success) {
                // Now send test SMS
                $.post('', { 
                    action: 'testSms', 
                    test_phone: phone 
                }, function(testResponse) {
                    if (testResponse.success) {
                        Swal.fire('Success!', testResponse.message, 'success');
                    } else {
                        Swal.fire('Error!', testResponse.message || 'Failed to send test SMS', 'error');
                    }
                }, 'json');
            } else {
                Swal.fire('Error!', 'Failed to save settings: ' + saveResponse.message, 'error');
            }
        },
        error: function() {
            Swal.fire('Error!', 'Failed to save settings', 'error');
        }
    });
}

function saveSettings() {
    const formData = new FormData($('#settingsForm')[0]);
    formData.append('action', 'saveSettings');
    
    // Add checkboxes explicitly if unchecked
    $('#settingsForm input[type="checkbox"]').each(function() {
        if (!$(this).is(':checked')) {
            formData.append($(this).attr('name'), '0');
        }
    });

    $('#btnSaveAll').prop('disabled', true).html('<i class="fas fa-spinner fa-spin"></i> Saving...');

    $.ajax({
        url: '',
        type: 'POST',
        data: formData,
        processData: false,
        contentType: false,
        dataType: 'json',
        success: function(r) {
            if (r.success) {
                Swal.fire({ icon: 'success', title: 'Settings Saved', text: r.message, timer: 2000, showConfirmButton: false });
            } else {
                Swal.fire({ icon: 'error', title: 'Save Failed', text: r.message });
            }
        },
        complete: () => {
            $('#btnSaveAll').prop('disabled', false).html('<i class="fas fa-save"></i> Save System Configuration');
        }
    });
}

function uploadLogo(file) {
    const formData = new FormData();
    formData.append('action', 'uploadCompanyLogo');
    formData.append('logo_file', file);

    $.ajax({
        url: '',
        type: 'POST',
        data: formData,
        contentType: false,
        processData: false,
        dataType: 'json',
        success: function(r) {
            if (r.success) {
                Swal.fire({ icon: 'success', title: 'Logo Updated', timer: 1500, showConfirmButton: false });
            } else {
                Swal.fire({ icon: 'error', title: 'Logo Upload Failed', text: r.message });
            }
        }
    });
}
</script>

<?php
$content = ob_get_clean();
include CORE_PATH . 'layouts/admin.php';
?>
