<?php
/**
 * Production Selcom webhook endpoint.
 *
 * The endpoint stays intentionally thin: request parsing, idempotency,
 * transaction updates, receipts, notifications, and logging live in
 * Core\Services\SelcomWebhookService.
 */

require_once __DIR__ . '/../core/config.php';

header('Content-Type: application/json');
http_response_code(200);

try {
    $rawInput = file_get_contents('php://input') ?: '';
    $headers = function_exists('getallheaders') ? (getallheaders() ?: []) : [];
    if (empty($headers)) {
        foreach ($_SERVER as $key => $value) {
            if (strpos($key, 'HTTP_') === 0) {
                $headerName = str_replace(' ', '-', ucwords(strtolower(str_replace('_', ' ', substr($key, 5)))));
                $headers[$headerName] = $value;
            }
        }
    }
    $service = new \Core\Services\SelcomWebhookService();
    $result = $service->handleRequest($rawInput, $headers, $_SERVER, $_POST);
    $safeResponse = [
        'success' => !empty($result['success']),
        'status' => $result['status'] ?? (!empty($result['success']) ? 'processed' : 'acknowledged'),
        'message' => !empty($result['success']) ? ($result['message'] ?? 'Webhook processed') : 'Webhook acknowledged'
    ];
    echo json_encode($safeResponse, JSON_UNESCAPED_SLASHES);
} catch (Throwable $e) {
    error_log('[SelcomWebhookEndpoint] ' . $e->getMessage());
    echo json_encode([
        'success' => true,
        'message' => 'Webhook acknowledged'
    ]);
}
