// Network-first for pages. Only guest-safe public pages are cached for
// offline use: a response is stored only when it shows no signed-in
// markers, so personal HTML is never kept. Static assets cache-first.
const CACHE = 'learn-to-drive-v2';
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
  const text = await response.clone().text();
  if (/Sign out|My account|demo-student|@example/.test(text)) return;
  const cache = await caches.open(CACHE);
  await cache.put(request, response.clone());
}
self.addEventListener('fetch', event => {
  const { request } = event;
  if (request.method !== 'GET') return;
  const url = new URL(request.url);
  if (url.origin !== location.origin) return;
  if (request.mode === 'navigate' || CACHEABLE_PAGES.includes(url.pathname)) {
    event.respondWith(fetch(request).then(response => {
      if (CACHEABLE_PAGES.includes(url.pathname)) event.waitUntil(cacheIfGuestSafe(request, response));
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
