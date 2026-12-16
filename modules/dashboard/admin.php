<?php
/**
 * Legacy Admin Dashboard redirector
 */
require_once '../../core/config.php';
\Core\Middleware\AuthMiddleware::requireAuth();
\Core\Services\DashboardRouter::route();
exit();
