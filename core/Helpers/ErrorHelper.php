<?php
/**
 * Error Helper
 * Standardizes error handling and message sanitization across the platform.
 */

namespace Core\Helpers;

class ErrorHelper {
    
    /**
     * Parse raw database error or exception messages and return a stakeholder-friendly message
     * 
     * @param string $rawError
     * @param string $fallbackMessage
     * @return string
     */
    public static function getFriendlyDatabaseError($rawError, $fallbackMessage = 'An internal server error occurred. Please try again later.') {
        $rawError = strtolower((string)$rawError);
        
        if (strpos($rawError, 'data too long') !== false) {
            return 'The information entered is too long. Please shorten it and try again.';
        }
        
        if (strpos($rawError, 'duplicate entry') !== false) {
            return 'A record with this information already exists.';
        }
        
        if (strpos($rawError, 'cannot add or update a child row') !== false || strpos($rawError, 'foreign key constraint') !== false) {
            return 'This action failed because a related record could not be found.';
        }
        
        if (strpos($rawError, 'out of range') !== false) {
            return 'A number entered is too large or too small. Please verify your amounts.';
        }
        
        return $fallbackMessage;
    }

    /**
     * Logs the raw error securely to the backend and returns a JSON response array
     * 
     * @param mixed $error (Exception object or string)
     * @param string $context Log context description
     * @param string $fallbackMessage Fallback friendly message
     * @return array Array suitable for json_encode
     */
    public static function logAndRespond($error, $context = 'System Error', $fallbackMessage = 'An unexpected error occurred. Please try again later.') {
        $rawMsg = $error instanceof \Throwable ? $error->getMessage() : (string)$error;
        
        // Log to backend
        error_log("[{$context}] " . $rawMsg);
        
        // Return friendly message
        return [
            'success' => false,
            'message' => self::getFriendlyDatabaseError($rawMsg, $fallbackMessage)
        ];
    }
}
