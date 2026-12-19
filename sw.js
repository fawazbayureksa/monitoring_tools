/* Service Worker for Monitoring Tools Web Notifications */
'use strict';

self.addEventListener('install', function (event) {
    event.waitUntil(self.skipWaiting());
});

self.addEventListener('activate', function (event) {
    event.waitUntil(self.clients.claim());
});

self.addEventListener('push', function (event) {
    var data = {
        title: 'Monitoring Tools',
        body: 'You have a new pending notification.',
        url: './index.php/dashboard',
        tag: 'monitoring-tools-notif'
    };

    if (event.data) {
        try {
            var parsed = event.data.json();
            if (parsed && typeof parsed === 'object') {
                data.title = parsed.title || data.title;
                data.body = parsed.body || data.body;
                data.url = parsed.url || data.url;
                data.tag = parsed.tag || data.tag;
            }
        } catch (e) {
            data.body = event.data.text() || data.body;
        }
    }

    var options = {
        body: data.body,
        icon: './assets/dist/img/logo-ewako1.png',
        badge: './assets/dist/img/logo-ewako1.png',
        tag: data.tag,
        renotify: true,
        requireInteraction: true,
        data: { url: data.url }
    };

    event.waitUntil(self.registration.showNotification(data.title, options));
});

self.addEventListener('notificationclick', function (event) {
    event.notification.close();
    var targetUrl = (event.notification.data && event.notification.data.url)
        ? event.notification.data.url
        : './index.php/dashboard';

    event.waitUntil(
        self.clients.matchAll({ type: 'window', includeUncontrolled: true }).then(function (clientList) {
            for (var i = 0; i < clientList.length; i++) {
                var client = clientList[i];
                if (client.url && 'focus' in client) {
                    client.focus();
                    if ('navigate' in client) {
                        return client.navigate(targetUrl);
                    }
                    return client;
                }
            }
            if (self.clients.openWindow) {
                return self.clients.openWindow(targetUrl);
            }
        })
    );
});
