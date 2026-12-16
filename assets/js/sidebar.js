/**
 * Sidebar Interactivity
 */

function toggleSidebar() {
    const sidebar = document.getElementById('sidebar');
    if (!sidebar) return;
    const isCollapsed = sidebar.classList.toggle('collapsed');
    localStorage.setItem('sidebarCollapsed', isCollapsed);
    updateSidebarIcon(isCollapsed);
}

function updateSidebarIcon(isCollapsed) {
    const icon = document.getElementById('sidebarToggleIcon');
    if (icon) {
        icon.className = isCollapsed ? 'fas fa-chevron-right' : 'fas fa-chevron-left';
    }
}

function toggleTheme() {
    const isDark = document.body.classList.toggle('dark-mode');
    localStorage.setItem('theme', isDark ? 'dark' : 'light');
    updateThemeButton(isDark);
}

function updateThemeButton(isDark) {
    const icon = document.getElementById('themeIcon');
    const text = document.getElementById('themeText');

    if (icon && text) {
        if (isDark) {
            icon.className = 'fas fa-sun';
            text.textContent = 'Light Mode';
        } else {
            icon.className = 'fas fa-moon';
            text.textContent = 'Dark Mode';
        }
    }
}

function switchBackToAdmin() {
    const baseUrl = (typeof ERP !== 'undefined' && ERP.baseUrl)
        ? ERP.baseUrl
        : ((window.LipaConfig && window.LipaConfig.baseUrl) ? (window.LipaConfig.baseUrl.endsWith('/') ? window.LipaConfig.baseUrl : window.LipaConfig.baseUrl + '/') : '/');
    const csrfMeta = document.querySelector('meta[name="csrf-token"]');
    const csrfToken = csrfMeta ? csrfMeta.getAttribute('content') : '';
    const url = baseUrl + 'modules/users/index.php?action=switchBack';

    if (typeof ERP !== 'undefined') {
        ERP.ajax({
            url: url,
            data: csrfToken ? { csrf_token: csrfToken } : {},
            success: function(r) {
                if (r.success) window.location.href = baseUrl + 'modules/users/index.php';
                else ERP.notify('Error', r.message, 'error');
            }
        });
    } else if (typeof $ !== 'undefined') {
        $.ajax({
            url: url,
            method: 'POST',
            headers: csrfToken ? { 'X-CSRF-Token': csrfToken } : {},
            data: csrfToken ? { csrf_token: csrfToken } : {},
            dataType: 'json',
            success: function(r) {
                if (r.success) window.location.href = baseUrl + 'modules/users/index.php';
                else if (typeof Swal !== 'undefined') Swal.fire('Error', r.message, 'error');
            }
        });
    }
}

document.addEventListener('DOMContentLoaded', function() {
    // Submenu toggles
    const submenuToggles = document.querySelectorAll('.submenu-toggle');
    submenuToggles.forEach(function(toggle) {
        toggle.addEventListener('click', function(e) {
            e.preventDefault();
            const submenuId = this.getAttribute('data-submenu');
            const submenu = document.getElementById(submenuId);
            if (!submenu) return;
            this.classList.toggle('open');
            submenu.classList.toggle('open');
        });
    });
});
