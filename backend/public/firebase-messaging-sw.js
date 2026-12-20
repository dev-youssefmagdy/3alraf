// Website push (Firebase Cloud Messaging). Plain service worker, no SDK: FCM delivers {notification, data, fcmOptions} as a standard push.
self.addEventListener('push', (e) => {
    const p = e.data ? e.data.json() : {};
    const n = p.notification || {};
    if (!n.title) return;
    e.waitUntil(self.registration.showNotification(n.title, {
        body: n.body || '', icon: n.icon || '/logo-192.png', badge: '/favicon-48.png', image: n.image,
        data: { url: (p.fcmOptions && p.fcmOptions.link) || (p.data && p.data.url) || '/' },
    }));
});

self.addEventListener('notificationclick', (e) => {
    e.notification.close();
    e.waitUntil(self.clients.openWindow(e.notification.data.url));
});
