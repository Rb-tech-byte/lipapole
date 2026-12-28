<?php
/**
 * System Constants & Path Management
 */

// Physical Path to the project root
if (!defined('ROOT_PATH')) {
    define('ROOT_PATH', dirname(dirname(__DIR__)) . DIRECTORY_SEPARATOR);
}

// Base URL for web access (relative to domain root)
if (!defined('BASE_URL')) {
    if (php_sapi_name() === 'cli') {
        define('BASE_URL', '/');
    } else {
        $physical_path = str_replace('\\', '/', realpath($_SERVER['SCRIPT_FILENAME']));
        $project_root_physical = str_replace('\\', '/', realpath(ROOT_PATH));
        $web_path = $_SERVER['SCRIPT_NAME'];
        
        // Find the relative path of the script from the project root
        // Using substr since we know project_root_physical is a prefix of physical_path
        $relative_path = "";
        if (strpos(strtolower($physical_path), strtolower($project_root_physical)) === 0) {
            $relative_path = substr($physical_path, strlen($project_root_physical));
        }
        $relative_path = str_replace('\\', '/', ltrim($relative_path, '/\\'));
        
        // Remove the relative path from the end of the web path
        $base_url = $web_path;
        if (!empty($relative_path)) {
            $pos = strripos($web_path, $relative_path);
            if ($pos !== false) {
                $base_url = substr($web_path, 0, $pos);
            }
        }
        
        $base_url = '/' . ltrim($base_url, '/');
        if (substr($base_url, -1) !== '/') { $base_url .= '/'; }
        define('BASE_URL', $base_url);
    }
}

// Core paths
define('CORE_PATH', ROOT_PATH . 'core' . DIRECTORY_SEPARATOR);
define('MODULES_PATH', ROOT_PATH . 'modules' . DIRECTORY_SEPARATOR);
define('ASSETS_PATH', ROOT_PATH . 'assets' . DIRECTORY_SEPARATOR);
define('UPLOADS_PATH', ROOT_PATH . 'uploads' . DIRECTORY_SEPARATOR);

// Asset URLs
define('ASSET_URL', BASE_URL . 'assets/');
define('UPLOAD_URL', BASE_URL . 'uploads/');

// Security constants
define('SESSION_TIMEOUT', 1800); // 30 minutes
define('MAX_LOGIN_ATTEMPTS', 5);
define('LOGIN_LOCKOUT_TIME', 900); // 15 minutes

// Environment settings
define('DEBUG_MODE', false); // Set to false in production
define('SYSTEM_VERSION', '1.0.10'); // Increment to clear client cache
