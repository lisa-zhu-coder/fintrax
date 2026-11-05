/* Service Worker Fintrax Workforce — solo assets estáticos del terminal. No cachea API. */
const CACHE = 'fintrax-workforce-shell-v7';
const ASSETS = [
  '/workforce/terminal',
  '/workforce/css/terminal.css',
  '/workforce/js/db.js',
  '/workforce/js/sync.js',
  '/workforce/js/terminal-app.js',
  '/workforce/manifest.webmanifest',
  '/workforce/icons/icon-192.svg',
  '/workforce/icons/icon-512.svg',
  '/workforce/icons/fintrax-logo.svg',
];

self.addEventListener('install', (event) => {
  event.waitUntil(
    caches.open(CACHE).then((cache) => cache.addAll(ASSETS)).then(() => self.skipWaiting())
  );
});

self.addEventListener('activate', (event) => {
  event.waitUntil(
    caches.keys().then((keys) =>
      Promise.all(keys.filter((k) => k !== CACHE).map((k) => caches.delete(k)))
    ).then(() => self.clients.claim())
  );
});

self.addEventListener('fetch', (event) => {
  const url = new URL(event.request.url);
  if (url.pathname.startsWith('/api/')) {
    return; // red directa; nunca cachear fichajes
  }
  if (event.request.method !== 'GET') return;

  event.respondWith(
    caches.match(event.request).then((cached) => {
      const network = fetch(event.request).then((res) => {
        if (res.ok && url.pathname.startsWith('/workforce/')) {
          const copy = res.clone();
          caches.open(CACHE).then((c) => c.put(event.request, copy));
        }
        return res;
      }).catch(() => cached);
      return cached || network;
    })
  );
});
