/**
 * Lipa ERP Real-Time Engine
 * Handles background polling and live UI updates.
 */

if (typeof window.LipaRealTime === 'undefined') {
    window.LipaRealTime = (function() {
    let pollInterval = null;
    const POLL_FREQ = 60000; // 60 seconds
    let endpoint404Logged = false;

    function normalizeBase(base) {
        if (!base) return '/';
        return base.endsWith('/') ? base : base + '/';
    }

    function detectBaseUrl() {
        if (window.LipaConfig && window.LipaConfig.baseUrl) {
            return normalizeBase(window.LipaConfig.baseUrl);
        }

        const scripts = Array.from(document.getElementsByTagName('script'));
        const realtimeScript = scripts.find(function(script) {
            return /\/assets\/js\/realtime\.js(?:\?|$)/.test(script.src || '');
        });

        if (realtimeScript && realtimeScript.src) {
            try {
                const srcUrl = new URL(realtimeScript.src, window.location.origin);
                return normalizeBase(srcUrl.pathname.replace(/\/assets\/js\/realtime\.js(?:\?.*)?$/, '/'));
            } catch (e) {
                // Fall through to pathname guess.
            }
        }

        const path = window.location.pathname || '/';
        const modulesIdx = path.indexOf('/modules/');
        if (modulesIdx >= 0) {
            return normalizeBase(path.substring(0, modulesIdx + 1));
        }
        return '/';
    }

    function updateUI(data) {
        if (typeof $ === 'undefined') return;

        // 1. Update Notification Bell Badge (preserve .sidebar-badge installment alerts)
        const count = (data.notifications && typeof data.notifications.unread === 'number') ? data.notifications.unread : 0;
        const $bellBadge = $('#notifBadge');

        if (count > 0) {
            const displayCount = count > 99 ? '99+' : count;
            $bellBadge.text(displayCount).css('display', 'flex');
        } else {
            $bellBadge.hide();
        }

        // 2. Session Validity & Expiry Redirect
        if (data.session) {
            if (!data.session.valid) {
                window.LipaRealTime.stop();
                window.location.href = detectBaseUrl() + 'modules/auth/login.php?timeout=1';
                return;
            }
            if (data.session.expires_in < 60) {
                console.warn('Lipa ERP: Session expiring soon...');
            }
        }
    }

    function poll() {
        if (typeof $ === 'undefined' || !navigator.onLine) return;

        const normalizedBase = detectBaseUrl();
        const pollUrl = normalizedBase + 'apis/system_api.php?action=poll';

        $.ajax({
            url: pollUrl,
            method: 'GET',
            dataType: 'json',
            success: function(r) {
                endpoint404Logged = false;
                if (r.success) {
                    updateUI(r);
                }
            },
            error: function(xhr, status, err) {
                if (xhr && xhr.status === 401) {
                    window.LipaRealTime.stop();
                    window.location.href = normalizedBase + 'modules/auth/login.php?timeout=1';
                    return;
                }
                // Silent failure for network issues
                if (status !== 'abort' && navigator.onLine) {
                    if (xhr && xhr.status === 404) {
                        if (!endpoint404Logged) {
                            endpoint404Logged = true;
                            console.warn('Lipa ERP: Real-time polling endpoint not found (' + pollUrl + ').');
                        }
                        return;
                    }
                    console.warn('Lipa ERP: Real-time sync failed.', err || status);
                }
            }
        });
    }

    return {
        init: function(freq = POLL_FREQ) {
            if (pollInterval) return;
            poll();
            pollInterval = setInterval(poll, freq);
        },
        stop: function() {
            if (pollInterval) {
                clearInterval(pollInterval);
                pollInterval = null;
            }
        }
    };
})();

// Auto-init on page load if user is logged in (with jQuery check)
if (typeof $ !== 'undefined') {
    $(function() {
        window.LipaRealTime.init();
    });
} else if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', function() {
        window.LipaRealTime.init();
    });
} else {
    // DOM already loaded
    setTimeout(function() { window.LipaRealTime.init(); }, 100);
}
} // End if (typeof window.LipaRealTime === 'undefined')
