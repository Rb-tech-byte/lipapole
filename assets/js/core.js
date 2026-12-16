/**
 * Core ERP JavaScript Utilities
 */

const ERP = {
    baseUrl: (function() {
        let url = (window.LipaConfig && window.LipaConfig.baseUrl) ? window.LipaConfig.baseUrl : '/';
        if (!url.endsWith('/')) url += '/';
        return url;
    })(),
    
    /**
     * Standardized AJAX Wrapper
     */
    ajax: function(options) {
        if (!navigator.onLine) {
            console.log('ERP: Offline mode, skipping AJAX:', options.url);
            if (options.error) options.error(null, 'offline', 'Device is offline');
            return $.Deferred().reject(null, 'offline', 'Device is offline').promise();
        }
        const csrfMeta = document.querySelector('meta[name="csrf-token"]');
        const csrfToken = csrfMeta ? csrfMeta.getAttribute('content') : '';
        const mergedHeaders = Object.assign(
            csrfToken ? { 'X-CSRF-Token': csrfToken } : {},
            options.headers || {}
        );
        const defaults = {
            method: 'POST',
            dataType: 'json',
            error: function(xhr, status, err) {
                if (xhr && xhr.status === 401) {
                    window.location.href = ERP.baseUrl + 'modules/auth/login.php?timeout=1';
                    return;
                }
                if (status !== 'offline') {
                    ERP.notify('Error', 'An unexpected error occurred.', 'error');
                }
            }
        };
        const settings = $.extend({}, defaults, options, { headers: mergedHeaders });
        return $.ajax(settings);
    },

    /**
     * SweetAlert2 Notification Wrapper
     */
    notify: function(title, text, icon = 'info') {
        return Swal.fire({
            title: title,
            text: text,
            icon: icon,
            confirmButtonColor: '#FF7A00'
        });
    },

    /**
     * Toast Notification
     */
    toast: function(title, icon = 'success') {
        const Toast = Swal.mixin({
            toast: true,
            position: 'top-end',
            showConfirmButton: false,
            timer: 3000,
            timerProgressBar: true
        });
        Toast.fire({
            icon: icon,
            title: title
        });
    },

    /**
     * Show Loading Overlay
     */
    showLoader: function() {
        Swal.fire({
            title: 'Please wait...',
            allowOutsideClick: false,
            didOpen: () => {
                Swal.showLoading();
            }
        });
    },

    /**
     * Hide Loading Overlay
     */
    hideLoader: function() {
        Swal.close();
    }
};

// Initialize tooltips/popovers if any
$(document).ready(function() {
    // Global event listeners can go here
});
