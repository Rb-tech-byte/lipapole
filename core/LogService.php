<?php
/**
 * Log Service
 */

namespace Core;

class LogService {
    /**
     * Record an activity log
     */
    public static function log($userId, $username, $action, $details = '') {
        return \Core\Services\ActivityLogService::logActivity($userId, $username, $action, $details);
    }
}
