<?php
/**
 * Email Service
 */

namespace Core;

class EmailService {
    /**
     * Send an email using SMTP
     */
    public static function send($to, $subject, $body) {
        return \Core\Services\EmailService::sendEmail($to, $subject, $body);
    }
}
