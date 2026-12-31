// Notices on the phone (Phase 7I): the service worker (vite.config.ts) loads
// this file. The server sends { title, body, url, tag } (DeliverPush); a page
// that is open at `url` hears { type: 'notice-opened' } when one is tapped.
self.addEventListener('push', (event) => {
    let notice = {};
    try {
        notice = event.data?.json() ?? {};
    } catch {
        // The browser wants something shown for every message.
    }
    event.waitUntil(
        self.registration.showNotification(notice.title || 'GasFlow', {
            body: notice.body || '',
            tag: notice.tag,
            icon: '/icons/icon-192.png',
            data: { url: notice.url || '/' },
        }),
    );
});

self.addEventListener('notificationclick', (event) => {
    event.notification.close();
    const origin = self.location.origin;
    const asked = new URL(event.notification.data?.url ?? '/', origin);
    const target = asked.origin === origin ? asked : new URL('/', origin);
    event.waitUntil(open(target));
});

// A page at another address may hold unsaved work, so it is left alone.
async function open(target) {
    const pages = await self.clients.matchAll({ type: 'window' });
    const page = pages.find(
        (one) => new URL(one.url).pathname === target.pathname,
    );
    if (page) {
        page.postMessage({ type: 'notice-opened' });
        await page.focus();
    } else {
        await self.clients.openWindow(target.href);
    }
}
