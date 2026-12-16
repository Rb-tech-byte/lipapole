<?php
namespace Core\Services;

/**
 * EmailService handles SMTP configuration and sending emails.
 */
class EmailService {
    /**
     * Send an email using SMTP settings from system settings.
     */
    public static function sendEmail($to, $subject, $htmlBody) {
        $smtp_enabled = getSetting('smtp_enabled', '0');
        if ($smtp_enabled !== '1') {
            return ['success' => false, 'message' => 'SMTP is not enabled'];
        }

        $host = getSetting('smtp_host', '');
        $port = intval(getSetting('smtp_port', '587'));
        $username = getSetting('smtp_username', '');
        $password = getSetting('smtp_password', '');
        $from_email = trim((string)getSetting('smtp_from_email', ''));
        $from_name = str_replace(["\r", "\n"], '', (string)getSetting('smtp_from_name', 'Dashboard System'));
        $encryption = getSetting('smtp_encryption', 'tls');
        $to = trim((string)$to);
        $subject = str_replace(["\r", "\n"], '', (string)$subject);

        if (empty($host) || empty($username) || empty($password) || empty($from_email)) {
            return ['success' => false, 'message' => 'SMTP credentials not configured'];
        }
        if (strpbrk($to, "\r\n") !== false || !filter_var($to, FILTER_VALIDATE_EMAIL)) {
            return ['success' => false, 'message' => 'Invalid recipient email address'];
        }
        if (strpbrk($from_email, "\r\n") !== false || !filter_var($from_email, FILTER_VALIDATE_EMAIL)) {
            return ['success' => false, 'message' => 'Invalid sender email address'];
        }

        try {
            $isLocal = defined('DEBUG_MODE') && DEBUG_MODE;
            $context = stream_context_create([
                'ssl' => [
                    'verify_peer' => !$isLocal,
                    'verify_peer_name' => !$isLocal,
                    'allow_self_signed' => $isLocal
                ]
            ]);

            $prefix = ($encryption === 'ssl') ? 'ssl://' : '';
            $socket = @stream_socket_client(
                $prefix . $host . ':' . $port,
                $errno, $errstr, 30,
                STREAM_CLIENT_CONNECT, $context
            );

            if (!$socket) {
                return ['success' => false, 'message' => "Connection failed: $errstr"];
            }

            stream_set_timeout($socket, 10);

            $readResponse = function() use ($socket) {
                $response = '';
                while ($line = fgets($socket, 512)) {
                    $response .= $line;
                    if (isset($line[3]) && ($line[3] === ' ' || $line[3] === "\r")) break;
                }
                return trim($response);
            };

            $sendCommand = function($cmd) use ($socket, $readResponse) {
                fputs($socket, $cmd . "\r\n");
                return $readResponse();
            };

            $readResponse(); // greeting
            $sendCommand('EHLO ' . gethostname());

            if ($encryption === 'tls') {
                $resp = $sendCommand('STARTTLS');
                if (strpos($resp, '220') === false) {
                    fclose($socket);
                    return ['success' => false, 'message' => 'STARTTLS failed'];
                }
                $crypto = STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT;
                if (!stream_socket_enable_crypto($socket, true, $crypto)) {
                    fclose($socket);
                    return ['success' => false, 'message' => 'TLS encryption failed'];
                }
                $sendCommand('EHLO ' . gethostname());
            }

            $sendCommand('AUTH LOGIN');
            $sendCommand(base64_encode($username));
            $authResp = $sendCommand(base64_encode($password));

            if (strpos($authResp, '235') === false) {
                fclose($socket);
                return ['success' => false, 'message' => 'Authentication failed. Check username/password.'];
            }

            $resp = $sendCommand("MAIL FROM:<$from_email>");
            if (strpos($resp, '250') === false) {
                fclose($socket);
                return ['success' => false, 'message' => 'Sender rejected by server'];
            }

            $resp = $sendCommand("RCPT TO:<$to>");
            if (strpos($resp, '250') === false) {
                fclose($socket);
                return ['success' => false, 'message' => 'Recipient rejected by server'];
            }

            $resp = $sendCommand('DATA');
            if (strpos($resp, '354') === false) {
                fclose($socket);
                return ['success' => false, 'message' => 'DATA command rejected'];
            }

            $safeBody = preg_replace('/^\./m', '..', str_replace(["\r\n", "\r"], "\n", (string)$htmlBody));
            $safeBody = str_replace("\n", "\r\n", $safeBody);

            $msg = "From: =?UTF-8?B?" . base64_encode($from_name) . "?= <$from_email>\r\n";
            $msg .= "To: <$to>\r\n";
            $msg .= "Subject: =?UTF-8?B?" . base64_encode($subject) . "?=\r\n";
            $msg .= "MIME-Version: 1.0\r\n";
            $msg .= "Content-Type: text/html; charset=UTF-8\r\n";
            $msg .= "Date: " . date('r') . "\r\n";
            $msg .= "Message-ID: <" . uniqid() . "@" . gethostname() . ">\r\n";
            $msg .= "\r\n";
            $msg .= $safeBody . "\r\n.\r\n";

            fputs($socket, $msg);
            $sendResp = $readResponse();

            $sendCommand('QUIT');
            fclose($socket);

            if (strpos($sendResp, '250') !== false) {
                return ['success' => true, 'message' => 'Email sent successfully'];
            }

            return ['success' => false, 'message' => 'Email delivery failed'];

        } catch (\Exception $e) {
            if (isset($socket) && is_resource($socket)) fclose($socket);
            return ['success' => false, 'message' => 'SMTP error: ' . $e->getMessage()];
        }
    }

    /**
     * Get the HTML template for OTP emails.
     */
    public static function getOTPEmailTemplate($otp, $purpose = 'verify') {
        $branding = getSiteBranding();
        $siteName = htmlspecialchars($branding['site_name']);

        $title = ($purpose === 'verify') ? 'Verify Your Email' : 'Reset Your Password';
        $message = ($purpose === 'verify')
            ? 'Use the following OTP code to verify your email address:'
            : 'Use the following OTP code to reset your password:';

        return '<div style="font-family:Arial,sans-serif;max-width:500px;margin:0 auto;padding:20px;">'
            . '<div style="background:#111111;padding:20px;text-align:center;border-radius:8px 8px 0 0;">'
            . '<h1 style="color:#fff;margin:0;font-size:22px;">' . $siteName . '</h1>'
            . '</div>'
            . '<div style="background:#fff;padding:30px;border:1px solid #e9ecef;border-top:none;">'
            . '<h2 style="color:#333;margin-top:0;">' . $title . '</h2>'
            . '<p style="color:#666;">' . $message . '</p>'
            . '<div style="background:#f8f9fa;padding:20px;text-align:center;border-radius:8px;margin:20px 0;">'
            . '<span style="font-size:32px;font-weight:bold;letter-spacing:8px;color:#111111;">' . $otp . '</span>'
            . '</div>'
            . '<p style="color:#999;font-size:13px;">This code expires in 10 minutes. Do not share it with anyone.</p>'
            . '</div>'
            . '<div style="background:#f8f9fa;padding:15px;text-align:center;border-radius:0 0 8px 8px;border:1px solid #e9ecef;border-top:none;">'
            . '<p style="color:#999;font-size:12px;margin:0;">This is an automated message. Please do not reply.</p>'
            . '</div></div>';
    }

    /**
     * Build HTML for installment reminders.
     */
    public static function buildInstallmentEmailHtml($sub, $days_left, $siteName) {
        $statusLabel = $days_left < 0 ? 'EXPIRED' : ($days_left == 0 ? 'EXPIRING TODAY' : "EXPIRING IN $days_left DAYS");
        $statusColor = $days_left < 0 ? '#CC6200' : ($days_left <= 7 ? '#e65100' : ($days_left <= 30 ? '#FF9F1A' : '#FF7A00'));
        $currency = getCurrency();

        $member = htmlspecialchars($sub['customer_name'] ?? $sub['member_name'] ?? '');
        $invoice = htmlspecialchars($sub['invoice_no'] ?? '');
        $product = htmlspecialchars($sub['product_name'] ?? 'N/A');
        $expiry = htmlspecialchars($sub['expiry_date'] ?? 'N/A');
        $amount = number_format((float)($sub['total_amount'] ?? 0), 2);
        $payment = htmlspecialchars($sub['payment_status'] ?? 'Unknown');

        return '<div style="font-family:Arial,sans-serif;max-width:550px;margin:0 auto;padding:20px;">'
            . '<div style="background:#111111;padding:20px;text-align:center;border-radius:8px 8px 0 0;">'
            . '<h1 style="color:#fff;margin:0;font-size:20px;">' . htmlspecialchars($siteName) . '</h1>'
            . '</div>'
            . '<div style="background:#fff;padding:25px;border:1px solid #e9ecef;border-top:none;">'
            . '<div style="text-align:center;margin-bottom:20px;">'
            . '<span style="display:inline-block;padding:8px 20px;background:' . $statusColor . ';color:#fff;border-radius:20px;font-weight:700;font-size:14px;letter-spacing:1px;">' . $statusLabel . '</span>'
            . '</div>'
            . '<h2 style="color:#333;margin-top:0;font-size:18px;">Installment Reminder</h2>'
            . '<table style="width:100%;border-collapse:collapse;font-size:14px;">'
            . '<tr style="border-bottom:1px solid #eee;"><td style="padding:10px 0;color:#666;width:140px;">Member</td><td style="padding:10px 0;font-weight:600;">' . $member . '</td></tr>'
            . '<tr style="border-bottom:1px solid #eee;"><td style="padding:10px 0;color:#666;">Invoice No</td><td style="padding:10px 0;font-weight:600;">' . $invoice . '</td></tr>'
            . '<tr style="border-bottom:1px solid #eee;"><td style="padding:10px 0;color:#666;">Product</td><td style="padding:10px 0;">' . $product . '</td></tr>'
            . '<tr style="border-bottom:1px solid #eee;"><td style="padding:10px 0;color:#666;">Expiry Date</td><td style="padding:10px 0;font-weight:600;color:' . $statusColor . ';">' . $expiry . '</td></tr>'
            . '<tr style="border-bottom:1px solid #eee;"><td style="padding:10px 0;color:#666;">Days Left</td><td style="padding:10px 0;font-weight:700;color:' . $statusColor . ';">' . $days_left . '</td></tr>'
            . '<tr style="border-bottom:1px solid #eee;"><td style="padding:10px 0;color:#666;">Amount</td><td style="padding:10px 0;">' . $currency . ' ' . $amount . '</td></tr>'
            . '<tr style="border-bottom:1px solid #eee;"><td style="padding:10px 0;color:#666;">Payment</td><td style="padding:10px 0;">' . $payment . '</td></tr>'
            . '</table>'
            . '</div>'
            . '<div style="background:#f8f9fa;padding:15px;text-align:center;border-radius:0 0 8px 8px;border:1px solid #e9ecef;border-top:none;">'
            . '<p style="color:#999;font-size:12px;margin:0;">This is an automated notification from ' . htmlspecialchars($siteName) . '. Please do not reply.</p>'
            . '</div></div>';
    }

    /**
     * Build a general branded HTML email frame.
     */
    public static function buildGeneralTemplate($title, $content, $cta_text = null, $cta_link = null) {
        $branding = getSiteBranding();
        $siteName = htmlspecialchars($branding['site_name']);
        $safeTitle = htmlspecialchars((string)$title, ENT_QUOTES, 'UTF-8');
        
        $cta_html = '';
        if ($cta_text && $cta_link) {
            $safeCtaText = htmlspecialchars((string)$cta_text, ENT_QUOTES, 'UTF-8');
            $safeCtaLink = htmlspecialchars((string)$cta_link, ENT_QUOTES, 'UTF-8');
            $cta_html = '<div style="text-align:center;margin:30px 0;">'
                . '<a href="' . $safeCtaLink . '" style="background:#111111;color:#fff;padding:12px 25px;text-decoration:none;border-radius:6px;font-weight:bold;display:inline-block;">' . $safeCtaText . '</a>'
                . '</div>';
        }

        return '<div style="font-family:Arial,sans-serif;max-width:600px;margin:0 auto;padding:20px;background-color:#f4f4f4;">'
            . '<div style="background:#111111;padding:30px;text-align:center;border-radius:12px 12px 0 0;">'
            . '<h1 style="color:#fff;margin:0;font-size:24px;letter-spacing:1px;">' . $siteName . '</h1>'
            . '</div>'
            . '<div style="background:#fff;padding:40px;border-radius:0 0 12px 12px;box-shadow:0 4px 10px rgba(0,0,0,0.05);">'
            . '<h2 style="color:#111;margin-top:0;font-size:20px;border-bottom:2px solid #f0f0f0;padding-bottom:15px;">' . $safeTitle . '</h2>'
            . '<div style="color:#444;line-height:1.6;font-size:15px;margin-top:20px;">' . $content . '</div>'
            . $cta_html
            . '<div style="margin-top:40px;padding-top:20px;border-top:1px solid #eee;color:#999;font-size:12px;text-align:center;">'
            . '<p>© ' . date('Y') . ' ' . $siteName . '. All rights reserved.</p>'
            . '<p>You are receiving this because of an action associated with your account.</p>'
            . '</div></div></div>';
    }

    /**
     * Send email for new installment plan started.
     */
    public static function sendInstallmentStartedEmail($to, $data) {
        $product = htmlspecialchars($data['product_name']);
        $amount = number_format($data['total_amount'], 2);
        $currency = getCurrency();
        $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
        $host = $_SERVER['HTTP_HOST'] ?? 'localhost';
        $absPlanUrl = $scheme . '://' . $host . BASE_URL . 'modules/installments/';
        
        $content = "<p>Congratulations! Your new installment plan for <strong>$product</strong> has been successfully created.</p>"
            . "<ul>"
            . "<li><strong>Total Amount:</strong> $currency $amount</li>"
            . "<li><strong>Plan ID:</strong> #" . (int)$data['plan_id'] . "</li>"
            . "<li><strong>Duration:</strong> " . htmlspecialchars((string)($data['duration_months'] ?? 'N/A')) . " months</li>"
            . "</ul>"
            . "<p>You can track your progress and make payments from your dashboard.</p>";
            
        $body = self::buildGeneralTemplate("Installment Plan Started", $content, "View My Plan", $absPlanUrl);
        return self::sendEmail($to, "Your Installment Plan has Started: $product", $body);
    }
}
