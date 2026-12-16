<?php
/**
 * Ak23ApiService - Handles product and bundle synchronization from the gear catalog.
 * Developed by Renatus Bernard (wolinet.com)
 *
 * IMPORTANT: The remote domain may be parked, behind bot-protection, or temporarily
 * unavailable. All responses are validated to be actual JSON before processing.
 */

class Ak23ApiService {
    private $apiBase;
    private $timeout;

    public function __construct() {
        require_once __DIR__ . '/config.php';
        $setting        = getSetting('ak23_api_base', '');
        $this->apiBase  = !empty($setting) ? rtrim($setting, '/') : 'https://www.ak23studiokits.com';
        $this->timeout  = 20; // seconds
    }

    /**
     * Performs a GET request. Returns ['success'=>bool, 'data'=>array, 'message'=>string].
     * Validates that the response is actual JSON (guards against parking pages, Cloudflare
     * challenges, and bot-protection HTML responses).
     */
    public function get(string $endpoint): array {
        $url = $this->apiBase . '/' . ltrim($endpoint, '/');

        // Try both www and non-www variants
        $candidates = [$url];
        if (str_contains($url, '://www.')) {
            $candidates[] = str_replace('://www.', '://', $url);
        } else {
            $parsed = parse_url($url);
            $wwwUrl = ($parsed['scheme'] ?? 'https') . '://www.' . ($parsed['host'] ?? '') . ($parsed['path'] ?? '') . (isset($parsed['query']) ? '?' . $parsed['query'] : '');
            $candidates[] = $wwwUrl;
        }

        $lastError = 'No candidates to try';

        foreach ($candidates as $tryUrl) {
            $result = $this->curlGet($tryUrl);

            if (!$result['ok']) {
                $lastError = $result['error'];
                continue;
            }

            // Strict JSON validation — reject HTML parking/challenge pages
            $body = trim($result['body']);
            if (empty($body)) {
                $lastError = "Empty response from $tryUrl";
                continue;
            }
            if ($body[0] !== '{' && $body[0] !== '[') {
                $lastError = "Response is not JSON (got " . strtoupper(substr(strip_tags($body), 0, 60)) . "...) from $tryUrl";
                continue;
            }

            $data = json_decode($body, true);
            if (json_last_error() !== JSON_ERROR_NONE) {
                $lastError = "JSON parse error: " . json_last_error_msg() . " from $tryUrl";
                continue;
            }

            return ['success' => true, 'data' => $data, 'url' => $tryUrl];
        }

        return ['success' => false, 'message' => $lastError];
    }

    /**
     * Perform the raw cURL GET. Returns ['ok'=>bool, 'body'=>string, 'http'=>int, 'error'=>string].
     */
    private function curlGet(string $url, bool $retry = true): array {
        $opts = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS      => 3,
            CURLOPT_TIMEOUT        => $this->timeout,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_SSLVERSION     => CURL_SSLVERSION_TLSv1_2,
            CURLOPT_HTTP_VERSION   => CURL_HTTP_VERSION_1_1,
            CURLOPT_USERAGENT      => 'LipaPole-StudioPay/2.0 (+https://wolinet.com)',
            CURLOPT_HTTPHEADER     => [
                'Accept: application/json',
                'Content-Type: application/json',
                'Cache-Control: no-cache',
            ],
        ];

        $ch = curl_init($url);
        curl_setopt_array($ch, $opts);
        $body = curl_exec($ch);
        $http = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err  = curl_error($ch);
        curl_close($ch);

        // Retry with auto SSL negotiation on SSL_ERROR_SYSCALL (keep peer verification on in production)
        if (($body === false || $http === 0) && $retry && str_contains($err, 'SSL')) {
            $opts[CURLOPT_SSLVERSION] = CURL_SSLVERSION_DEFAULT;
            if (defined('DEBUG_MODE') && DEBUG_MODE) {
                $opts[CURLOPT_SSL_VERIFYPEER] = false;
                $opts[CURLOPT_SSL_VERIFYHOST] = 0;
            }
            $ch = curl_init($url);
            curl_setopt_array($ch, $opts);
            $body = curl_exec($ch);
            $http = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $err  = curl_error($ch);
            curl_close($ch);
        }

        if ($body === false || $http === 0) {
            return ['ok' => false, 'body' => '', 'http' => $http, 'error' => "HTTP Code: $http" . ($err ? " | cURL: $err" : '')];
        }
        if ($http < 200 || $http >= 400) {
            return ['ok' => false, 'body' => $body, 'http' => $http, 'error' => "HTTP $http from $url"];
        }

        return ['ok' => true, 'body' => $body, 'http' => $http, 'error' => ''];
    }

    /** Syncs products from the catalog API. */
    public function syncProducts(): array {
        return $this->get('api/products/?limit=1000');
    }

    /** Syncs bundles from the catalog API. */
    public function syncBundles(): array {
        return $this->get('api/bundles/?limit=1000');
    }

    /**
     * Connectivity check — returns true if the API is reachable and returning JSON.
     */
    public function isReachable(): array {
        $r = $this->get('api/products/?limit=1');
        return [
            'reachable' => $r['success'],
            'message'   => $r['success']
                ? 'API is reachable at ' . ($r['url'] ?? $this->apiBase)
                : ($r['message'] ?? 'Unreachable'),
        ];
    }
}
