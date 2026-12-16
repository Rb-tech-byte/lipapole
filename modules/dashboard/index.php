<?php
/**
 * Modern Agentic Dashboard Router - Lipa ERP
 * Redirects authenticated users to their role-appropriate dashboard.
 */

require_once '../../core/config.php';

use Core\Middleware\AuthMiddleware;
use Core\Services\DashboardRouter;

// Ensure user is authenticated and session is valid
AuthMiddleware::requireAuth();

// Route to the correct dashboard based on role
DashboardRouter::route();
exit();
