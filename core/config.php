<?php
/**
 * Core Configuration & Bootstrap
 * This file initializes the system and provides backward compatibility stubs.
 */

require_once __DIR__ . '/config/constants.php';
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/Autoloader.php';

// Error handling
error_reporting(E_ALL);
ini_set('display_errors', DEBUG_MODE ? 1 : 0);
ini_set('log_errors', 1);
ini_set('error_log', CORE_PATH . 'error_log.txt');

// Site security headers
if (!headers_sent()) {
    header("X-Frame-Options: DENY");
    header("X-Content-Type-Options: nosniff");
    header("X-XSS-Protection: 1; mode=block");
}

// Initialize Session
if (session_status() === PHP_SESSION_NONE && php_sapi_name() !== 'cli') {
    // Set session save path to writable directory
    $sessionPath = sys_get_temp_dir() . '/lipa_sessions';
    if (!is_dir($sessionPath)) {
        @mkdir($sessionPath, 0700, true);
    }
    if (is_writable($sessionPath)) {
        session_save_path($sessionPath);
    }
    
    $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off');
    ini_set('session.cookie_httponly', 1);
    ini_set('session.use_strict_mode', 1);
    ini_set('session.cookie_samesite', 'Lax');
    if ($isHttps) {
        ini_set('session.cookie_secure', 1);
    }
    session_start();
}

/**
 * DATABASE SINGLETON (Legacy Bridge — shares the same mysqli instance as Core\Database)
 */
function getDBConnection($forceNew = false) {
    return \Core\Database::getInstance()->getConnection();
}

/**
 * BACKWARD COMPATIBILITY STUBS
 * These functions call the new Service-oriented architecture.
 */

// Auth & Session
function checkSessionTimeout() {
    if (isset($_SESSION['LAST_ACTIVITY']) && (time() - $_SESSION['LAST_ACTIVITY'] > SESSION_TIMEOUT)) {
        \Core\Services\AuthService::removeUserSession();
        session_unset();
        session_destroy();
        return false;
    }
    if (\Core\Services\AuthService::checkForceLogout()) {
        \Core\Services\AuthService::removeUserSession();
        session_unset();
        session_destroy();
        return false;
    }
    $_SESSION['LAST_ACTIVITY'] = time();
    if (isset($_SESSION['user_id'])) {
        \Core\Services\AuthService::trackUserSession($_SESSION['user_id']);
    }
    return true;
}

function hasPermission($perm) { return \Core\Services\RBACService::hasPermission($perm); }
function loadUserPermissions($id) { return \Core\Services\RBACService::loadUserPermissions($id); }
function logActivity($u_id, $u_name, $act, $det = '') { return \Core\Services\ActivityLogService::logActivity($u_id, $u_name, $act, $det); }
function getActivityLogs($user_id = null, $isAdmin = false, $limit = null) { return \Core\Services\ActivityLogService::getActivityLogs($user_id, $isAdmin, $limit); }
function getAllRoles() { return \Core\Services\RBACService::getAllRoles(); }

// Security & Validation
function generateCSRFToken() { return \Core\Helpers\SecurityHelper::generateCSRFToken(); }
function validateCSRFToken($t) { return \Core\Helpers\SecurityHelper::validateCSRFToken($t); }
function validateUsername($u) { return \Core\Helpers\SecurityHelper::validateUsername($u); }
function validatePassword($p) { return \Core\Helpers\SecurityHelper::validatePassword($p); }

// Login Protection
function checkLoginAttempts($u) { return \Core\Helpers\SecurityHelper::checkLoginAttempts($u); }
function recordLoginAttempt($u) { return \Core\Helpers\SecurityHelper::recordLoginAttempt($u); }
function clearLoginAttempts($u) { return \Core\Helpers\SecurityHelper::clearLoginAttempts($u); }

// Auth Extras
function trackUserSession($id) { return \Core\Services\AuthService::trackUserSession($id); }
function createRememberToken($id) { return \Core\Services\AuthService::createRememberToken($id); }
function cleanExpiredSessions($t) { return \Core\Services\AuthService::cleanExpiredSessions($t); }

// Notifications
function createNotification($u, $t, $m, $ty = 'info', $l = null) { return \Core\NotificationService::create($u, $t, $m, $ty, $l); }
function createNotificationForAdmins($t, $m, $ty = 'info', $l = null) { return \Core\NotificationService::createForAdmins($t, $m, $ty, $l); }
function getUnreadNotificationCount($u) { return \Core\NotificationService::getUnreadCount($u); }
function getNotifications($u, $lim = 10) { return \Core\NotificationService::getNotifications($u, $lim); }
function markNotificationRead($id, $u, $type = 'system') { return \Core\NotificationService::markRead($id, $u, $type); }
function markAllNotificationsRead($u) { return \Core\NotificationService::markAllRead($u); }
function logNotification($sl, $email, $rtype, $rname, $ntype, $days, $subj, $body, $status = 'Sent', $err = null, $trigBy = 'system', $trigUser = null) {
    return \Core\NotificationService::logEmailNotification($sl, $email, $rtype, $rname, $ntype, $days, $subj, $body, $status, $err, $trigBy, $trigUser);
}

// Theme & Upload helpers
function setUserTheme($user_id, $primary, $secondary, $accent, $mode = 'light') { return \Core\Services\ThemeService::setUserTheme($user_id, $primary, $secondary, $accent, $mode); }
function uploadProfileImage($file, $user_id) { return \Core\Services\UploadService::uploadProfileImage($file, $user_id); }
function getProfileImage($user_id) { return \Core\Services\UploadService::getProfileImage($user_id); }
function deleteProfileImage($relative_path) { return \Core\Services\UploadService::deleteFile($relative_path); }

// Settings
function getSetting($k, $d = null) { return \Core\Services\SettingService::getSetting($k, $d); }
function setSetting($k, $v, $u = null) { return \Core\Services\SettingService::setSetting($k, $v, $u); }
function getSiteBranding() { return \Core\Services\SettingService::getSiteBranding(); }
function getCurrency() { return \Core\Services\SettingService::getCurrency(); }
function isMaintenanceMode() { return \Core\Services\SettingService::getSetting('maintenance_mode', '0') === '1'; }

// Email & OTP
function sendEmail($t, $s, $b) { return \Core\Services\EmailService::sendEmail($t, $s, $b); }
function generateOTP() { return \Core\Services\OTPService::generateOTP(); }
function createEmailVerification($id, $em) { return \Core\Services\OTPService::createEmailVerification($id, $em); }
function verifyEmailOTP($em, $otp) { return \Core\Services\OTPService::verifyEmailOTP($em, $otp); }
function createPasswordReset($em) { return \Core\Services\OTPService::createPasswordReset($em); }
function verifyPasswordResetOTP($em, $otp) { return \Core\Services\OTPService::verifyPasswordResetOTP($em, $otp); }
function getOTPEmailTemplate($otp, $type = 'verify') { return \Core\Services\EmailService::getOTPEmailTemplate($otp, $type); }

// Role & Ownership helpers (new architecture)
function getCurrentRole() { return $_SESSION['role'] ?? null; }
function isAdmin() { return \Core\Middleware\OwnershipValidator::isAdmin(); }
function isStaff() { return \Core\Middleware\OwnershipValidator::isStaff(); }
function isCustomer() { return \Core\Middleware\OwnershipValidator::isCustomer(); }
function isElevated() { return \Core\Middleware\OwnershipValidator::isElevated(); }
function ownsPlan($planId) { return \Core\Middleware\OwnershipValidator::ownsPlan($planId); }
function ownsPayment($paymentId) { return \Core\Middleware\OwnershipValidator::ownsPayment($paymentId); }
function scopeWhere($col = 'user_id') { return \Core\Middleware\OwnershipValidator::scopeWhere($col); }

// Dashboard routing helper
function routeDashboard() { return \Core\Services\DashboardRouter::route(); }

// Auto-login from Remember Me cookie
if (php_sapi_name() !== 'cli' && !isset($_SESSION['user_id']) && isset($_COOKIE['remember_token'])) {
    $user = \Core\Services\AuthService::validateRememberToken();
    if ($user) {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_regenerate_id(true);
        }
        $_SESSION['user_id'] = $user['user_id'];
        $_SESSION['username'] = $user['username'];
        $_SESSION['full_name'] = $user['full_name'];
        $_SESSION['role'] = $user['role'];
        $_SESSION['role_id'] = $user['role_id'];
        loadUserPermissions($user['user_id']);
        $_SESSION['LAST_ACTIVITY'] = time();
        trackUserSession($user['user_id']);
        createRememberToken($user['user_id']);
    }
}
