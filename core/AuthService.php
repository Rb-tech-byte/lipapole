<?php
/**
 * Auth Service
 */

namespace Core;

class AuthService {
    /**
     * Generate a 6-digit OTP
     */
    public static function generateOTP() {
        return str_pad(random_int(0, 999999), 6, '0', STR_PAD_LEFT);
    }

    /**
     * Create email verification record
     */
    public static function createEmailVerification($userId, $email) {
        $otp = self::generateOTP();
        $db = Database::getInstance();
        
        $db->query("DELETE FROM email_verifications WHERE user_id = ?", [$userId], "i");
        $db->query("INSERT INTO email_verifications (user_id, email, otp_code, expires_at) VALUES (?, ?, ?, DATE_ADD(NOW(), INTERVAL 10 MINUTE))", [$userId, $email, $otp], "iss");
        
        return $otp;
    }

    /**
     * Create remember me token
     */
    public static function createRememberToken($userId) {
        $token = bin2hex(random_bytes(32));
        $hash = hash('sha256', $token);
        $db = Database::getInstance();
        
        $db->query("DELETE FROM remember_tokens WHERE user_id = ?", [$userId], "i");
        $db->query("INSERT INTO remember_tokens (user_id, token_hash, expires_at) VALUES (?, ?, DATE_ADD(NOW(), INTERVAL 30 DAY))", [$userId, $hash], "is");
        
        $secure = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off');
        setcookie('remember_token', $token, time() + (86400 * 30), '/', '', $secure, true);
        
        return $token;
    }
}
