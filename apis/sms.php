<?php
/**
 * SMS API Endpoint
 * Backend API for sending SMS via configured provider
 */

require_once '../core/config.php';

use Core\Services\SMSService;

header('Content-Type: application/json');

// Verify API request
$apiKey = $_SERVER['HTTP_APIKEY'] ?? $_SERVER['HTTP_X_API_KEY'] ?? '';
$validApiKey = getSetting('api_key', '');

if (empty($validApiKey) || !is_string($apiKey) || !hash_equals((string)$validApiKey, $apiKey)) {
    http_response_code(401);
    echo json_encode(['success' => false, 'message' => 'Invalid or missing API key']);
    exit;
}

// Get request data
$input = json_decode(file_get_contents('php://input'), true);

if (!$input) {
    $input = $_POST;
}

$action = $input['action'] ?? '';

switch ($action) {
    case 'send':
        // Send SMS to one or more recipients
        $phoneNumbers = $input['phoneNumbers'] ?? $input['phone'] ?? [];
        $message = $input['message'] ?? '';
        $senderId = isset($input['senderId']) && is_string($input['senderId']) ? trim($input['senderId']) : null;
        
        if (empty($phoneNumbers)) {
            echo json_encode(['success' => false, 'message' => 'Phone number(s) required']);
            exit;
        }
        
        if (empty($message)) {
            echo json_encode(['success' => false, 'message' => 'Message required']);
            exit;
        }
        
        // Convert single number to array
        if (!is_array($phoneNumbers)) {
            $phoneNumbers = [$phoneNumbers];
        }
        
        $result = SMSService::send($phoneNumbers, $message, $senderId);
        $loggedSenderId = $senderId ?: (string)getSetting('sms_sender_id', 'LIPAPOLE');
        $logStatus = !empty($result['success']) ? 'sent' : 'failed';
        $logResponse = json_encode($result['details'] ?? ['message' => $result['message'] ?? '']);
        
        foreach ($phoneNumbers as $number) {
            logSMS((string)$number, $message, (string)($result['provider'] ?? 'unknown'), $logStatus, $logResponse, $loggedSenderId);
        }
        
        echo json_encode($result);
        break;
        
    case 'sendTemplate':
        // Send using a predefined template
        $phoneNumbers = $input['phoneNumbers'] ?? [];
        $template = $input['template'] ?? '';
        $variables = $input['variables'] ?? [];
        $senderId = isset($input['senderId']) && is_string($input['senderId']) ? trim($input['senderId']) : null;
        
        if (empty($phoneNumbers) || empty($template)) {
            echo json_encode(['success' => false, 'message' => 'Phone numbers and template required']);
            exit;
        }
        
        // Get template from settings
        $templateKey = 'sms_template_' . $template;
        $message = getSetting($templateKey, '');
        
        if (empty($message)) {
            echo json_encode(['success' => false, 'message' => 'Template not found: ' . $template]);
            exit;
        }
        
        // Replace variables safely
        if (!is_array($variables)) {
            $variables = [];
        }
        foreach ($variables as $key => $value) {
            if (is_scalar($value)) {
                $message = str_replace('{' . $key . '}', (string)$value, $message);
            }
        }
        
        if (!is_array($phoneNumbers)) {
            $phoneNumbers = [$phoneNumbers];
        }
        
        $result = SMSService::send($phoneNumbers, $message, $senderId);
        $loggedSenderId = $senderId ?: (string)getSetting('sms_sender_id', 'LIPAPOLE');
        $logStatus = !empty($result['success']) ? 'sent' : 'failed';
        $logResponse = json_encode($result['details'] ?? ['message' => $result['message'] ?? '']);
        
        foreach ($phoneNumbers as $number) {
            logSMS((string)$number, $message, (string)($result['provider'] ?? 'unknown'), $logStatus, $logResponse, $loggedSenderId);
        }
        
        echo json_encode($result);
        break;
        
    case 'status':
        // Check SMS service status
        $testResult = SMSService::testConfig();
        $balance = null;
        
        if ($testResult['valid'] && SMSService::getActiveProvider() === SMSService::PROVIDER_AFRICAS_TALKING) {
            $balance = SMSService::getBalance();
        }
        
        echo json_encode([
            'success' => true,
            'enabled' => SMSService::isEnabled(),
            'provider' => SMSService::getActiveProvider(),
            'configured' => $testResult['valid'],
            'errors' => $testResult['errors'],
            'balance' => $balance
        ]);
        break;
        
    case 'balance':
        // Get balance (Africa's Talking only)
        $balance = SMSService::getBalance();
        
        if ($balance) {
            echo json_encode([
                'success' => true,
                'balance' => $balance['balance'] ?? 'Unknown',
                'currency' => $balance['currencyCode'] ?? 'TZS'
            ]);
        } else {
            echo json_encode([
                'success' => false,
                'message' => 'Balance check not available for current provider'
            ]);
        }
        break;
        
    default:
        echo json_encode(['success' => false, 'message' => 'Unknown action: ' . $action]);
}

/**
 * Log SMS to database
 */
function logSMS(string $phone, string $message, string $provider, string $status, ?string $response = null, string $senderId = ''): void {
    try {
        $conn = getDBConnection();
        $stmt = $conn->prepare("INSERT INTO sms_logs (provider, phone_number, message, sender_id, status, response, created_at) VALUES (?, ?, ?, ?, ?, ?, NOW())");
        $stmt->bind_param('ssssss', $provider, $phone, $message, $senderId, $status, $response);
        $stmt->execute();
        $stmt->close();
    } catch (Exception $e) {
        error_log("[SMS] Failed to log SMS: " . $e->getMessage());
    }
}
