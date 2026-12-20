// Website push notifications: [data-push-enable] button (config in the attribute). The Firebase SDK is loaded only on demand.
const btn = document.querySelector('[data-push-enable]');
const supported = 'serviceWorker' in navigator && 'PushManager' in window && 'Notification' in window;

async function register(cfg) {
    const [{ initializeApp }, { getMessaging, getToken }] = await Promise.all([import('firebase/app'), import('firebase/messaging')]);
    const sw = await navigator.serviceWorker.register('/firebase-messaging-sw.js');
    const token = await getToken(getMessaging(initializeApp(cfg.firebase)), { vapidKey: cfg.vapidKey, serviceWorkerRegistration: sw });
    await fetch('/api/v1/devices', {
        method: 'POST', headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
        body: JSON.stringify({ token, platform: 'web', locale: document.documentElement.lang.slice(0, 2) }),
    });
    localStorage.setItem('push_at', Date.now());
}

if (btn && supported && Notification.permission !== 'denied') {
    const cfg = JSON.parse(btn.dataset.pushEnable);
    if (Notification.permission === 'granted') {
        // already allowed: re-register weekly so the server keeps a fresh token
        if (Date.now() - (+localStorage.getItem('push_at') || 0) > 6048e5) register(cfg).catch(() => {});
    } else {
        btn.hidden = false;
        btn.addEventListener('click', async () => {
            if ((await Notification.requestPermission()) !== 'granted') return;
            btn.hidden = true;
            register(cfg).then(() => window.toastr?.success(btn.dataset.done)).catch(() => {});
        });
    }
}
