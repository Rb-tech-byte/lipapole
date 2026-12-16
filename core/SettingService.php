<?php
/**
 * Setting Service
 */

namespace Core;

class SettingService {
    /**
     * Get a setting by key
     */
    public static function get($key, $default = null) {
        return \Core\Services\SettingService::getSetting($key, $default);
    }

    /**
     * Set a setting value
     */
    public static function set($key, $value, $updatedBy = null) {
        return \Core\Services\SettingService::setSetting($key, $value, $updatedBy);
    }

    /**
     * Get site branding info
     */
    public static function getBranding() {
        return \Core\Services\SettingService::getSiteBranding();
    }
}
