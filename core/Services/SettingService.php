<?php
namespace Core\Services;

/**
 * SettingService manages system settings and site branding information.
 */
class SettingService {
    private static $cache = [];
    private static $isLoaded = false;

    private static function isSecretKey(string $key): bool {
        $k = strtolower($key);
        return str_contains($k, 'secret') || str_contains($k, 'password') || str_contains($k, 'apikey') || str_contains($k, 'api_key') || str_contains($k, 'token') || str_contains($k, 'sid');
    }

    /**
     * Retrieve a setting value from the database with multi-layer caching.
     */
    public static function getSetting($key, $default = null) {
        // 1. In-memory Cache HIT
        if (array_key_exists($key, self::$cache)) {
            return self::$cache[$key];
        }

        // 2. Load ALL settings on first miss to optimize future calls
        if (!self::$isLoaded) {
            self::loadAllSettings();
            if (array_key_exists($key, self::$cache)) return self::$cache[$key];
        }

        // 3. Persistent Cache HIT (non-secret keys)
        if (!self::isSecretKey((string)$key)) {
            $cached = \Core\Cache\CacheStore::getInstance()->get("setting_$key");
            if ($cached !== null) {
                self::$cache[$key] = $cached;
                return $cached;
            }
        }

        return $default;
    }

    private static function loadAllSettings() {
        try {
            $conn = getDBConnection();
            $result = $conn->query("SELECT setting_key, setting_value FROM system_settings");
            if (!$result) {
                return;
            }
            $publicBlob = [];
            while ($row = $result->fetch_assoc()) {
                $k = $row['setting_key'];
                $v = $row['setting_value'];
                self::$cache[$k] = $v;
                if (!self::isSecretKey($k)) {
                    $publicBlob[$k] = $v;
                }
            }
            if (!empty($publicBlob)) {
                \Core\Cache\CacheStore::getInstance()->set('all_public_settings', $publicBlob, 3600);
            }
            self::$isLoaded = true;
        } catch (\Throwable $e) {
            error_log("Load all settings error: " . $e->getMessage());
        }
    }

    /**
     * Update or create a setting in the database.
     */
    public static function setSetting($key, $value, $updated_by = null) {
        try {
            $conn = getDBConnection();
            $updatedByInt = (!empty($updated_by) && (int)$updated_by > 0) ? (int)$updated_by : null;
            $valStr = (string)$value;
            $stmt = $conn->prepare("INSERT INTO system_settings (setting_key, setting_value, updated_by) VALUES (?, ?, ?)
                                   ON DUPLICATE KEY UPDATE setting_value = ?, updated_by = ?");
            if (!$stmt) return false;
            $stmt->bind_param("ssisi", $key, $valStr, $updatedByInt, $valStr, $updatedByInt);
            $result = $stmt->execute();
            $stmt->close();

            if ($result) {
                self::$cache[$key] = $valStr;
                if (self::isSecretKey((string)$key)) {
                    \Core\Cache\CacheStore::getInstance()->forget("setting_$key");
                } else {
                    \Core\Cache\CacheStore::getInstance()->set("setting_$key", $valStr, 3600);
                }
                \Core\Cache\CacheStore::getInstance()->forget('all_public_settings');
            }
            return $result;
        } catch (\Throwable $e) {
            error_log("Set setting error: " . $e->getMessage());
            return false;
        }
    }

    /**
     * Get site branding information (name, logo, copyright).
     */
    public static function getSiteBranding() {
        $defaults = [
            'site_name' => 'Lipa Pole',
            'site_logo' => 'assets/img/favicon.png',
            'copyright_text' => '&copy; ' . date('Y') . ' Lipa Pole. All rights reserved.'
        ];

        try {
            $name = self::getSetting('company_name') ?: self::getSetting('site_name');
            $logo = self::getSetting('company_logo_url') ?: self::getSetting('site_logo');
            $copyright = self::getSetting('copyright_text');

            return [
                'site_name' => !empty($name) ? $name : $defaults['site_name'],
                'site_logo' => !empty($logo) ? $logo : $defaults['site_logo'],
                'copyright_text' => !empty($copyright) ? $copyright : $defaults['copyright_text']
            ];
        } catch (\Exception $e) {
            return $defaults;
        }
    }

    /**
     * Get system currency symbol.
     */
    public static function getCurrency() {
        $c = self::getSetting('currency') ?: self::getSetting('currency_symbol', 'Tsh');
        return !empty($c) ? $c : 'Tsh';
    }

    /**
     * Get API credentials for external services.
     */
    public static function getApiSettings() {
        return [
            'selcom_api_key'    => self::getSetting('selcom_api_key', ''),
            'selcom_vendor'     => self::getSetting('selcom_vendor', ''),
            'twilio_sid'        => self::getSetting('sms_twilio_account_sid') ?: self::getSetting('twilio_sid', ''),
            'twilio_auth_token' => self::getSetting('sms_twilio_auth_token') ?: self::getSetting('twilio_auth_token', ''),
            'ak23_api_base'     => self::getSetting('ak23_api_base', 'https://ak23studiokits.com')
        ];
    }
}
