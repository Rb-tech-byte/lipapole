<?php
/**
 * SMS Settings - Multi-provider SMS Configuration
 * Supports: Twilio and Africa's Talking
 */

require_once '../../core/config.php';

// Import services
use Core\Middleware\AuthMiddleware;
use Core\Helpers\SecurityHelper;
use Core\Services\SMSService;

AuthMiddleware::requireAuth();
AuthMiddleware::requirePermission('manage_settings');

// Check session timeout
$username = $_SESSION['username'];
$user_id = (int)$_SESSION['user_id'];
$full_name = isset($_SESSION['full_name']) ? $_SESSION['full_name'] : $username;
$current_page = 'sms_setup';

// Handle AJAX requests
if (isset($_POST['action'])) {
    header('Content-Type: application/json');
    SecurityHelper::requireValidCSRF();

    if ($_POST['action'] === 'getSmsSettings') {
        try {
            $data = [
                // General
                'sms_enabled' => getSetting('sms_enabled', '0'),
                'sms_provider' => getSetting('sms_provider', 'twilio'),
                
                // Africa's Talking (never expose stored API key plaintext)
                'sms_africastalking_username' => getSetting('sms_africastalking_username', 'sandbox'),
                'sms_africastalking_apikey' => '',
                'sms_africastalking_senderid' => getSetting('sms_africastalking_senderid', 'LIPAPOLE'),
                'sms_africastalking_sandbox' => getSetting('sms_africastalking_sandbox', '1'),
                'has_africastalking_apikey' => !empty(getSetting('sms_africastalking_apikey', '')),
                
                // Twilio (never expose stored Auth Token plaintext)
                'sms_twilio_account_sid' => getSetting('sms_twilio_account_sid', ''),
                'sms_twilio_auth_token' => '',
                'sms_twilio_from_number' => getSetting('sms_twilio_from_number', ''),
                'has_twilio_auth_token' => !empty(getSetting('sms_twilio_auth_token', '')),
                
                // Templates
                'sms_template_payment_received' => getSetting('sms_template_payment_received', 'Payment of {amount} received. Thank you for using LipaPole!'),
                'sms_template_installment_due' => getSetting('sms_template_installment_due', 'Your installment of {amount} is due on {due_date}. Pay now to avoid penalties.'),
                'sms_template_welcome' => getSetting('sms_template_welcome', 'Welcome to LipaPole! Your account has been created successfully.'),
                'sms_template_otp' => getSetting('sms_template_otp', 'Your LipaPole verification code is: {code}')
            ];
            
            echo json_encode(['success' => true, 'data' => $data]);
            exit();
        } catch (Exception $e) {
            echo json_encode(['success' => false, 'message' => 'Error loading settings: ' . $e->getMessage()]);
            exit();
        }
    }

    if ($_POST['action'] === 'saveSmsSettings') {
        try {
            $fields = [
                'sms_enabled', 'sms_provider',
                'sms_africastalking_username', 'sms_africastalking_apikey', 'sms_africastalking_senderid', 'sms_africastalking_sandbox',
                'sms_twilio_account_sid', 'sms_twilio_auth_token', 'sms_twilio_from_number',
                'sms_template_payment_received', 'sms_template_installment_due', 'sms_template_welcome', 'sms_template_otp'
            ];

            foreach ($fields as $field) {
                if (isset($_POST[$field])) {
                    $value = trim((string)$_POST[$field]);
                    // Never wipe or overwrite stored secrets with blank or masked placeholder
                    if (($field === 'sms_africastalking_apikey' || $field === 'sms_twilio_auth_token') && ($value === '' || $value === '********')) {
                        continue;
                    }
                    setSetting($field, $value, $user_id);
                }
            }

            logActivity($user_id, $username, 'SMS Settings Updated', 'SMS provider settings updated');

            echo json_encode(['success' => true, 'message' => 'SMS settings saved successfully']);
            exit();
        } catch (Exception $e) {
            echo json_encode(['success' => false, 'message' => 'Error saving settings: ' . $e->getMessage()]);
            exit();
        }
    }

    if ($_POST['action'] === 'testSms') {
        try {
            require_once '../../core/Services/SMSService.php';
            
            $test_phone = isset($_POST['test_phone']) ? trim($_POST['test_phone']) : '';
            if (empty($test_phone)) {
                echo json_encode(['success' => false, 'message' => 'Please enter a valid phone number']);
                exit();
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
            exit();
        } catch (Exception $e) {
            echo json_encode(['success' => false, 'message' => 'Error sending test SMS: ' . $e->getMessage()]);
            exit();
        }
    }
}

$csrf_token = generateCSRFToken();
$branding = getSiteBranding();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>SMS Settings - <?= htmlspecialchars($branding['site_name']) ?></title>
    <?php include '../../core/templates/head.php'; ?>
    <style>
        .provider-card {
            border: 2px solid #e2e8f0;
            border-radius: 12px;
            padding: 20px;
            cursor: pointer;
            transition: all 0.2s;
        }
        .provider-card:hover {
            border-color: #FF7A00;
        }
        .provider-card.active {
            border-color: #FF7A00;
            background: #fff7ed;
        }
        .provider-logo {
            width: 60px;
            height: 60px;
            border-radius: 12px;
            object-fit: contain;
        }
        .template-preview {
            background: #f8fafc;
            border: 1px dashed #cbd5e1;
            border-radius: 8px;
            padding: 12px;
            font-family: monospace;
            font-size: 13px;
            color: #475569;
        }
    </style>
</head>
<body class="app-layout">
    <?php include '../system/mobile-menu.php'; ?>
    <?php include '../system/sidebar.php'; ?>
    
    <main class="main-content">
        <div class="content-wrapper">
            <div class="page-header">
                <h1><i class="fas fa-sms text-primary"></i> SMS Settings</h1>
                <p class="text-muted">Configure SMS providers for sending notifications</p>
            </div>
            
            <div class="content-grid">
                <!-- General Settings -->
                <div class="content-card">
                    <div class="card-header">
                        <h3><i class="fas fa-cog text-primary"></i> General Settings</h3>
                    </div>
                    <div class="form-group">
                        <label class="form-label">Enable SMS Service</label>
                        <div class="form-check form-switch">
                            <input type="checkbox" class="form-check-input" id="smsEnabled" value="1">
                            <label class="form-check-label" for="smsEnabled">Send SMS notifications to users</label>
                        </div>
                    </div>
                </div>
                
                <!-- Provider Selection -->
                <div class="content-card">
                    <div class="card-header">
                        <h3><i class="fas fa-exchange-alt text-primary"></i> SMS Provider</h3>
                    </div>
                    <div class="row g-3">
                        <div class="col-md-6">
                            <div class="provider-card" id="providerTwilio" onclick="selectProvider('twilio')">
                                <div class="d-flex align-items-center gap-3">
                                    <div class="provider-logo bg-white d-flex align-items-center justify-content-center" style="border: 1px solid #e2e8f0;">
                                        <i class="fab fa-twilio fa-2x" style="color: #F22F46;"></i>
                                    </div>
                                    <div>
                                        <h5 class="mb-1">Twilio</h5>
                                        <p class="text-muted small mb-0">Global SMS provider with wide coverage</p>
                                    </div>
                                </div>
                            </div>
                        </div>
                        <div class="col-md-6">
                            <div class="provider-card" id="providerAfricastalking" onclick="selectProvider('africastalking')">
                                <div class="d-flex align-items-center gap-3">
                                    <div class="provider-logo bg-white d-flex align-items-center justify-content-center" style="border: 1px solid #e2e8f0;">
                                        <i class="fas fa-globe-africa fa-2x" style="color: #4CAF50;"></i>
                                    </div>
                                    <div>
                                        <h5 class="mb-1">Africa's Talking</h5>
                                        <p class="text-muted small mb-0">Best for African markets (Kenya, Tanzania, etc.)</p>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
                
                <!-- Africa's Talking Settings -->
                <div class="content-card" id="africastalkingSettings" style="display: none;">
                    <div class="card-header">
                        <h3><i class="fas fa-globe-africa text-success"></i> Africa's Talking Configuration</h3>
                    </div>
                    <div class="row g-3">
                        <div class="col-md-6">
                            <label class="form-label">Username</label>
                            <input type="text" class="form-control" id="atUsername" placeholder="sandbox">
                        </div>
                        <div class="col-md-6">
                            <label class="form-label">Sender ID / Shortcode</label>
                            <input type="text" class="form-control" id="atSenderId" placeholder="LIPAPOLE">
                        </div>
                        <div class="col-md-8">
                            <label class="form-label">API Key</label>
                            <input type="password" class="form-control" id="atApiKey" placeholder="atsk_...">
                            <div class="form-text">Get this from your Africa's Talking dashboard</div>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label">Environment</label>
                            <select class="form-select" id="atSandbox">
                                <option value="1">Sandbox (Test)</option>
                                <option value="0">Live (Production)</option>
                            </select>
                        </div>
                    </div>
                </div>
                
                <!-- Twilio Settings -->
                <div class="content-card" id="twilioSettings" style="display: none;">
                    <div class="card-header">
                        <h3><i class="fab fa-twilio text-danger"></i> Twilio Configuration</h3>
                    </div>
                    <div class="row g-3">
                        <div class="col-md-6">
                            <label class="form-label">Account SID</label>
                            <input type="text" class="form-control" id="twilioAccountSid" placeholder="AC...">
                        </div>
                        <div class="col-md-6">
                            <label class="form-label">Auth Token</label>
                            <input type="password" class="form-control" id="twilioAuthToken" placeholder="••••••••">
                        </div>
                        <div class="col-md-6">
                            <label class="form-label">From Number</label>
                            <input type="text" class="form-control" id="twilioFromNumber" placeholder="+1234567890">
                            <div class="form-text">Your Twilio phone number</div>
                        </div>
                    </div>
                </div>
                
                <!-- SMS Templates -->
                <div class="content-card">
                    <div class="card-header">
                        <h3><i class="fas fa-comment-alt text-primary"></i> SMS Templates</h3>
                    </div>
                    <div class="row g-3">
                        <div class="col-md-6">
                            <label class="form-label">Payment Received</label>
                            <textarea class="form-control" id="templatePayment" rows="3" maxlength="160"></textarea>
                            <div class="template-preview mt-2" id="previewPayment"></div>
                            <div class="form-text">Use {amount} placeholder for the payment amount</div>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label">Installment Due</label>
                            <textarea class="form-control" id="templateInstallment" rows="3" maxlength="160"></textarea>
                            <div class="template-preview mt-2" id="previewInstallment"></div>
                            <div class="form-text">Use {amount} and {due_date} placeholders</div>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label">Welcome Message</label>
                            <textarea class="form-control" id="templateWelcome" rows="3" maxlength="160"></textarea>
                            <div class="template-preview mt-2" id="previewWelcome"></div>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label">OTP/Verification</label>
                            <textarea class="form-control" id="templateOtp" rows="3" maxlength="160"></textarea>
                            <div class="template-preview mt-2" id="previewOtp"></div>
                            <div class="form-text">Use {code} placeholder for the verification code</div>
                        </div>
                    </div>
                </div>
                
                <!-- Test SMS -->
                <div class="content-card">
                    <div class="card-header">
                        <h3><i class="fas fa-vial text-primary"></i> Test SMS</h3>
                    </div>
                    <div class="row g-3 align-items-end">
                        <div class="col-md-8">
                            <label class="form-label">Test Phone Number</label>
                            <input type="tel" class="form-control" id="testPhone" placeholder="07XX XXX XXX or +255...">
                            <div class="form-text">Enter your phone number to test SMS configuration</div>
                        </div>
                        <div class="col-md-4">
                            <button type="button" class="btn btn-primary w-100" id="btnTestSms" onclick="testSms()">
                                <i class="fas fa-paper-plane"></i> Send Test SMS
                            </button>
                        </div>
                    </div>
                </div>
                
                <!-- Save Button -->
                <div class="d-flex gap-3">
                    <button type="button" class="btn btn-primary btn-lg" id="btnSave" onclick="saveSettings()">
                        <i class="fas fa-save"></i> Save SMS Settings
                    </button>
                    <button type="button" class="btn btn-outline-secondary" onclick="loadSettings()">
                        <i class="fas fa-undo"></i> Reset
                    </button>
                </div>
            </div>
        </div>
    </main>
    
    <script>
        let currentProvider = 'twilio';
        
        function selectProvider(provider) {
            currentProvider = provider;
            
            // Update UI
            document.querySelectorAll('.provider-card').forEach(card => card.classList.remove('active'));
            document.getElementById('provider' + provider.charAt(0).toUpperCase() + provider.slice(1)).classList.add('active');
            
            // Show/hide settings
            document.getElementById('twilioSettings').style.display = provider === 'twilio' ? 'block' : 'none';
            document.getElementById('africastalkingSettings').style.display = provider === 'africastalking' ? 'block' : 'none';
        }
        
        function loadSettings() {
            $.post('', { action: 'getSmsSettings' }, function(response) {
                if (response.success) {
                    const data = response.data;
                    
                    // General
                    $('#smsEnabled').prop('checked', data.sms_enabled === '1');
                    selectProvider(data.sms_provider);
                    
                    // Africa's Talking
                    $('#atUsername').val(data.sms_africastalking_username);
                    $('#atSenderId').val(data.sms_africastalking_senderid);
                    $('#atSandbox').val(data.sms_africastalking_sandbox);
                    $('#atApiKey').val('');
                    if (data.has_africastalking_apikey) {
                        $('#atApiKey').attr('placeholder', '******** (leave blank to keep current)');
                    }
                    
                    // Twilio
                    $('#twilioAccountSid').val(data.sms_twilio_account_sid);
                    $('#twilioFromNumber').val(data.sms_twilio_from_number);
                    $('#twilioAuthToken').val('');
                    if (data.has_twilio_auth_token) {
                        $('#twilioAuthToken').attr('placeholder', '******** (leave blank to keep current)');
                    }
                    
                    // Templates
                    $('#templatePayment').val(data.sms_template_payment_received);
                    $('#templateInstallment').val(data.sms_template_installment_due);
                    $('#templateWelcome').val(data.sms_template_welcome);
                    $('#templateOtp').val(data.sms_template_otp);
                    
                    updatePreviews();
                }
            });
        }
        
        function saveSettings() {
            const data = {
                action: 'saveSmsSettings',
                sms_enabled: $('#smsEnabled').prop('checked') ? '1' : '0',
                sms_provider: currentProvider,
                
                // Africa's Talking
                sms_africastalking_username: $('#atUsername').val(),
                sms_africastalking_senderid: $('#atSenderId').val(),
                sms_africastalking_sandbox: $('#atSandbox').val(),
                sms_africastalking_apikey: $('#atApiKey').val(),
                
                // Twilio
                sms_twilio_account_sid: $('#twilioAccountSid').val(),
                sms_twilio_from_number: $('#twilioFromNumber').val(),
                sms_twilio_auth_token: $('#twilioAuthToken').val(),
                
                // Templates
                sms_template_payment_received: $('#templatePayment').val(),
                sms_template_installment_due: $('#templateInstallment').val(),
                sms_template_welcome: $('#templateWelcome').val(),
                sms_template_otp: $('#templateOtp').val()
            };
            
            $.post('', data, function(response) {
                if (response.success) {
                    Swal.fire('Success!', response.message, 'success');
                    loadSettings();
                } else {
                    Swal.fire('Error!', response.message, 'error');
                }
            });
        }
        
        function testSms() {
            const phone = $('#testPhone').val();
            if (!phone) {
                Swal.fire('Error!', 'Please enter a phone number', 'error');
                return;
            }
            
            $('#btnTestSms').prop('disabled', true).html('<i class="fas fa-spinner fa-spin"></i> Sending...');
            
            $.post('', { action: 'testSms', test_phone: phone }, function(response) {
                $('#btnTestSms').prop('disabled', false).html('<i class="fas fa-paper-plane"></i> Send Test SMS');
                
                if (response.success) {
                    Swal.fire('Success!', response.message, 'success');
                } else {
                    Swal.fire('Error!', response.message, 'error');
                }
            });
        }
        
        function updatePreviews() {
            $('#previewPayment').text($('#templatePayment').val());
            $('#previewInstallment').text($('#templateInstallment').val());
            $('#previewWelcome').text($('#templateWelcome').val());
            $('#previewOtp').text($('#templateOtp').val());
        }
        
        // Template preview updates
        $('#templatePayment, #templateInstallment, #templateWelcome, #templateOtp').on('input', updatePreviews);
        
        // Load settings on page load
        $(document).ready(function() {
            loadSettings();
        });
    </script>
    <?php include '../../core/templates/footer_scripts.php'; ?>
</body>
</html>
