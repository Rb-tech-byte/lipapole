<?php
/**
 * Shared Notification Bell Component
 * Include in the header of all dashboard pages
 * Replaces the "Welcome, username" div
 */
?>
<div class="header-right">
    <div class="notification-bell-wrapper">
        <button class="notification-bell-btn" onclick="toggleNotificationDropdown()" title="Notifications">
            <i class="fas fa-bell"></i>
            <span class="notification-badge" id="notifBadge" style="display:none;">0</span>
        </button>
        <div class="notification-dropdown" id="notifDropdown">
            <div class="notification-dropdown-header">
                <strong>Notifications</strong>
                <button onclick="markAllNotificationsRead()" title="Mark all read"><i class="fas fa-check-double"></i> Mark all read</button>
            </div>
            <div class="notification-dropdown-body" id="notifList">
                <div class="notification-empty"><i class="fas fa-bell-slash"></i><br>No notifications</div>
            </div>
        </div>
    </div>

</div>

<script>
(function() {
    // Prevent duplicate initialization
    if (window._notifBellInit) return;
    window._notifBellInit = true;

    var notifDropdownOpen = false;
    var lastUnreadCount = null;
    var audioContextResumed = false;

    function playBellSound() {
        try {
            var context = new (window.AudioContext || window.webkitAudioContext)();
            if (context.state === 'suspended') {
                if (!audioContextResumed) {
                    var resumeAudio = function() {
                        context.resume().then(function() {
                            triggerChime(context);
                            document.removeEventListener('click', resumeAudio);
                            audioContextResumed = true;
                        });
                    };
                    document.addEventListener('click', resumeAudio);
                }
            } else {
                triggerChime(context);
            }
        } catch (e) {
            console.error("Web Audio API chime failed:", e);
        }
    }

    function triggerChime(context) {
        try {
            var osc1 = context.createOscillator();
            var osc2 = context.createOscillator();
            var gainNode = context.createGain();
            
            osc1.type = 'sine';
            osc1.frequency.setValueAtTime(880, context.currentTime); // A5 note
            
            osc2.type = 'triangle';
            osc2.frequency.setValueAtTime(1760, context.currentTime); // High octave harmonic
            
            gainNode.gain.setValueAtTime(0, context.currentTime);
            gainNode.gain.linearRampToValueAtTime(0.2, context.currentTime + 0.05); // Attack
            gainNode.gain.exponentialRampToValueAtTime(0.0001, context.currentTime + 1.2); // Decay/Sustain
            
            osc1.connect(gainNode);
            osc2.connect(gainNode);
            gainNode.connect(context.destination);
            
            osc1.start();
            osc2.start();
            osc1.stop(context.currentTime + 1.2);
            osc2.stop(context.currentTime + 1.2);
        } catch(e) {}
    }

    // Request Notification permission on page load
    if (window.Notification && Notification.permission === 'default') {
        Notification.requestPermission();
    }

    window.toggleNotificationDropdown = function() {
        var dd = document.getElementById('notifDropdown');
        notifDropdownOpen = !notifDropdownOpen;
        if (notifDropdownOpen) {
            dd.classList.add('open');
            loadNotifications();
        } else {
            dd.classList.remove('open');
        }
    };

    // Close dropdown when clicking outside
    document.addEventListener('click', function(e) {
        var wrapper = document.querySelector('.notification-bell-wrapper');
        if (wrapper && !wrapper.contains(e.target)) {
            var dd = document.getElementById('notifDropdown');
            if (dd) dd.classList.remove('open');
            notifDropdownOpen = false;
        }
    });

    function timeAgoNotif(dateStr) {
        var seconds = Math.floor((new Date() - new Date(dateStr.replace(' ', 'T'))) / 1000);
        if (seconds < 60) return 'Just now';
        if (seconds < 3600) return Math.floor(seconds / 60) + 'm ago';
        if (seconds < 86400) return Math.floor(seconds / 3600) + 'h ago';
        return Math.floor(seconds / 86400) + 'd ago';
    }

    function getTypeIcon(type) {
        switch(type) {
            case 'success': return '<i class="fas fa-check-circle text-success"></i>';
            case 'warning': return '<i class="fas fa-exclamation-triangle text-warning"></i>';
            case 'danger': return '<i class="fas fa-exclamation-circle text-danger"></i>';
            default: return '<i class="fas fa-info-circle text-info"></i>';
        }
    }

    function checkBrowserNotifications(notifications) {
        if (!window.Notification || Notification.permission !== 'granted') return;
        
        var shownIds = [];
        try {
            shownIds = JSON.parse(localStorage.getItem('shown_browser_notifs') || '[]');
        } catch(e) {}

        var unreadNotifs = notifications.filter(function(n) {
            return n.is_read == 0 && !shownIds.includes(n.entry_type + '_' + n.id);
        });

        if (unreadNotifs.length > 0) {
            var latest = unreadNotifs[0];
            var bodyText = latest.message;
            if (unreadNotifs.length > 1) {
                bodyText = latest.title + ' (and ' + (unreadNotifs.length - 1) + ' other new updates)';
            } else {
                bodyText = latest.title + ': ' + latest.message;
            }

            var notification = new Notification('Lipa Pole', {
                body: bodyText,
                icon: '<?php echo BASE_URL; ?>assets/images/logo.png',
                tag: 'lipa_notif_consolidated'
            });

            notification.onclick = function() {
                window.focus();
                var dd = document.getElementById('notifDropdown');
                if (dd) {
                    dd.classList.add('open');
                    notifDropdownOpen = true;
                    loadNotifications();
                }
            };

            // Mark these as shown locally
            unreadNotifs.forEach(function(n) {
                shownIds.push(n.entry_type + '_' + n.id);
            });
            // Keep localStorage size small
            if (shownIds.length > 100) {
                shownIds = shownIds.slice(shownIds.length - 100);
            }
            try {
                localStorage.setItem('shown_browser_notifs', JSON.stringify(shownIds));
            } catch(e) {}
        }
    }

    window.loadNotifications = function() {
        if (!navigator.onLine) return;
        try {
            var xhr = new XMLHttpRequest();
            xhr.open('GET', '<?php echo BASE_URL; ?>modules/system/notifications_api.php?action=getRecent', true);
            xhr.onload = function() {
                if (xhr.status === 200) {
                    try {
                        var resp = JSON.parse(xhr.responseText);
                        if (resp.success) {
                            renderNotifications(resp.notifications);
                            updateBadge(resp.count);
                            checkBrowserNotifications(resp.notifications);
                        }
                    } catch(e) {}
                }
            };
            xhr.onerror = function() { /* Silence */ };
            xhr.send();
        } catch(e) { /* Silence */ }
    }

    function renderNotifications(notifications) {
        var container = document.getElementById('notifList');
        if (!notifications || notifications.length === 0) {
            container.innerHTML = '<div class="notification-empty"><i class="fas fa-bell-slash"></i><br>No notifications</div>';
            return;
        }

        var html = '';
        notifications.forEach(function(n) {
            var unreadClass = n.is_read == 0 ? ' unread' : '';
            var safeLink = n.link ? escapeHtml(n.link) : '';
            var safeType = escapeHtml(n.entry_type || 'system');

            html += '<div class="notification-item' + unreadClass + '" data-id="' + parseInt(n.id, 10) + '" data-entry-type="' + safeType + '" data-link="' + safeLink + '">';
            html += '<div class="notification-item-icon">' + getTypeIcon(n.alert_type) + '</div>';
            html += '<div class="notification-item-content">';
            html += '<div class="notification-item-title">' + escapeHtml(n.title) + '</div>';
            html += '<div class="notification-item-message">' + escapeHtml(n.message) + '</div>';
            html += '<div class="notification-item-time">' + timeAgoNotif(n.created_at) + '</div>';
            html += '</div>';
            if (n.is_read == 0) {
                html += '<button class="notification-item-mark" type="button" title="Mark read"><i class="fas fa-check"></i></button>';
            }
            html += '</div>';
        });
        container.innerHTML = html;
    }

    function getNotifCsrfToken() {
        var meta = document.querySelector('meta[name="csrf-token"]');
        return meta ? meta.getAttribute('content') : '';
    }

    function navigateRelativeLink(link) {
        if (!link) return;
        var clean = link.trim();
        if (/^(https?:)?\/\//i.test(clean) || /^javascript:/i.test(clean)) return;
        window.location.href = '<?php echo BASE_URL; ?>' + clean.replace(/^\/+/, '');
    }

    document.addEventListener('click', function(e) {
        var list = document.getElementById('notifList');
        if (!list || !list.contains(e.target)) return;

        var markBtn = e.target.closest('.notification-item-mark');
        if (markBtn) {
            e.stopPropagation();
            var parentItem = markBtn.closest('.notification-item');
            if (parentItem) {
                window.markNotifRead(
                    parseInt(parentItem.getAttribute('data-id'), 10),
                    parentItem.getAttribute('data-entry-type') || 'system',
                    markBtn
                );
            }
            return;
        }

        var item = e.target.closest('.notification-item');
        if (item) {
            window.handleNotificationClick(
                parseInt(item.getAttribute('data-id'), 10),
                item.getAttribute('data-entry-type') || 'system',
                item.getAttribute('data-link') || '',
                item
            );
        }
    });

    window.handleNotificationClick = function(id, entry_type, link, element) {
        if (element && element.classList.contains('unread')) {
            var btn = element.querySelector('.notification-item-mark');
            window.markNotifRead(id, entry_type, btn, function() {
                navigateRelativeLink(link);
            });
            return;
        }
        navigateRelativeLink(link);
    };

    function escapeHtml(text) {
        if (!text) return '';
        var div = document.createElement('div');
        div.textContent = text;
        return div.innerHTML;
    }

    function updateBadge(count) {
        var badge = document.getElementById('notifBadge');
        if (badge) {
            if (count > 0) {
                badge.textContent = count > 99 ? '99+' : count;
                badge.style.display = 'flex';
                
                // Sound chime trigger
                var playedInSession = sessionStorage.getItem('bell_sound_played');
                if (!playedInSession) {
                    playBellSound();
                    sessionStorage.setItem('bell_sound_played', '1');
                } else if (lastUnreadCount !== null && count > lastUnreadCount) {
                    playBellSound();
                }
            } else {
                badge.style.display = 'none';
            }
        }
        lastUnreadCount = count;
    }

    window.markNotifRead = function(id, entry_type, btn, onDone) {
        var xhr = new XMLHttpRequest();
        xhr.open('POST', '<?php echo BASE_URL; ?>modules/system/notifications_api.php?action=markRead', true);
        xhr.setRequestHeader('Content-Type', 'application/x-www-form-urlencoded');
        var csrfToken = getNotifCsrfToken();
        if (csrfToken) xhr.setRequestHeader('X-CSRF-Token', csrfToken);
        xhr.onload = function() {
            if (xhr.status === 200) {
                if (btn) {
                    var item = btn.closest('.notification-item');
                    if (item) item.classList.remove('unread');
                    btn.remove();
                }
                if (!onDone) loadNotifications();
            }
            if (typeof onDone === 'function') onDone();
        };
        xhr.onerror = function() {
            if (typeof onDone === 'function') onDone();
        };
        xhr.send('id=' + encodeURIComponent(id) + '&entry_type=' + encodeURIComponent(entry_type));
    };

    window.markAllNotificationsRead = function() {
        var xhr = new XMLHttpRequest();
        xhr.open('POST', '<?php echo BASE_URL; ?>modules/system/notifications_api.php?action=markAllRead', true);
        xhr.setRequestHeader('Content-Type', 'application/x-www-form-urlencoded');
        var csrfToken = getNotifCsrfToken();
        if (csrfToken) xhr.setRequestHeader('X-CSRF-Token', csrfToken);
        xhr.onload = function() {
            if (xhr.status === 200) {
                loadNotifications();
                updateBadge(0);
            }
        };
        xhr.send('');
    };

    // Load initial list on online status
    if (navigator.onLine) {
        loadNotifications();
    }
})();
</script>
