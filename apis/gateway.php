<?php
/**
 * Global API Gateway
 * Secured with AuthMiddleware pipeline.
 */

require_once '../core/config.php';
require_once '../core/Autoloader.php';

use Core\Middleware\AuthMiddleware;
use Core\Http\Response;

header('Content-Type: application/json; charset=utf-8');

$module = strtolower(trim((string)($_GET['module'] ?? '')));
$action = $_GET['action'] ?? '';

if (($module === '' || $action === '') && !empty($_GET['path'])) {
    $parts = array_values(array_filter(explode('/', trim((string)$_GET['path'], '/'))));
    $module = strtolower(trim((string)($parts[0] ?? $module)));
    $action = $parts[1] ?? $action;
    $_GET['module'] = $module;
    $_GET['action'] = $action;
}

if (empty($module) || empty($action)) {
    Response::error('Missing module or action parameter', 400);
}

if (!preg_match('/^[a-z0-9_-]+$/', $module)) {
    Response::error('Invalid module parameter', 400);
}

if (!preg_match('/^[A-Za-z0-9_-]+$/', (string)$action)) {
    Response::error('Invalid action parameter', 400);
}

// Run authentication & session validation pipeline
AuthMiddleware::requireAuth();

// Enforce CSRF protection on state-changing HTTP methods
$method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
if (in_array($method, ['POST', 'PUT', 'DELETE', 'PATCH'], true)) {
    \Core\Helpers\SecurityHelper::requireValidCSRF();
}

// Route to module-specific API handler
$handlerPath = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'modules' . DIRECTORY_SEPARATOR . $module . DIRECTORY_SEPARATOR . 'api' . DIRECTORY_SEPARATOR . 'handler.php';

if (file_exists($handlerPath)) {
    require_once $handlerPath;
} else {
    Response::notFound("Module handler not found for: {$module}");
}
