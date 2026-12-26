// Network-first for pages. Only guest-safe public pages are cached for
// offline use: a response is stored only when it shows no signed-in
// markers, so personal HTML is never kept. Static assets cache-first.
const CACHE = 'learn-to-drive-v4';
const STATIC = ['/css/learner.css', '/dist/img/logo.svg', '/learn/offline'];
const CACHEABLE_PAGES = ['/learn/practice', '/learn/library', '/learn/sign-flashcards', '/learn/offline-pack.json'];
self.addEventListener('install', event => {
  event.waitUntil(caches.open(CACHE).then(cache => cache.addAll(STATIC)).then(() => self.skipWaiting()));
});
self.addEventListener('activate', event => {
  event.waitUntil(caches.keys().then(keys => Promise.all(keys.filter(k => k !== CACHE).map(k => caches.delete(k)))).then(() => self.clients.claim()));
});
async function cacheIfGuestSafe(request, response) {
  if (!response.ok) return;
  // Clone for the cache before reading the body: cloning after the
  // page starts consuming the original throws "body already used",
  // which silently left every cacheable page uncached (found by the
  // 360/390 device-emulation audit, 25 Dec 2026).
  const forCache = response.clone();
  const text = await response.text();
  if (/Sign out|My account|demo-student|@example/.test(text)) return;
  const cache = await caches.open(CACHE);
  await cache.put(request.url, forCache);
}
self.addEventListener('fetch', event => {
  const { request } = event;
  if (request.method !== 'GET') return;
  const url = new URL(request.url);
  if (url.origin !== location.origin) return;
  if (request.mode === 'navigate' || CACHEABLE_PAGES.includes(url.pathname)) {
    event.respondWith(fetch(request).then(response => {
      if (CACHEABLE_PAGES.includes(url.pathname)) event.waitUntil(cacheIfGuestSafe(request, response.clone()));
      return response;
    }).catch(async () => (await caches.match(request)) || caches.match('/learn/offline')));
    return;
  }
  if (/\.(css|js|svg|png|jpg|jpeg|webp|woff2)$/.test(url.pathname)) {
    event.respondWith(caches.match(request).then(hit => hit || fetch(request).then(response => {
      const copy = response.clone();
      caches.open(CACHE).then(cache => cache.put(request, copy));
      return response;
    })));
  }
});

self.addEventListener('push', event => {
  let data = {};
  try { data = event.data ? event.data.json() : {}; } catch (e) { data = { body: event.data ? event.data.text() : '' }; }
  event.waitUntil(self.registration.showNotification(data.title || 'Learn to Drive', {
    body: data.body || '',
    icon: '/dist/img/logo.svg',
    data: { url: data.url || '/learn/notifications' }
  }));
});
self.addEventListener('notificationclick', event => {
  event.notification.close();
  const url = (event.notification.data && event.notification.data.url) || '/learn/notifications';
  event.waitUntil(clients.matchAll({ type: 'window', includeUncontrolled: true }).then(list => {
    for (const client of list) {
      if ('focus' in client) { client.navigate(url); return client.focus(); }
    }
    return clients.openWindow(url);
  }));
});
