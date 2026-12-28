<?php
/**
 * Developed by Renatus Bernard
 * Website: https://wolinet.com
 */
require_once '../../core/config.php';

use Core\Middleware\AuthMiddleware;

AuthMiddleware::requireAuth();


$username = $_SESSION['username'];
$role = isset($_SESSION['role']) ? $_SESSION['role'] : 'user';
$user_id = $_SESSION['user_id'];
$full_name = isset($_SESSION['full_name']) ? $_SESSION['full_name'] : $username;
$current_page = 'about';

$branding = getSiteBranding();
$logoSrc = preg_match('#^(https?://|/)#i', (string)$branding['site_logo']) ? $branding['site_logo'] : BASE_URL . ltrim((string)$branding['site_logo'], '/');
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0, user-scalable=no">
    <meta name="apple-mobile-web-app-capable" content="yes">
    <meta name="mobile-web-app-capable" content="yes">
    <meta name="csrf-token" content="<?php echo htmlspecialchars(generateCSRFToken(), ENT_QUOTES, 'UTF-8'); ?>">
    <title>About - <?php echo htmlspecialchars($branding['site_name']); ?></title>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css">
    <link rel="stylesheet" href="<?php echo BASE_URL; ?>assets/css/main.css?v=7.0">
    <script src="<?php echo BASE_URL; ?>assets/vendor/sweetalert2/sweetalert2.all.min.js"></script>
</head>
<body class="initially-hidden">
    <?php include '../system/mobile-menu.php'; ?>

    <div class="app-container">
        <?php include '../system/sidebar.php'; ?>

        <div class="main-content">
            <div class="breadcrumb">
                <a href="../dashboard/"><i class="fas fa-home"></i> Dashboard</a>
                <span class="breadcrumb-sep">/</span>
                About App
            </div>

            <div class="header">
                <h1><i class="fas fa-info-circle"></i> About App</h1>
                <?php include '../system/notifications_bell.php'; ?>
            </div>

            <div class="about-section">
                <div class="about-header">
                    <div class="about-logo">
                        <img src="<?php echo htmlspecialchars($logoSrc, ENT_QUOTES, 'UTF-8'); ?>" alt="App Logo">
                    </div>
                    <div class="about-title">
                        <h1><?php echo htmlspecialchars($branding['site_name']); ?></h1>
                        <p class="about-dev">Developed by <strong>Renatus Bernard</strong> (wolinet.com)</p>
                    </div>
                </div>

                <div class="about-grid">
                    <!-- 1. The Vision -->
                <div class="about-card">
                    <h2><i class="fas fa-eye"></i> 1. The Vision</h2>
                    <p><strong>LIPAPOLE</strong> is a premium financial ecosystem designed for professional creators and studio owners. It is built on a "Pay-As-You-Grow" philosophy, bridging the gap between high-end gear ambition and financial accessibility through structured acquisition and community empowerment.</p>
                </div>

                <!-- 2. Core Business Pillars -->
                <div class="about-card">
                    <h2><i class="fas fa-monument"></i> 2. Core Business Pillars</h2>
                    
                    <div class="pillar-item mb-24">
                        <h3>A. Lipapole Gear Leasing (Installments)</h3>
                        <p>The primary vehicle for asset ownership. Instead of massive upfront costs, creators use the LIPAPOLE engine to acquire gear gradually.</p>
                        <ul class="about-features mt-12">
                            <li><i class="fas fa-check"></i> <strong>Structured Ownership:</strong> Users obtain industry-standard equipment (e.g., Neumann, Universal Audio, Focal).</li>
                            <li><i class="fas fa-check"></i> <strong>Dynamic Liability Tracking:</strong> Payments are managed as "Transmissions," providing real-time transparency of remaining balances.</li>
                            <li><i class="fas fa-check"></i> <strong>The Goal:</strong> A seamless transition from temporary leasing to 100% equipment equity.</li>
                        </ul>
                    </div>

                    <div class="pillar-item">
                        <h3>B. LIPAPOLE Command (Admin Governance)</h3>
                        <p>The oversight layer that maintains system integrity and trust.</p>
                        <ul class="about-features mt-12">
                            <li><i class="fas fa-chart-line"></i> <strong>Real-Time Analytics:</strong> Monitoring of active installment health, payments, and user growth.</li>
                            <li><i class="fas fa-check-shield"></i> <strong>Asset Moderation:</strong> Careful management of the professional gear inventory and member verification.</li>
                            <li><i class="fas fa-lock"></i> <strong>System Security:</strong> Multi-layer encryption and secure identity management across the entire platform.</li>
                        </ul>
                    </div>
                </div>

                <!-- 3. The Business Flow -->
                <div class="about-card">
                    <h2><i class="fas fa-project-diagram"></i> 3. The Business Flow</h2>
                    <ul class="about-features">
                        <li><i class="fas fa-fingerprint"></i> <strong>Identity Entry:</strong> Creators join the LIPAPOLE system via secure phone or social authentication.</li>
                        <li><i class="fas fa-box-open"></i> <strong>Inventory Selection:</strong> Users choose from a curated database of elite audio and studio equipment.</li>
                        <li><i class="fas fa-play-circle"></i> <strong>Financial Initiation:</strong> Start a Lipapole Leasing Plan for structured acquisition.</li>
                        <li><i class="fas fa-sync"></i> <strong>Operational Phase:</strong> Regular installment payments are logged in a transparent digital ledger.</li>
                        <li><i class="fas fa-award"></i> <strong>Ownership Settlement:</strong> Once the ledger reaches zero, the equipment ownership is fully transferred to the creator.</li>
                    </ul>
                </div>

                <!-- 4. Value Proposition -->
                <div class="about-card">
                    <h2><i class="fas fa-gem"></i> 4. Value Proposition</h2>
                    <p><strong>LIPAPOLE removes the "capital wall" for creators.</strong> By providing structured installment leasing, we offer a clear path to professional studio excellence in the industry.</p>
                </div>

                <!-- User Roles & Permissions -->
                <div class="about-card">
                    <h2><i class="fas fa-users-cog"></i> User Roles & Permissions</h2>
                    <p class="mb-24">The system uses Role-Based Access Control (RBAC) across Admin, Staff, and Customer roles. Admins have full platform governance, Staff handle assigned operational workflows, and Customers manage their own equipment plans and payments.</p>
                    <div class="about-table-wrapper">
                        <table class="about-roles-table">
                            <thead>
                                <tr>
                                    <th>Feature / Action</th>
                                    <th><span class="role-badge role-admin">Admin</span></th>
                                    <th><span class="role-badge role-emp">Staff</span></th>
                                    <th><span class="role-badge role-emp">Customer</span></th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr>
                                    <td>Dashboard & Analytics</td>
                                    <td><i class="fas fa-check-circle text-success"></i> Full</td>
                                    <td><i class="fas fa-check-circle text-success"></i> Operational</td>
                                    <td><i class="fas fa-check-circle text-success"></i> Own Data</td>
                                </tr>
                                <tr>
                                    <td>Installment Plans & Payments</td>
                                    <td><i class="fas fa-check-circle text-success"></i> All</td>
                                    <td><i class="fas fa-check-circle text-success"></i> By Permission</td>
                                    <td><i class="fas fa-check-circle text-success"></i> Own Only</td>
                                </tr>
                                <tr>
                                    <td>Equipment Catalog</td>
                                    <td><i class="fas fa-check-circle text-success"></i> Manage</td>
                                    <td><i class="fas fa-check-circle text-success"></i> View / Manage</td>
                                    <td><i class="fas fa-check-circle text-success"></i> Browse</td>
                                </tr>
                                <tr>
                                    <td>Reports & Calendar</td>
                                    <td><i class="fas fa-check-circle text-success"></i> Full</td>
                                    <td><i class="fas fa-check-circle text-success"></i> By Permission</td>
                                    <td><i class="fas fa-check-circle text-success"></i> Own Schedule</td>
                                </tr>
                                <tr>
                                    <td>AI Studio Assistant</td>
                                    <td><i class="fas fa-check-circle text-success"></i> Yes</td>
                                    <td><i class="fas fa-check-circle text-success"></i> Yes</td>
                                    <td><i class="fas fa-check-circle text-success"></i> Own Data</td>
                                </tr>
                                <tr>
                                    <td>Users, Staff & RBAC</td>
                                    <td><i class="fas fa-check-circle text-success"></i> Full</td>
                                    <td><i class="fas fa-times-circle text-danger"></i> Restricted</td>
                                    <td><i class="fas fa-times-circle text-danger"></i> No</td>
                                </tr>
                                <tr>
                                    <td>System Settings, Sessions & Backup</td>
                                    <td><i class="fas fa-check-circle text-success"></i> Full</td>
                                    <td><i class="fas fa-times-circle text-danger"></i> No</td>
                                    <td><i class="fas fa-times-circle text-danger"></i> No</td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </div>

                <!-- About Developer -->
                <div class="about-card about-developer">
                    <h2><i class="fas fa-code"></i> About the Developer</h2>
                    <div class="developer-info">
                        <img src="https://wolinet.com/logo.png" alt="Renatus Bernard" class="developer-avatar">
                        <div class="developer-details">
                            <h3>Renatus Bernard</h3>
                            <p class="developer-brand">wolinet.com</p>
                            <p>I build custom web apps, dashboards, PHP/MySQL solutions, and automation tools. If you need something built for your business or project, feel free to reach out!</p>
                            <div class="developer-links">
                                <a href="https://wolinet.com" target="_blank" class="dev-link website"><i class="fas fa-globe"></i> Visit Website</a>
                            </div>
                        </div>
                    </div>
                </div>

                <div class="about-footer">
                    <p>Made with <i class="fas fa-heart text-danger"></i> by wolinet.com</p>
                    <p class="about-version">Version <?php echo htmlspecialchars(defined('SYSTEM_VERSION') ? SYSTEM_VERSION : '2.0.0', ENT_QUOTES, 'UTF-8'); ?></p>
                </div>
            </div>
        </div>
    </div>

    <script src="https://code.jquery.com/jquery-3.7.1.min.js"></script>
    <script>
    $(document).ready(function() {
        document.body.classList.remove('initially-hidden');
    });
    </script>
</body>
</html>
