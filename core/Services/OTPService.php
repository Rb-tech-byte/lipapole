<?php
namespace Core\Services;

/**
 * OTPService handles generation and verification of One-Time Passwords for email and password resets.
 */
class OTPService {
    /**
     * Generate a random 6-digit numeric OTP.
     */
    public static function generateOTP() {
        return str_pad(random_int(0, 999999), 6, '0', STR_PAD_LEFT);
    }

    private static function getAttemptKey(string $scope, string $email): string {
        $ip = $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
        return 'otp_fail_' . $scope . '_' . hash('sha256', strtolower(trim($email)) . '|' . $ip);
    }

    /**
     * Create an email verification record and return the OTP.
     */
    public static function createEmailVerification($user_id, $email) {
        try {
            $conn = getDBConnection();

            // Enforce 60-second resend cooldown
            $cool = $conn->prepare("SELECT id FROM email_verifications WHERE user_id = ? AND created_at > DATE_SUB(NOW(), INTERVAL 60 SECOND) LIMIT 1");
            if ($cool) {
                $cool->bind_param("i", $user_id);
                $cool->execute();
                if ($cool->get_result()->num_rows > 0) {
                    $cool->close();
                    return false;
                }
                $cool->close();
            }

            $otp = self::generateOTP();
            \Core\Cache\CacheStore::getInstance()->forget(self::getAttemptKey('email', $email));

            $stmt = $conn->prepare("DELETE FROM email_verifications WHERE user_id = ?");
            if (!$stmt) return false;
            $stmt->bind_param("i", $user_id);
            $stmt->execute();
            $stmt->close();

            $stmt = $conn->prepare("INSERT INTO email_verifications (user_id, email, otp_code, expires_at) VALUES (?, ?, ?, DATE_ADD(NOW(), INTERVAL 10 MINUTE))");
            if (!$stmt) return false;
            $stmt->bind_param("iss", $user_id, $email, $otp);
            $stmt->execute();
            $stmt->close();

            return $otp;
        } catch (\Throwable $e) {
            error_log("Create email verification error: " . $e->getMessage());
            return false;
        }
    }

    /**
     * Verify an email OTP atomically with brute-force protection.
     */
    public static function verifyEmailOTP($email, $otp) {
        try {
            $cache = \Core\Cache\CacheStore::getInstance();
            $attKey = self::getAttemptKey('email', (string)$email);
            $attempts = (int)($cache->get($attKey) ?? 0);
            if ($attempts >= 5) {
                return false;
            }

            $conn = getDBConnection();
            // Atomic claim prevents concurrent replay
            $update = $conn->prepare("UPDATE email_verifications SET used = 1 WHERE email = ? AND otp_code = ? AND used = 0 AND expires_at > NOW()");
            if (!$update) return false;
            $update->bind_param("ss", $email, $otp);
            $update->execute();
            $claimed = $update->affected_rows > 0;
            $update->close();

            if ($claimed) {
                $cache->forget($attKey);
                $stmt = $conn->prepare("SELECT user_id FROM email_verifications WHERE email = ? AND otp_code = ? ORDER BY id DESC LIMIT 1");
                if ($stmt) {
                    $stmt->bind_param("ss", $email, $otp);
                    $stmt->execute();
                    $row = $stmt->get_result()->fetch_assoc();
                    $stmt->close();
                    if ($row) {
                        $verify = $conn->prepare("UPDATE users SET email_verified = 1 WHERE user_id = ?");
                        if ($verify) {
                            $uid = (int)$row['user_id'];
                            $verify->bind_param("i", $uid);
                            $verify->execute();
                            $verify->close();
                        }
                    }
                }
                return true;
            }

            $attempts++;
            $cache->set($attKey, $attempts, 900);
            if ($attempts >= 5) {
                $inv = $conn->prepare("UPDATE email_verifications SET used = 1 WHERE email = ? AND used = 0");
                if ($inv) {
                    $inv->bind_param("s", $email);
                    $inv->execute();
                    $inv->close();
                }
            }
            return false;
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * Create a password reset record and return the OTP.
     */
    public static function createPasswordReset($email) {
        try {
            $conn = getDBConnection();

            $stmt = $conn->prepare("SELECT user_id FROM users WHERE email = ?");
            if (!$stmt) return false;
            $stmt->bind_param("s", $email);
            $stmt->execute();
            $result = $stmt->get_result();

            if ($result->num_rows == 0) {
                $stmt->close();
                return false;
            }
            $stmt->close();

            // Enforce 60-second resend cooldown
            $cool = $conn->prepare("SELECT id FROM password_resets WHERE email = ? AND created_at > DATE_SUB(NOW(), INTERVAL 60 SECOND) LIMIT 1");
            if ($cool) {
                $cool->bind_param("s", $email);
                $cool->execute();
                if ($cool->get_result()->num_rows > 0) {
                    $cool->close();
                    return false;
                }
                $cool->close();
            }

            $otp = self::generateOTP();
            \Core\Cache\CacheStore::getInstance()->forget(self::getAttemptKey('reset', $email));

            $del = $conn->prepare("DELETE FROM password_resets WHERE email = ?");
            if (!$del) return false;
            $del->bind_param("s", $email);
            $del->execute();
            $del->close();

            $stmt = $conn->prepare("INSERT INTO password_resets (email, otp_code, expires_at) VALUES (?, ?, DATE_ADD(NOW(), INTERVAL 15 MINUTE))");
            if (!$stmt) return false;
            $stmt->bind_param("ss", $email, $otp);
            $stmt->execute();
            $stmt->close();

            return $otp;
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * Verify a password reset OTP atomically with brute-force protection.
     */
    public static function verifyPasswordResetOTP($email, $otp) {
        try {
            $cache = \Core\Cache\CacheStore::getInstance();
            $attKey = self::getAttemptKey('reset', (string)$email);
            $attempts = (int)($cache->get($attKey) ?? 0);
            if ($attempts >= 5) {
                return false;
            }

            $conn = getDBConnection();
            $update = $conn->prepare("UPDATE password_resets SET used = 1 WHERE email = ? AND otp_code = ? AND used = 0 AND expires_at > NOW()");
            if (!$update) return false;
            $update->bind_param("ss", $email, $otp);
            $update->execute();
            $claimed = $update->affected_rows > 0;
            $update->close();

            if ($claimed) {
                $cache->forget($attKey);
                return true;
            }

            $attempts++;
            $cache->set($attKey, $attempts, 900);
            if ($attempts >= 5) {
                $inv = $conn->prepare("UPDATE password_resets SET used = 1 WHERE email = ? AND used = 0");
                if ($inv) {
                    $inv->bind_param("s", $email);
                    $inv->execute();
                    $inv->close();
                }
            }
            return false;
        } catch (\Throwable $e) {
            return false;
        }
    }
}
