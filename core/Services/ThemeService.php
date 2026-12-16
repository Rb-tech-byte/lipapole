<?php
namespace Core\Services;

/**
 * ThemeService handles user-specific UI theme preferences.
 */
class ThemeService {
    /**
     * Retrieve theme preferences for a specific user.
     */
    public static function getUserTheme($user_id) {
        $defaults = [
            'theme_primary' => '#111111',
            'theme_secondary' => '#FF9F1A',
            'theme_accent' => '#FF7A00',
            'theme_mode' => 'light'
        ];

        try {
            $conn = getDBConnection();
            $stmt = @$conn->prepare("SELECT theme_primary, theme_secondary, theme_accent, theme_mode FROM users WHERE user_id = ?");
            if (!$stmt) return $defaults;
            
            $stmt->bind_param("i", $user_id);
            $stmt->execute();
            $result = $stmt->get_result();

            if ($result->num_rows > 0) {
                $row = $result->fetch_assoc();
                $stmt->close();
                return [
                    'theme_primary' => $row['theme_primary'] ?? $defaults['theme_primary'],
                    'theme_secondary' => $row['theme_secondary'] ?? $defaults['theme_secondary'],
                    'theme_accent' => $row['theme_accent'] ?? $defaults['theme_accent'],
                    'theme_mode' => $row['theme_mode'] ?? $defaults['theme_mode']
                ];
            }

            $stmt->close();
            return $defaults;
        } catch (\Exception $e) {
            error_log("Get user theme error: " . $e->getMessage());
            return $defaults;
        }
    }

    private static function sanitizeHex($color, string $fallback): string {
        $c = trim((string)$color);
        return preg_match('/^#[0-9a-fA-F]{3,6}$/', $c) ? $c : $fallback;
    }

    /**
     * Update theme preferences for a specific user.
     */
    public static function setUserTheme($user_id, $theme_primary, $theme_secondary, $theme_accent, $theme_mode) {
        try {
            $theme_primary   = self::sanitizeHex($theme_primary, '#111111');
            $theme_secondary = self::sanitizeHex($theme_secondary, '#FF9F1A');
            $theme_accent    = self::sanitizeHex($theme_accent, '#FF7A00');
            $theme_mode      = in_array($theme_mode, ['light', 'dark'], true) ? $theme_mode : 'light';

            $conn = getDBConnection();
            $stmt = @$conn->prepare("UPDATE users SET theme_primary = ?, theme_secondary = ?, theme_accent = ?, theme_mode = ? WHERE user_id = ?");
            if (!$stmt) return false;
            
            $uid = (int)$user_id;
            $stmt->bind_param("ssssi", $theme_primary, $theme_secondary, $theme_accent, $theme_mode, $uid);
            $result = $stmt->execute();
            $stmt->close();
            if ($result) {
                \Core\Cache\CacheStore::getInstance()->forget("user_theme_css_$uid");
            }
            return $result;
        } catch (\Throwable $e) {
            error_log("Set user theme error: " . $e->getMessage());
            return false;
        }
    }

    /**
     * Generate CSS variables block based on user theme.
     */
    public static function generateUserThemeCSS($user_id) {
        $uid = (int)$user_id;
        $cacheKey = "user_theme_css_$uid";
        $cached = \Core\Cache\CacheStore::getInstance()->get($cacheKey);
        if ($cached !== null) return $cached;

        $theme = self::getUserTheme($uid);
        $primary   = self::sanitizeHex($theme['theme_primary'] ?? '', '#111111');
        $secondary = self::sanitizeHex($theme['theme_secondary'] ?? '', '#FF9F1A');
        $accent    = self::sanitizeHex($theme['theme_accent'] ?? '', '#FF7A00');
        
        $css = "<style id='user-theme-css'>\n";
        $css .= ":root {\n";
        $css .= "    --navy-primary: {$primary};\n";
        $css .= "    --navy-light: {$secondary};\n";
        $css .= "    --navy-accent: {$accent};\n";
        $css .= "    --navy-dark: {$primary};\n";
        $css .= "    --navy-hover: {$secondary};\n";
        $css .= "}\n";
        $css .= "</style>\n";

        \Core\Cache\CacheStore::getInstance()->set($cacheKey, $css, 86400); // 24 hours
        return $css;
    }
}
