<?php
/**
 * Reusable Statistics Cards Component
 * 
 * Usage:
 *   include 'components/stats_cards.php';
 *   renderStatCards($stats);
 * 
 * Where $stats is an array with keys:
 *   - total_plans, active_plans, pending_plans, completed_plans
 *   - total_paid, outstanding
 *   - payment_count
 * 
 * Or for admin:
 *   - total_users, total_customers, total_staff
 *   - total_plans, active_plans, pending_plans
 *   - total_payments, total_revenue, today_revenue
 *   - pending_payments, pending_verifications
 */

/**
 * Render a single statistic card
 */
function renderStatCard(string $icon, string $value, string $label, string $color = 'primary', ?string $trend = null, string $trendClass = ''): void {
    $colorClass = match($color) {
        'success' => 'success',
        'warning' => 'warning',
        'danger' => 'danger',
        'info' => 'info',
        'purple' => 'purple',
        default => 'primary'
    };
    ?>
    <div class="stat-card">
        <div class="stat-header">
            <div class="stat-icon <?= htmlspecialchars($colorClass, ENT_QUOTES, 'UTF-8') ?>">
                <i class="fas <?= htmlspecialchars($icon, ENT_QUOTES, 'UTF-8') ?>"></i>
            </div>
            <?php if ($trend): ?>
            <span class="stat-trend <?= htmlspecialchars($trendClass, ENT_QUOTES, 'UTF-8') ?>"><?= $trend ?></span>
            <?php endif; ?>
        </div>
        <div class="stat-value"><?= htmlspecialchars($value, ENT_QUOTES, 'UTF-8') ?></div>
        <div class="stat-label"><?= htmlspecialchars($label, ENT_QUOTES, 'UTF-8') ?></div>
    </div>
    <?php
}

/**
 * Render user/customer dashboard stat cards
 */
function renderUserStatCards(array $stats): void {
    ?>
    <div class="stats-grid">
        <?php
        renderStatCard('fa-file-invoice-dollar', number_format($stats['total_plans'] ?? 0), 'Total Plans', 'primary');
        renderStatCard('fa-check-circle', number_format($stats['active_plans'] ?? 0), 'Active Plans', 'success');
        renderStatCard('fa-money-bill-wave', number_format($stats['total_paid'] ?? 0, 0), 'Total Paid (Tsh)', 'info');
        
        $outstanding = $stats['outstanding'] ?? 0;
        renderStatCard(
            'fa-wallet', 
            number_format($outstanding, 0), 
            'Outstanding (Tsh)', 
            $outstanding > 0 ? 'danger' : 'success'
        );
        ?>
    </div>
    <?php
}

/**
 * Render admin/staff dashboard stat cards
 */
function renderAdminStatCards(array $stats): void {
    ?>
    <div class="stats-grid">
        <?php
        $userTrend = ($stats['total_users'] ?? 0) > 0 
            ? '<i class="fas fa-arrow-up"></i> Active' 
            : null;
        renderStatCard(
            'fa-users', 
            number_format($stats['total_users'] ?? 0), 
            'Total Users (' . number_format($stats['total_customers'] ?? 0) . ' customers)', 
            'primary',
            $userTrend,
            'up'
        );
        
        renderStatCard(
            'fa-file-invoice-dollar', 
            number_format($stats['active_plans'] ?? 0), 
            'Active Plans (' . number_format($stats['total_plans'] ?? 0) . ' total)', 
            'success'
        );
        
        renderStatCard(
            'fa-money-bill-wave', 
            number_format($stats['total_revenue'] ?? 0, 0), 
            'Total Revenue (Tsh)', 
            'info'
        );
        
        $todayTrend = ($stats['today_revenue'] ?? 0) > 0 
            ? '<i class="fas fa-arrow-up"></i> Today' 
            : null;
        renderStatCard(
            'fa-calendar-day', 
            number_format($stats['today_revenue'] ?? 0, 0), 
            "Today's Revenue (Tsh)", 
            'success',
            $todayTrend,
            'up'
        );
        
        $pendingTrend = ($stats['pending_payments'] ?? 0) > 0 
            ? number_format($stats['pending_payments']) . ' pending' 
            : null;
        renderStatCard(
            'fa-clock', 
            number_format($stats['completed_payments'] ?? 0), 
            'Completed Payments', 
            'warning',
            $pendingTrend,
            'down'
        );
        ?>
    </div>
    <?php
}

/**
 * Render a quick action button
 */
function renderQuickAction(string $url, string $icon, string $label): void {
    ?>
    <a href="<?= htmlspecialchars($url, ENT_QUOTES, 'UTF-8') ?>" class="quick-action-btn">
        <i class="fas <?= htmlspecialchars($icon, ENT_QUOTES, 'UTF-8') ?>"></i>
        <span><?= htmlspecialchars($label, ENT_QUOTES, 'UTF-8') ?></span>
    </a>
    <?php
}

/**
 * Render section header with view all link
 */
function renderSectionHeader(string $icon, string $title, string $viewAllUrl): void {
    ?>
    <div class="section-header">
        <h2 class="section-title">
            <i class="fas <?= htmlspecialchars($icon, ENT_QUOTES, 'UTF-8') ?>"></i> <?= htmlspecialchars($title, ENT_QUOTES, 'UTF-8') ?>
        </h2>
        <a href="<?= htmlspecialchars($viewAllUrl, ENT_QUOTES, 'UTF-8') ?>" class="view-all-link">
            View All <i class="fas fa-arrow-right"></i>
        </a>
    </div>
    <?php
}

/**
 * Render empty state
 */
function renderEmptyState(string $icon, string $title, string $message): void {
    ?>
    <div class="empty-state">
        <i class="fas <?= htmlspecialchars($icon, ENT_QUOTES, 'UTF-8') ?>"></i>
        <h4><?= htmlspecialchars($title, ENT_QUOTES, 'UTF-8') ?></h4>
        <p><?= htmlspecialchars($message, ENT_QUOTES, 'UTF-8') ?></p>
    </div>
    <?php
}

/**
 * Render status badge
 */
function renderStatusBadge(string $status, string $type = 'plan'): void {
    $s = strtolower($status);
    $statusClass = match($type) {
        'plan' => match($s) {
            'active' => 'badge-success',
            'completed' => 'badge-info',
            'pending', 'near_expiry' => 'badge-warning',
            'canceled', 'cancelled', 'expired' => 'badge-danger',
            default => 'badge-default'
        },
        'payment' => match($s) {
            'paid' => 'badge-success',
            'pending', 'awaiting_verification' => 'badge-warning',
            'failed' => 'badge-danger',
            'refunded' => 'badge-default',
            default => 'badge-default'
        },
        'role' => match($s) {
            'admin' => 'badge-danger',
            'staff' => 'badge-warning',
            'customer' => 'badge-info',
            default => 'badge-default'
        },
        default => 'badge-default'
    };
    
    $displayStatus = str_replace('_', ' ', $s);
    ?>
    <span class="badge <?= htmlspecialchars($statusClass, ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars(ucfirst($displayStatus), ENT_QUOTES, 'UTF-8') ?></span>
    <?php
}

/**
 * Render progress bar
 */
function renderProgressBar(float $current, float $total, string $label = ''): void {
    $percentage = $total > 0 ? min(100, max(0, ($current / $total) * 100)) : 0;
    ?>
    <div class="progress-bar">
        <div class="progress-fill" style="width: <?= htmlspecialchars((string)$percentage, ENT_QUOTES, 'UTF-8') ?>%"></div>
    </div>
    <?php if ($label): ?>
    <div class="progress-text"><?= htmlspecialchars($label, ENT_QUOTES, 'UTF-8') ?></div>
    <?php else: ?>
    <div class="progress-text"><?= round($percentage, 1) ?>%</div>
    <?php endif;
}
