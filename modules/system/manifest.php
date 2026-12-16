<?php
/**
 * Developed by Renatus Bernard
 * PWA Manifest — dynamic branding
 */
require_once '../../core/config.php';
$branding = getSiteBranding();
$name = $branding['site_name'];
$logo = $branding['site_logo'] ?? '';
if ($logo !== '' && !preg_match('#^(https?:)?//#i', $logo) && strpos($logo, BASE_URL) !== 0) {
    $logo = BASE_URL . ltrim($logo, '/');
}

header('Content-Type: application/manifest+json');
echo json_encode([
    'id' => 'lipa_pole_erp',
    'name' => $name,
    'short_name' => mb_substr($name, 0, 12),
    'description' => 'Lipa Pole — Premium Installment & Equipment Financing ERP System',
    'start_url' => BASE_URL . 'modules/dashboard/index.php',
    'scope' => BASE_URL,
    'display' => 'standalone',
    'display_override' => ['standalone', 'fullscreen', 'minimal-ui'],
    'orientation' => 'any',
    'background_color' => '#111111',
    'theme_color' => '#FC5B00',
    'categories' => ['business', 'finance', 'productivity'],
    'prefer_related_applications' => false,
    'icons' => [
        ['src' => $logo, 'sizes' => '72x72', 'type' => 'image/png'],
        ['src' => $logo, 'sizes' => '96x96', 'type' => 'image/png'],
        ['src' => $logo, 'sizes' => '128x128', 'type' => 'image/png'],
        ['src' => $logo, 'sizes' => '144x144', 'type' => 'image/png'],
        ['src' => $logo, 'sizes' => '152x152', 'type' => 'image/png'],
        ['src' => $logo, 'sizes' => '160x160', 'type' => 'image/png'],
        ['src' => $logo, 'sizes' => '192x192', 'type' => 'image/png', 'purpose' => 'any maskable'],
        ['src' => $logo, 'sizes' => '384x384', 'type' => 'image/png'],
        ['src' => $logo, 'sizes' => '512x512', 'type' => 'image/png', 'purpose' => 'any maskable']
    ],
    'shortcuts' => [
        [
            'name' => 'ERP Dashboard',
            'short_name' => 'Dashboard',
            'url' => BASE_URL . 'modules/dashboard/index.php',
            'icons' => [['src' => $logo, 'sizes' => '192x192', 'type' => 'image/png']]
        ],
        [
            'name' => 'Manage Installments',
            'short_name' => 'Installments',
            'url' => BASE_URL . 'modules/installments/index.php',
            'icons' => [['src' => $logo, 'sizes' => '192x192', 'type' => 'image/png']]
        ]
    ]
], JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
