<?php
namespace Core\Services;

/**
 * TranslationService handles text translation using Google Cloud Translation API.
 */
class TranslationService {
    private static $apiKey = null;

    /**
     * Initialize the service by fetching the API key from settings.
     */
    private static function init() {
        if (self::$apiKey === null) {
            self::$apiKey = getSetting('google_translate_api_key', '');
        }
    }

    /**
     * Translate text from one language to another.
     * 
     * @param string $text The text to translate.
     * @param string $targetLanguage The target language code (e.g., 'sw', 'fr', 'es').
     * @param string|null $sourceLanguage Optional source language code.
     * @return string|null The translated text or null on failure.
     */
    public static function translate($text, $targetLanguage, $sourceLanguage = null) {
        self::init();

        if (empty(self::$apiKey)) {
            return $text; // Return original if no API key
        }

        if (empty($text)) {
            return "";
        }

        $url = "https://translation.googleapis.com/language/translate/v2?key=" . self::$apiKey;
        
        $data = [
            'q' => $text,
            'target' => $targetLanguage
        ];

        if ($sourceLanguage) {
            $data['source'] = $sourceLanguage;
        }

        $options = [
            'http' => [
                'header'  => "Content-type: application/x-www-form-urlencoded\r\n",
                'method'  => 'POST',
                'content' => http_build_query($data),
                'timeout' => 5,
                'ignore_errors' => true
            ]
        ];

        $context  = stream_context_create($options);
        $response = @file_get_contents($url, false, $context);

        if ($response === false) {
            return $text;
        }

        $result = json_decode($response, true);

        if (isset($result['data']['translations'][0]['translatedText'])) {
            return html_entity_decode($result['data']['translations'][0]['translatedText'], ENT_QUOTES, 'UTF-8');
        }

        return $text;
    }

    /**
     * Detect the language of a given text.
     * 
     * @param string $text
     * @return string|null Language code or null.
     */
    public static function detectLanguage($text) {
        self::init();

        if (empty(self::$apiKey) || empty($text)) {
            return null;
        }

        $url = "https://translation.googleapis.com/language/translate/v2/detect?key=" . self::$apiKey;
        
        $data = ['q' => $text];

        $options = [
            'http' => [
                'header'  => "Content-type: application/x-www-form-urlencoded\r\n",
                'method'  => 'POST',
                'content' => http_build_query($data),
                'timeout' => 5,
                'ignore_errors' => true
            ]
        ];

        $context  = stream_context_create($options);
        $response = @file_get_contents($url, false, $context);

        if ($response === false) {
            return null;
        }

        $result = json_decode($response, true);

        if (isset($result['data']['detections'][0][0]['language'])) {
            return $result['data']['detections'][0][0]['language'];
        }

        return null;
    }

    /**
     * Translate specific fields in an object.
     * 
     * @param array $object The object (array) containing fields.
     * @param array $fields List of field names to translate.
     * @param string $targetLanguage Target language code.
     * @return array The updated object.
     */
    public static function translateObject($object, $fields, $targetLanguage) {
        if ($targetLanguage === 'en') return $object; // Skip if target is English (default)
        
        foreach ($fields as $field) {
            if (isset($object[$field]) && !empty($object[$field])) {
                $object[$field] = self::translate($object[$field], $targetLanguage);
            }
        }
        return $object;
    }
}
