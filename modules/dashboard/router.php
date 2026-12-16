<?php
/**
 * Dashboard Router
 * Unified entry point that redirects users to their role-appropriate dashboard.
 * Replaces the old monolithic index.php for role-based navigation.
 */

require_once '../../core/config.php';

// Ensure user is authenticated and session is valid
\Core\Middleware\AuthMiddleware::requireAuth();

// Route to the correct dashboard
\Core\Services\DashboardRouter::route();
