<?php
namespace Core\Services;

/**
 * SMSService - Multi-provider SMS Service
 * Supports: Twilio and Africa's Talking
 * Backend-driven with admin-configurable credentials
 */
class SMSService {
    
    const PROVIDER_TWILIO = 'twilio';
    const PROVIDER_AFRICAS_TALKING = 'africastalking';
    
    /**
     * Get active SMS provider from settings
     */
    public static function getActiveProvider(): string {
        return SettingService::getSetting('sms_provider', self::PROVIDER_TWILIO);
    }
    
    /**
     * Check if SMS is enabled
     */
    public static function isEnabled(): bool {
        return SettingService::getSetting('sms_enabled', '0') === '1';
    }
    
    /**
     * Check if running in local development environment
     */
    private static function isLocalDevelopment(): bool {
        return defined('DEBUG_MODE') && DEBUG_MODE;
    }

    public static function formatPhone(string $num): string {
        $raw = trim($num);
        $hasPlus = str_starts_with($raw, '+');
        $digits = preg_replace('/\D+/', '', $raw);
        if ($digits === '') {
            return '';
        }
        if ($hasPlus) {
            return '+' . $digits;
        }
        if (str_starts_with($digits, '255') && strlen($digits) === 12) {
            return '+' . $digits;
        }
        if (str_starts_with($digits, '0') && strlen($digits) === 10) {
            return '+255' . substr($digits, 1);
        }
        if ((str_starts_with($digits, '6') || str_starts_with($digits, '7')) && strlen($digits) === 9) {
            return '+255' . $digits;
        }
        return '+' . $digits;
    }

    private static function recordSmsLog(string $provider, string $phone, string $message, ?string $senderId, string $status, string $response): void {
        try {
            $conn = getDBConnection();
            $uid = isset($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : null;
            $stmt = $conn->prepare("INSERT INTO sms_logs (provider, phone_number, message, sender_id, status, response, user_id) VALUES (?, ?, ?, ?, ?, ?, ?)");
            if ($stmt) {
                $p = substr($provider, 0, 50);
                $ph = substr($phone, 0, 20);
                $sid = $senderId !== null ? substr($senderId, 0, 20) : null;
                $st = substr($status, 0, 20);
                $stmt->bind_param("ssssssi", $p, $ph, $message, $sid, $st, $response, $uid);
                $stmt->execute();
                $stmt->close();
            }
        } catch (\Throwable $e) {
            error_log("[SMSService] Log error: " . $e->getMessage());
        }
    }
    
    /**
     * Send SMS using configured provider
     * 
     * @param string|array $phoneNumbers Single number or array of numbers
     * @param string $message Message to send
     * @param string|null $senderId Optional sender ID
     * @return array Response with status and details
     */
    public static function send($phoneNumbers, string $message, ?string $senderId = null): array {
        if (!self::isEnabled()) {
            return [
                'success' => false,
                'message' => 'SMS service is disabled',
                'provider' => null
            ];
        }
        
        $provider = self::getActiveProvider();
        $numbers = is_array($phoneNumbers) ? $phoneNumbers : [$phoneNumbers];
        $formattedNumbers = array_values(array_filter(array_map([self::class, 'formatPhone'], $numbers)));
        if (empty($formattedNumbers)) {
            return ['success' => false, 'message' => 'No valid phone numbers provided', 'provider' => $provider];
        }
        
        try {
            switch ($provider) {
                case self::PROVIDER_AFRICAS_TALKING:
                    $res = self::sendViaAfricasTalking($formattedNumbers, $message, $senderId);
                    break;
                    
                case self::PROVIDER_TWILIO:
                default:
                    $res = self::sendViaTwilio($formattedNumbers, $message, $senderId);
                    break;
            }
            foreach ($formattedNumbers as $num) {
                self::recordSmsLog($provider, $num, $message, $senderId, !empty($res['success']) ? 'sent' : 'failed', json_encode($res['details'] ?? $res['message']));
            }
            return $res;
        } catch (\Throwable $e) {
            error_log("[SMSService] Error: " . $e->getMessage());
            foreach ($formattedNumbers as $num) {
                self::recordSmsLog($provider, $num, $message, $senderId, 'failed', $e->getMessage());
            }
            return [
                'success' => false,
                'message' => $e->getMessage(),
                'provider' => $provider
            ];
        }
    }
    
    /**
     * Send SMS via Africa's Talking API
     */
    private static function sendViaAfricasTalking(array $phoneNumbers, string $message, ?string $senderId): array {
        $username = SettingService::getSetting('sms_africastalking_username', '');
        $apiKey = SettingService::getSetting('sms_africastalking_apikey', '');
        $defaultSender = SettingService::getSetting('sms_africastalking_senderid', 'LIPAPOLE');
        $isSandbox = SettingService::getSetting('sms_africastalking_sandbox', '1') === '1';
        
        if (empty($username) || empty($apiKey)) {
            throw new \Exception('Africa\'s Talking credentials not configured');
        }
        
        $endpoint = ($isSandbox || strtolower($username) === 'sandbox')
            ? 'https://api.sandbox.africastalking.com/version1/messaging/bulk'
            : 'https://api.africastalking.com/version1/messaging/bulk';
        
        $senderId = $senderId ?? $defaultSender;
        
        $payload = [
            'username' => $username,
            'message' => $message,
            'senderId' => $senderId,
            'phoneNumbers' => $phoneNumbers,
            'enqueue' => true
        ];
        
        $ch = curl_init($endpoint);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode($payload),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => [
                'Accept: application/json',
                'Content-Type: application/json',
                'apiKey: ' . $apiKey
            ],
            CURLOPT_TIMEOUT => 30,
            CURLOPT_SSL_VERIFYPEER => !self::isLocalDevelopment(),
            CURLOPT_SSL_VERIFYHOST => self::isLocalDevelopment() ? 0 : 2
        ]);
        
        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlError = curl_error($ch);
        curl_close($ch);
        
        if ($curlError) {
            throw new \Exception('cURL Error: ' . $curlError);
        }
        
        $data = json_decode($response, true);
        
        if ($httpCode !== 200 && $httpCode !== 201) {
            error_log('[SMSService] Africa\'s Talking API Error: HTTP ' . $httpCode . ' - Response: ' . $response);
            throw new \Exception('API Error: HTTP ' . $httpCode . ' - ' . ($data['description'] ?? $response));
        }
        
        // Process response
        $recipients = $data['SMSMessageData']['Recipients'] ?? [];
        $sent = 0;
        $failed = 0;
        
        foreach ($recipients as $recipient) {
            $statusCode = $recipient['statusCode'] ?? 0;
            if (in_array($statusCode, [100, 101, 102])) {
                $sent++;
            } else {
                $failed++;
            }
        }
        
        return [
            'success' => $sent > 0,
            'message' => "Sent to {$sent} recipients, failed: {$failed}",
            'provider' => self::PROVIDER_AFRICAS_TALKING,
            'details' => $data['SMSMessageData'] ?? null
        ];
    }
    
    /**
     * Send SMS via Twilio API
     */
    private static function sendViaTwilio(array $phoneNumbers, string $message, ?string $senderId): array {
        $accountSid = SettingService::getSetting('sms_twilio_account_sid', '');
        $authToken = SettingService::getSetting('sms_twilio_auth_token', '');
        $fromNumber = SettingService::getSetting('sms_twilio_from_number', '');
        
        if (empty($accountSid) || empty($authToken) || empty($fromNumber)) {
            throw new \Exception('Twilio credentials not configured');
        }
        
        $results = [];
        $sent = 0;
        $failed = 0;
        
        foreach ($phoneNumbers as $number) {
            $endpoint = "https://api.twilio.com/2010-04-01/Accounts/{$accountSid}/Messages.json";
            
            $payload = [
                'To' => $number,
                'From' => $fromNumber,
                'Body' => $message
            ];
            
            $ch = curl_init($endpoint);
            curl_setopt_array($ch, [
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => http_build_query($payload),
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_HTTPHEADER => [
                    'Content-Type: application/x-www-form-urlencoded'
                ],
                CURLOPT_USERPWD => $accountSid . ':' . $authToken,
                CURLOPT_TIMEOUT => 30,
                CURLOPT_SSL_VERIFYPEER => !self::isLocalDevelopment(),
                CURLOPT_SSL_VERIFYHOST => self::isLocalDevelopment() ? 0 : 2
            ]);
            
            $response = curl_exec($ch);
            $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $curlErr = curl_error($ch);
            curl_close($ch);
            
            if ($curlErr) {
                $failed++;
                $results[] = ['number' => $number, 'status' => 'failed', 'error' => $curlErr];
                continue;
            }
            $data = json_decode((string)$response, true);
            
            if ($httpCode === 201) {
                $sent++;
                $results[] = [
                    'number' => $number,
                    'status' => 'sent',
                    'sid' => $data['sid'] ?? null
                ];
            } else {
                $failed++;
                $results[] = [
                    'number' => $number,
                    'status' => 'failed',
                    'error' => $data['message'] ?? 'Unknown error'
                ];
            }
        }
        
        return [
            'success' => $sent > 0,
            'message' => "Sent to {$sent} recipients, failed: {$failed}",
            'provider' => self::PROVIDER_TWILIO,
            'details' => $results
        ];
    }
    
    /**
     * Send SMS to a single recipient (convenience method)
     */
    public static function sendSingle(string $phoneNumber, string $message, ?string $senderId = null): array {
        return self::send($phoneNumber, $message, $senderId);
    }
    
    /**
     * Get SMS balance/credit (Africa's Talking only)
     */
    public static function getBalance(): ?array {
        if (self::getActiveProvider() !== self::PROVIDER_AFRICAS_TALKING) {
            return null;
        }
        
        $username = SettingService::getSetting('sms_africastalking_username', '');
        $apiKey = SettingService::getSetting('sms_africastalking_apikey', '');
        $isSandbox = SettingService::getSetting('sms_africastalking_sandbox', '1') === '1';
        
        if (empty($username) || empty($apiKey)) {
            return null;
        }
        
        $base = ($isSandbox || strtolower($username) === 'sandbox')
            ? 'https://api.sandbox.africastalking.com'
            : 'https://api.africastalking.com';
        $endpoint = $base . '/version1/user?username=' . urlencode($username);
        
        $ch = curl_init($endpoint);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => [
                'Accept: application/json',
                'apiKey: ' . $apiKey
            ],
            CURLOPT_TIMEOUT => 10
        ]);
        
        $response = curl_exec($ch);
        $curlErr = curl_error($ch);
        curl_close($ch);
        if ($curlErr || $response === false) {
            return null;
        }
        
        $data = json_decode($response, true);
        
        return $data['UserData'] ?? null;
    }
    
    /**
     * Test SMS configuration
     */
    public static function testConfig(): array {
        $provider = self::getActiveProvider();
        $errors = [];
        
        if ($provider === self::PROVIDER_AFRICAS_TALKING) {
            if (empty(SettingService::getSetting('sms_africastalking_username', ''))) {
                $errors[] = 'Africa\'s Talking username is missing';
            }
            if (empty(SettingService::getSetting('sms_africastalking_apikey', ''))) {
                $errors[] = 'Africa\'s Talking API key is missing';
            }
            if (empty(SettingService::getSetting('sms_africastalking_senderid', ''))) {
                $errors[] = 'Africa\'s Talking sender ID is missing';
            }
        } else {
            if (empty(SettingService::getSetting('sms_twilio_account_sid', ''))) {
                $errors[] = 'Twilio Account SID is missing';
            }
            if (empty(SettingService::getSetting('sms_twilio_auth_token', ''))) {
                $errors[] = 'Twilio Auth Token is missing';
            }
            if (empty(SettingService::getSetting('sms_twilio_from_number', ''))) {
                $errors[] = 'Twilio From Number is missing';
            }
        }
        
        return [
            'valid' => empty($errors),
            'errors' => $errors,
            'provider' => $provider
        ];
    }
}
