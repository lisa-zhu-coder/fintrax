/* Service Worker Fintrax Workforce — solo assets estáticos del terminal. No cachea API. */
const CACHE_PREFIX = 'fintrax-workforce-shell-';
const CACHE = CACHE_PREFIX + 'v11';
const ASSETS = [
  '/workforce/terminal',
  '/workforce/css/terminal.css',
  '/workforce/js/db.js',
  '/workforce/js/sync.js',
  '/workforce/js/terminal-app.js',
  '/workforce/manifest.webmanifest',
  '/workforce/apple-touch-icon.png',
  '/workforce/icons/icon-192.png',
  '/workforce/icons/icon-512.png',
  '/workforce/icons/icon-192.svg',
  '/workforce/icons/icon-512.svg',
  '/workforce/icons/fintrax-logo.svg',
];
const TERMINAL_PATHS = new Set(ASSETS);

self.addEventListener('install', (event) => {
  event.waitUntil(
    caches.open(CACHE).then((cache) => cache.addAll(ASSETS)).then(() => self.skipWaiting())
  );
});

self.addEventListener('activate', (event) => {
  event.waitUntil(
    caches.keys().then((keys) =>
      Promise.all(keys.filter((key) => key.startsWith(CACHE_PREFIX) && key !== CACHE)
        .map((key) => caches.delete(key)))
    ).then(() => self.clients.claim())
  );
});

self.addEventListener('fetch', (event) => {
  const url = new URL(event.request.url);
  // El backoffice y la API siempre van a la red, aunque estén bajo /workforce/.
  if (event.request.method !== 'GET' || url.origin !== self.location.origin ||
      !TERMINAL_PATHS.has(url.pathname)) return;

  event.respondWith(
    caches.match(event.request, { cacheName: CACHE }).then((cached) => {
      const network = fetch(event.request).then((res) => {
        if (res.ok) {
          const copy = res.clone();
          caches.open(CACHE).then((c) => c.put(event.request, copy));
        }
        return res;
      }).catch(() => cached);
      return cached || network;
    })
  );
});
