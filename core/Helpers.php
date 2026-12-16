<?php
/**
 * Global Helper Functions
 */

if (!function_exists('getCurrency')) {
    function getCurrency() {
        return \Core\Services\SettingService::getCurrency();
    }
}

if (!function_exists('formatMoney')) {
    function formatMoney($amount) {
        return number_format((float)$amount, 0) . ' ' . getCurrency();
    }
}
