<?php
/**
 * System Real-Time API
 * Provides lightweight polling for live updates.
 */

require_once '../core/config.php';

use Core\Services\AuthService;
use Core\Http\Response;

header('Content-Type: application/json; charset=utf-8');

// Quick authentication & session validity check
if (session_status() !== PHP_SESSION_ACTIVE || !isset($_SESSION['user_id'])) {
    Response::unauthorized();
}

$user_id = (int)$_SESSION['user_id'];
$lastActivity = (int)($_SESSION['LAST_ACTIVITY'] ?? 0);
$elapsed = $lastActivity > 0 ? (time() - $lastActivity) : 0;
$sessionExpired = ($lastActivity <= 0) || ($elapsed >= SESSION_TIMEOUT);
$forceLoggedOut = AuthService::checkForceLogout();

if ($sessionExpired || $forceLoggedOut) {
    $_SESSION = [];
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_destroy();
    }
    Response::json([
        'success' => false,
        'authenticated' => false,
        'session' => [
            'valid' => false,
            'forced_logout' => $forceLoggedOut,
            'expires_in' => 0
        ],
        'message' => $forceLoggedOut ? 'Session terminated by administrator' : 'Session expired'
    ], 401);
}

$action = $_GET['action'] ?? 'poll';

switch ($action) {
    case 'poll':
        // 1. Get Notification Count
        $notifCount = getUnreadNotificationCount($user_id);
        
        // 2. Check for "System Alive" (Session check)
        $expiresIn = max(0, SESSION_TIMEOUT - $elapsed);
        
        Response::json([
            'success' => true,
            'authenticated' => true,
            'timestamp' => time(),
            'notifications' => [
                'unread' => $notifCount
            ],
            'session' => [
                'valid' => true,
                'expires_in' => $expiresIn
            ]
        ]);
        break;

    default:
        Response::notFound();
}
