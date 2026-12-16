<?php
/**
 * Simple PSR-4 Autoloader for the Lipa Modular ERP
 * Optimized for cross-platform (Windows/Linux) and case-sensitive environments.
 * Handles shared hosting where top-level dirs are lowercase but subdirs keep case.
 */

spl_autoload_register(function ($class) {
    static $mappings = [
        'Core' => 'core',
        'Modules' => 'modules'
    ];

    $base_dir = dirname(__DIR__) . DIRECTORY_SEPARATOR;
    $parts = explode('\\', $class);
    
    if (isset($mappings[$parts[0]])) {
        $parts[0] = $mappings[$parts[0]];
    }

    $file = $base_dir . implode(DIRECTORY_SEPARATOR, $parts) . '.php';
    
    if (file_exists($file)) {
        require_once $file;
        return true;
    }
    
    // Fallback for deeply nested lowercase modules
    if ($parts[0] === 'modules' && count($parts) > 1) {
        $parts[1] = strtolower($parts[1]);
        $fallback = $base_dir . implode(DIRECTORY_SEPARATOR, $parts) . '.php';
        if (file_exists($fallback)) {
            require_once $fallback;
            return true;
        }
    }

    return false;
});

