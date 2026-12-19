/**
 * Background Web Notifications & Permission Manager
 * - Registers sw.js Service Worker for background / Web Push notifications
 * - Requests Notification permission and syncs PushSubscription on login
 * - Polls notifications/poll in the background to update bell badge & show OS notifications
 */
(function () {
    'use strict';

    var configEl = document.getElementById('appNotifConfig');
    if (!configEl) return;

    var baseUrl = configEl.getAttribute('data-base-url') || '/';
    var siteUrl = configEl.getAttribute('data-site-url') || '/';
    var userId  = configEl.getAttribute('data-user-id') || '0';
    var userRole = configEl.getAttribute('data-role') || '';

    var POLL_INTERVAL_MS = 15000;
    var SEEN_STORAGE_KEY = 'mt_seen_notifs_' + userId;
    var DISMISS_BANNER_KEY = 'mt_notif_banner_dismissed_' + userId;

    var swRegistration = null;
    var pollTimer = null;

    var permBar = document.getElementById('notifPermBar');
    var permStatusText = document.getElementById('notifPermStatusText');
    var btnEnable = document.getElementById('btnEnableWebNotif');
    var permBanner = document.getElementById('notifPermBanner');
    var btnBannerEnable = document.getElementById('btnBannerEnableNotif');
    var btnBannerDismiss = document.getElementById('btnBannerDismissNotif');
    var notifToggleBtn = document.getElementById('notifToggle');
    var notifCountEl = document.getElementById('notifDropdownCount');
    var notifListEl = document.getElementById('notifDropdownList');

    function urlBase64ToUint8Array(base64String) {
        var padding = '='.repeat((4 - (base64String.length % 4)) % 4);
        var base64 = (base64String + padding).replace(/-/g, '+').replace(/_/g, '/');
        var rawData = window.atob(base64);
        var outputArray = new Uint8Array(rawData.length);
        for (var i = 0; i < rawData.length; i++) {
            outputArray[i] = rawData.charCodeAt(i);
        }
        return outputArray;
    }

    function getSeenMap() {
        try {
            var raw = localStorage.getItem(SEEN_STORAGE_KEY);
            return raw ? JSON.parse(raw) : {};
        } catch (e) {
            return {};
        }
    }

    function saveSeenMap(map) {
        try {
            localStorage.setItem(SEEN_STORAGE_KEY, JSON.stringify(map));
        } catch (e) {
            // Ignore storage quota errors
        }
    }

    function updatePermissionUI() {
        if (!('Notification' in window)) {
            if (permStatusText) permStatusText.textContent = 'Browser does not support web notifications';
            if (btnEnable) btnEnable.hidden = true;
            if (permBanner) permBanner.hidden = true;
            return;
        }

        var perm = Notification.permission;
        if (perm === 'granted') {
            if (permStatusText) permStatusText.textContent = 'Background notifications active';
            if (permBar) {
                permBar.classList.remove('is-denied');
                permBar.classList.add('is-granted');
            }
            if (btnEnable) btnEnable.hidden = true;
            if (permBanner) permBanner.hidden = true;
        } else if (perm === 'denied') {
            if (permStatusText) permStatusText.textContent = 'Blocked in browser settings';
            if (permBar) {
                permBar.classList.remove('is-granted');
                permBar.classList.add('is-denied');
            }
            if (btnEnable) btnEnable.hidden = true;
            if (permBanner) permBanner.hidden = true;
        } else {
            if (permStatusText) permStatusText.textContent = 'Enable desktop alerts for pending requests';
            if (permBar) {
                permBar.classList.remove('is-granted', 'is-denied');
            }
            if (btnEnable) btnEnable.hidden = false;
            if (permBanner && sessionStorage.getItem(DISMISS_BANNER_KEY) !== '1') {
                permBanner.hidden = false;
            }
        }
    }

    function registerServiceWorker() {
        if (!('serviceWorker' in navigator)) {
            return Promise.resolve(null);
        }
        return navigator.serviceWorker.register(baseUrl + 'sw.js')
            .then(function (reg) {
                swRegistration = reg;
                return reg;
            })
            .catch(function () {
                return null;
            });
    }

    function syncPushSubscription() {
        if (!swRegistration || !('PushManager' in window)) {
            return Promise.resolve();
        }
        if (Notification.permission !== 'granted') {
            return Promise.resolve();
        }

        return swRegistration.pushManager.getSubscription()
            .then(function (existingSub) {
                if (existingSub) {
                    return sendSubscriptionToServer(existingSub);
                }
                return fetch(siteUrl + 'notifications/vapid_key', { credentials: 'same-origin' })
                    .then(function (res) { return res.json(); })
                    .then(function (data) {
                        if (!data || !data.ok || !data.public_key) return null;
                        return swRegistration.pushManager.subscribe({
                            userVisibleOnly: true,
                            applicationServerKey: urlBase64ToUint8Array(data.public_key)
                        });
                    })
                    .then(function (newSub) {
                        if (newSub) {
                            return sendSubscriptionToServer(newSub);
                        }
                    });
            })
            .catch(function () {
                // PushManager may be unavailable on non-HTTPS non-localhost or offline intranet;
                // background polling + showNotification continues to work seamlessly.
            });
    }

    function sendSubscriptionToServer(subscription) {
        return fetch(siteUrl + 'notifications/subscribe', {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify(subscription.toJSON())
        }).catch(function () {});
    }

    function showWebNotification(title, body, url, tag) {
        if (!('Notification' in window) || Notification.permission !== 'granted') {
            return;
        }
        var options = {
            body: body,
            icon: baseUrl + 'assets/dist/img/logo-ewako1.png',
            badge: baseUrl + 'assets/dist/img/logo-ewako1.png',
            tag: tag || 'monitoring-tools-notif',
            renotify: true,
            data: { url: url || (siteUrl + 'dashboard') }
        };

        if (swRegistration && swRegistration.showNotification) {
            swRegistration.showNotification(title, options).catch(function () {
                fallbackNotification(title, options);
            });
        } else {
            fallbackNotification(title, options);
        }
    }

    function fallbackNotification(title, options) {
        try {
            var n = new Notification(title, options);
            n.onclick = function () {
                window.focus();
                if (options.data && options.data.url) {
                    window.location.href = options.data.url;
                }
                n.close();
            };
        } catch (e) {
            // Ignore if browser blocks direct constructor
        }
    }

    function renderDropdown(count, items) {
        if (notifToggleBtn) {
            var existingBadge = notifToggleBtn.querySelector('.app-topbar__badge');
            if (count > 0) {
                if (!existingBadge) {
                    existingBadge = document.createElement('span');
                    existingBadge.className = 'app-topbar__badge';
                    notifToggleBtn.appendChild(existingBadge);
                }
                existingBadge.textContent = String(count);
            } else if (existingBadge) {
                existingBadge.remove();
            }
        }

        if (notifCountEl) {
            notifCountEl.textContent = String(count) + ' New';
        }

        if (notifListEl) {
            notifListEl.innerHTML = '';
            if (!items || items.length === 0) {
                var emptyLi = document.createElement('li');
                emptyLi.className = 'app-dropdown__empty';
                emptyLi.textContent = 'No new notifications';
                notifListEl.appendChild(emptyLi);
                return;
            }
            for (var i = 0; i < items.length; i++) {
                var item = items[i];
                var li = document.createElement('li');
                var a = document.createElement('a');
                a.className = 'app-dropdown__item';
                a.href = item.link || (siteUrl + 'dashboard');

                var dot = document.createElement('span');
                dot.className = 'app-dropdown__notif-dot';

                var text = document.createElement('span');
                text.className = 'app-dropdown__notif-text';
                text.textContent = item.text || '';

                a.appendChild(dot);
                a.appendChild(text);
                li.appendChild(a);
                notifListEl.appendChild(li);
            }
        }
    }

    function pollNotifications(notifyAllNew) {
        fetch(siteUrl + 'notifications/poll', { credentials: 'same-origin' })
            .then(function (res) {
                if (res.status === 401) {
                    stopPolling();
                    return null;
                }
                return res.json();
            })
            .then(function (data) {
                if (!data || !data.ok) return;

                var items = Array.isArray(data.data) ? data.data : [];
                renderDropdown(data.count || 0, items);

                if (Notification.permission !== 'granted') return;

                var seen = getSeenMap();
                var nextSeen = {};
                var newItems = [];

                for (var i = 0; i < items.length; i++) {
                    var key = items[i].key || items[i].text;
                    nextSeen[key] = true;
                    if (!seen[key] || notifyAllNew) {
                        newItems.push(items[i]);
                    }
                }
                saveSeenMap(nextSeen);

                if (newItems.length > 0) {
                    if (newItems.length === 1) {
                        showWebNotification(
                            'Monitoring Tools (' + (userRole ? userRole.toUpperCase() : 'Alert') + ')',
                            newItems[0].text,
                            newItems[0].link,
                            newItems[0].key
                        );
                    } else {
                        showWebNotification(
                            'Monitoring Tools (' + newItems.length + ' Pending)',
                            newItems[0].text + ' (+' + (newItems.length - 1) + ' more)',
                            siteUrl + 'dashboard',
                            'mt-batch-' + newItems.length
                        );
                    }
                }
            })
            .catch(function () {});
    }

    function startPolling() {
        if (pollTimer) return;
        pollNotifications(false);
        pollTimer = window.setInterval(function () {
            pollNotifications(false);
        }, POLL_INTERVAL_MS);
    }

    function stopPolling() {
        if (pollTimer) {
            window.clearInterval(pollTimer);
            pollTimer = null;
        }
    }

    function requestPermission() {
        if (!('Notification' in window)) return;
        Notification.requestPermission().then(function (result) {
            updatePermissionUI();
            if (result === 'granted') {
                syncPushSubscription();
                pollNotifications(true);
            }
        });
    }

    if (btnEnable) {
        btnEnable.addEventListener('click', function (e) {
            e.stopPropagation();
            requestPermission();
        });
    }

    if (btnBannerEnable) {
        btnBannerEnable.addEventListener('click', function () {
            requestPermission();
        });
    }

    if (btnBannerDismiss) {
        btnBannerDismiss.addEventListener('click', function () {
            sessionStorage.setItem(DISMISS_BANNER_KEY, '1');
            if (permBanner) permBanner.hidden = true;
        });
    }

    // Initialize on load
    updatePermissionUI();
    registerServiceWorker().then(function () {
        if ('Notification' in window && Notification.permission === 'granted') {
            syncPushSubscription();
        }
        startPolling();
    });
})();
