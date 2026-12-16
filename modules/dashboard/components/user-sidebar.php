<?php
/**
 * User Sidebar Component
 * 
 * Provides navigation menu for customer users.
 * Include this in customer-facing pages.
 * 
 * Usage:
 *   include 'components/user-sidebar.php';
 *   renderUserSidebar('dashboard'); // pass current page identifier
 */

/**
 * Get user sidebar menu items
 */
function getUserSidebarMenu(): array {
    $base = defined('BASE_URL') ? BASE_URL : '/lipapole/';
    return [
        [
            'id' => 'dashboard',
            'icon' => 'fa-th-large',
            'label' => 'Dashboard',
            'url' => $base . 'modules/dashboard/user-dashboard.php'
        ],
        [
            'id' => 'installments',
            'icon' => 'fa-file-invoice-dollar',
            'label' => 'My Installments',
            'url' => $base . 'modules/installments/'
        ],
        [
            'id' => 'payments',
            'icon' => 'fa-receipt',
            'label' => 'Payment History',
            'url' => $base . 'modules/payments/'
        ],
        [
            'id' => 'shop',
            'icon' => 'fa-shopping-bag',
            'label' => 'Browse Products',
            'url' => $base . 'modules/products/catalog.php'
        ],
        'divider_1' => true,
        [
            'id' => 'ai_chat',
            'icon' => 'fa-robot',
            'label' => 'AI Assistant',
            'url' => $base . 'modules/operations/ai_chat.php'
        ],
        'divider_2' => true,
        [
            'id' => 'profile',
            'icon' => 'fa-user-circle',
            'label' => 'My Profile & Settings',
            'url' => $base . 'modules/operations/account.php'
        ]
    ];
}

/**
 * Render user sidebar
 * 
 * @param string $activePage The currently active page ID
 * @param array $user Optional user data (uses $_SESSION if not provided)
 */
function renderUserSidebar(string $activePage = 'dashboard', ?array $user = null): void {
    $user = $user ?? [
        'full_name' => $_SESSION['full_name'] ?? $_SESSION['username'] ?? 'Customer',
        'email' => $_SESSION['email'] ?? '',
        'role' => $_SESSION['role'] ?? 'customer'
    ];
    
    $menuItems = getUserSidebarMenu();
    $baseUrl = BASE_URL;
    
    // Get initials for avatar
    $nameParts = explode(' ', $user['full_name']);
    $initials = '';
    foreach ($nameParts as $part) {
        $initials .= strtoupper(substr($part, 0, 1));
        if (strlen($initials) >= 2) break;
    }
    ?>
    <aside class="user-sidebar" id="userSidebar">
        <!-- User Profile Summary -->
        <div class="sidebar-header">
            <div class="user-avatar">
                <?= htmlspecialchars($initials) ?>
            </div>
            <div class="user-info">
                <h4 class="user-name"><?= htmlspecialchars($user['full_name']) ?></h4>
                <span class="user-role">Customer</span>
            </div>
        </div>
        
        <!-- Navigation Menu -->
        <nav class="sidebar-nav">
            <?php foreach ($menuItems as $item): ?>
                <?php if (is_bool($item) && $item === true): ?>
                    <div class="sidebar-divider"></div>
                <?php else: ?>
                    <?php 
                    $isActive = $item['id'] === $activePage;
                    $activeClass = $isActive ? 'active' : '';
                    ?>
                    <a href="<?= htmlspecialchars($item['url']) ?>" 
                       class="sidebar-link <?= $activeClass ?>" 
                       data-page="<?= htmlspecialchars($item['id']) ?>">
                        <i class="fas <?= htmlspecialchars($item['icon']) ?>"></i>
                        <span><?= htmlspecialchars($item['label']) ?></span>
                        <?php if ($isActive): ?>
                        <i class="fas fa-chevron-right sidebar-arrow"></i>
                        <?php endif; ?>
                    </a>
                <?php endif; ?>
            <?php endforeach; ?>
        </nav>
        
        <!-- Sidebar Footer -->
        <div class="sidebar-footer">
            <a href="<?= htmlspecialchars($baseUrl . 'modules/auth/logout.php') ?>" class="sidebar-link logout-link">
                <i class="fas fa-sign-out-alt"></i>
                <span>Logout</span>
            </a>
        </div>
    </aside>

    <!-- Mobile Sidebar Toggle -->
    <button class="sidebar-toggle" id="sidebarToggle" onclick="toggleSidebar()">
        <i class="fas fa-bars"></i>
    </button>

    <!-- Overlay for mobile -->
    <div class="sidebar-overlay" id="sidebarOverlay" onclick="toggleSidebar()"></div>

    <style>
        .user-sidebar {
            position: fixed;
            left: 0;
            top: 0;
            width: 260px;
            height: 100vh;
            background: var(--bg-card, #ffffff);
            border-right: 1px solid var(--border, #e2e8f0);
            display: flex;
            flex-direction: column;
            z-index: 1000;
            transition: transform 0.3s ease;
        }

        body.dark-mode .user-sidebar {
            background: var(--bg-card, #1e293b);
            border-right-color: var(--border, #334155);
        }

        .sidebar-header {
            padding: 24px 20px;
            border-bottom: 1px solid var(--border, #e2e8f0);
            display: flex;
            align-items: center;
            gap: 12px;
        }

        .user-avatar {
            width: 48px;
            height: 48px;
            border-radius: 50%;
            background: linear-gradient(135deg, var(--primary, #f97316), #ea580c);
            color: white;
            display: flex;
            align-items: center;
            justify-content: center;
            font-weight: 600;
            font-size: 18px;
            flex-shrink: 0;
        }

        .user-info {
            min-width: 0;
        }

        .user-name {
            font-size: 0.95rem;
            font-weight: 600;
            color: var(--text-main, #1e293b);
            margin: 0;
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
        }

        .user-role {
            font-size: 0.75rem;
            color: var(--text-muted, #64748b);
            text-transform: uppercase;
            letter-spacing: 0.5px;
        }

        .sidebar-nav {
            flex: 1;
            padding: 16px 12px;
            overflow-y: auto;
        }

        .sidebar-link {
            display: flex;
            align-items: center;
            gap: 12px;
            padding: 12px 14px;
            border-radius: 12px;
            color: var(--text-main, #1e293b);
            text-decoration: none;
            font-size: 0.9rem;
            font-weight: 500;
            transition: all 0.2s ease;
            margin-bottom: 4px;
        }

        .sidebar-link:hover {
            background: rgba(249, 115, 22, 0.08);
            color: var(--primary, #f97316);
        }

        .sidebar-link.active {
            background: var(--primary, #f97316);
            color: white;
        }

        .sidebar-link i {
            width: 20px;
            text-align: center;
            font-size: 16px;
        }

        .sidebar-link span {
            flex: 1;
        }

        .sidebar-arrow {
            font-size: 12px;
            opacity: 0.7;
        }

        .sidebar-divider {
            height: 1px;
            background: var(--border, #e2e8f0);
            margin: 16px 12px;
        }

        .sidebar-footer {
            padding: 16px 12px;
            border-top: 1px solid var(--border, #e2e8f0);
        }

        .logout-link {
            color: var(--danger, #ef4444) !important;
        }

        .logout-link:hover {
            background: rgba(239, 68, 68, 0.08) !important;
        }

        /* Mobile Toggle */
        .sidebar-toggle {
            display: none;
            position: fixed;
            top: 16px;
            left: 16px;
            z-index: 1001;
            width: 44px;
            height: 44px;
            border-radius: 10px;
            background: var(--bg-card, #ffffff);
            border: 1px solid var(--border, #e2e8f0);
            color: var(--text-main, #1e293b);
            cursor: pointer;
            align-items: center;
            justify-content: center;
            font-size: 18px;
        }

        .sidebar-overlay {
            display: none;
            position: fixed;
            top: 0;
            left: 0;
            right: 0;
            bottom: 0;
            background: rgba(0, 0, 0, 0.5);
            z-index: 999;
        }

        /* Mobile Responsive */
        @media (max-width: 768px) {
            .user-sidebar {
                transform: translateX(-100%);
            }

            .user-sidebar.open {
                transform: translateX(0);
            }

            .sidebar-toggle {
                display: flex;
            }

            .sidebar-overlay.active {
                display: block;
            }

            .main-content {
                margin-left: 0 !important;
            }
        }

        /* Desktop: Shift main content */
        @media (min-width: 769px) {
            .main-content {
                margin-left: 260px;
            }
        }
    </style>

    <script>
        function toggleSidebar() {
            const sidebar = document.getElementById('userSidebar');
            const overlay = document.getElementById('sidebarOverlay');
            sidebar.classList.toggle('open');
            overlay.classList.toggle('active');
        }

        // Close sidebar when clicking on a link (mobile)
        document.querySelectorAll('.sidebar-link').forEach(link => {
            link.addEventListener('click', () => {
                if (window.innerWidth <= 768) {
                    toggleSidebar();
                }
            });
        });
    </script>
    <?php
}
