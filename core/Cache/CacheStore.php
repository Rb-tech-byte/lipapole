<?php
/**
 * Global Cache System
 * Provides file-based and session-based caching for expensive operations.
 */

namespace Core\Cache;

class CacheStore {
    private static $instance = null;
    private $cacheDir;
    private $ttl = 3600; // 1 hour default

    private function __construct() {
        $this->cacheDir = dirname(dirname(__DIR__)) . '/core/storage/cache';
        if (!is_dir($this->cacheDir)) {
            mkdir($this->cacheDir, 0750, true);
        }
    }

    public static function getInstance() {
        if (self::$instance === null) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    /**
     * Get a cached value
     */
    public function get(string $key) {
        $file = $this->getFilePath($key);
        if (!file_exists($file)) return null;

        $raw = @file_get_contents($file);
        if ($raw === false || $raw === '') {
            return null;
        }
        $data = json_decode($raw, true);
        if (!is_array($data) || !array_key_exists('expires', $data) || !array_key_exists('value', $data)) {
            $this->forget($key);
            return null;
        }
        if (time() > (int)$data['expires']) {
            $this->forget($key);
            return null;
        }

        return $data['value'];
    }

    /**
     * Set a cached value
     */
    public function set(string $key, $value, ?int $ttl = null) {
        $ttl = $ttl ?? $this->ttl;
        $file = $this->getFilePath($key);
        $data = [
            'value' => $value,
            'expires' => time() + $ttl
        ];
        $encoded = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($encoded === false) {
            return false;
        }
        return file_put_contents($file, $encoded, LOCK_EX);
    }

    /**
     * Remove a cached value
     */
    public function forget(string $key) {
        $file = $this->getFilePath($key);
        if (file_exists($file)) {
            return unlink($file);
        }
        return false;
    }

    /**
     * Cache a callback result
     */
    public function remember(string $key, int $ttl, callable $callback) {
        $value = $this->get($key);
        if ($value !== null) return $value;

        $value = $callback();
        $this->set($key, $value, $ttl);
        return $value;
    }

    private function getFilePath(string $key) {
        return $this->cacheDir . '/' . md5($key) . '.cache';
    }
}
