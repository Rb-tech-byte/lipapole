<?php
/**
 * Logout Handler
 */

require_once '../../core/config.php';

use Core\Services\AuthService;
use Core\Services\ActivityLogService;

if (isset($_SESSION['user_id'])) {
    ActivityLogService::logActivity($_SESSION['user_id'], $_SESSION['username'], 'Logout', 'User logged out');
    AuthService::removeUserSession();
    AuthService::clearRememberToken(null);
}

// Destroy session
$_SESSION = array();
if (isset($_COOKIE[session_name()])) {
    setcookie(session_name(), '', time() - 3600, '/');
}
session_destroy();

header("Location: " . BASE_URL . "modules/auth/login.php");
exit();
