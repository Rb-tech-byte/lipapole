<?php
/**
 * HTTP Response Utilities
 * Standardized JSON and redirect responses for API and web routes.
 */

namespace Core\Http;

class Response {

    /**
     * Send a JSON response and exit with optional browser caching.
     */
    public static function json(array $data, int $httpCode = 200, int $ttl = 0): void {
        http_response_code($httpCode);
        header('Content-Type: application/json; charset=utf-8');
        
        if ($ttl > 0) {
            header("Cache-Control: public, max-age=$ttl");
            header("Expires: " . gmdate('D, d M Y H:i:s', time() + $ttl) . " GMT");
        } else {
            header("Cache-Control: no-store, no-cache, must-revalidate, max-age=0");
            header("Pragma: no-cache");
        }

        $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($json === false) {
            http_response_code(500);
            $json = '{"success":false,"message":"Failed to encode JSON response"}';
        }
        echo $json;
        exit;
    }

    /**
     * Standardized success JSON response.
     */
    public static function success($data = null, string $message = 'OK'): void {
        self::json([
            'success' => true,
            'message' => $message,
            'data'    => $data,
        ]);
    }

    /**
     * Standardized error JSON response.
     */
    public static function error(string $message = 'Error', int $httpCode = 400, $details = null): void {
        self::json([
            'success' => false,
            'message' => $message,
            'details' => $details,
        ], $httpCode);
    }

    /**
     * Unauthorized JSON response (401).
     */
    public static function unauthorized(string $message = 'Unauthorized'): void {
        self::error($message, 401);
    }

    /**
     * Forbidden JSON response (403).
     */
    public static function forbidden(string $message = 'Permission denied'): void {
        self::error($message, 403);
    }

    /**
     * Not Found JSON response (404).
     */
    public static function notFound(string $message = 'Not found'): void {
        self::error($message, 404);
    }

    /**
     * Redirect and exit.
     */
    public static function redirect(string $url): void {
        $cleanUrl = str_replace(["\r", "\n"], '', $url);
        header("Location: $cleanUrl");
        exit;
    }

    /**
     * Redirect with an error flash (stored in session).
     */
    public static function redirectWithError(string $url, string $message): void {
        $_SESSION['_flash_error'] = $message;
        self::redirect($url);
    }

    /**
     * Redirect with a success flash.
     */
    public static function redirectWithSuccess(string $url, string $message): void {
        $_SESSION['_flash_success'] = $message;
        self::redirect($url);
    }

    /**
     * Render a flash message if present, then clear it.
     */
    public static function renderFlash(): string {
        $html = '';
        if (!empty($_SESSION['_flash_error'])) {
            $msg = htmlspecialchars($_SESSION['_flash_error'], ENT_QUOTES, 'UTF-8');
            $html .= "<div class='alert alert-danger'>$msg</div>";
            unset($_SESSION['_flash_error']);
        }
        if (!empty($_SESSION['_flash_success'])) {
            $msg = htmlspecialchars($_SESSION['_flash_success'], ENT_QUOTES, 'UTF-8');
            $html .= "<div class='alert alert-success'>$msg</div>";
            unset($_SESSION['_flash_success']);
        }
        return $html;
    }
}
