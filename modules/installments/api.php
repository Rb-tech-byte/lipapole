<?php
/**
 * Deprecated legacy endpoint — consolidated into apis/gateway.php (/api/installments/{action}).
 */

require_once '../../core/config.php';

use Core\Middleware\AuthMiddleware;

AuthMiddleware::requireAuth();

http_response_code(410);
header('Content-Type: application/json; charset=utf-8');
echo json_encode([
    'success' => false,
    'message' => 'This legacy endpoint has been retired. Use apis/gateway.php?module=installments.'
]);
exit;
