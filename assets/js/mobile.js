/**
 * Mobile Navigation Logic
 */

const MobileMenu = {
    toggle: function() {
        const sidebar = document.getElementById('sidebar');
        const overlay = document.getElementById('sidebarOverlay');
        if (!sidebar || !overlay) return;

        sidebar.classList.toggle('mobile-open');
        overlay.classList.toggle('active');

        if (sidebar.classList.contains('mobile-open')) {
            this.lockScroll();
        } else {
            this.unlockScroll();
        }
    },

    close: function() {
        const sidebar = document.getElementById('sidebar');
        const overlay = document.getElementById('sidebarOverlay');
        if (sidebar && sidebar.classList.contains('mobile-open')) {
            sidebar.classList.remove('mobile-open');
            overlay.classList.remove('active');
            this.unlockScroll();
        }
    },

    lockScroll: function() {
        const scrollY = window.scrollY;
        document.body.style.top = `-${scrollY}px`;
        document.body.style.overflow = 'hidden';
        document.body.style.position = 'fixed';
        document.body.style.width = '100%';
    },

    unlockScroll: function() {
        const scrollY = document.body.style.top;
        document.body.style.overflow = '';
        document.body.style.position = '';
        document.body.style.width = '';
        document.body.style.top = '';
        window.scrollTo(0, parseInt(scrollY || '0') * -1);
    }
};

document.addEventListener('DOMContentLoaded', function() {
    // Close mobile menu when clicking links
    const sidebarLinks = document.querySelectorAll('.sidebar-menu a:not(.submenu-toggle)');
    sidebarLinks.forEach(link => {
        link.addEventListener('click', () => MobileMenu.close());
    });

    // Close on escape
    document.addEventListener('keydown', (e) => {
        if (e.key === 'Escape') MobileMenu.close();
    });

    // Handle orientation/resize
    window.addEventListener('resize', () => {
        if (window.innerWidth > 768) MobileMenu.close();
    });

    // Swipe to close
    let touchStartX = 0;
    const sidebar = document.getElementById('sidebar');
    if (sidebar) {
        sidebar.addEventListener('touchstart', (e) => touchStartX = e.changedTouches[0].screenX, { passive: true });
        sidebar.addEventListener('touchend', (e) => {
            const touchEndX = e.changedTouches[0].screenX;
            if (touchStartX - touchEndX > 50) MobileMenu.close();
        }, { passive: true });
    }
});
