/* Shell estático del portal. No cachea HTML de horarios, horas, perfil ni respuestas de la API. */
const CACHE = 'fintrax-portal-shell-v1';
const SHELL = [
  '/mi/offline.html',
  '/mi/css/portal.css',
  '/mi/manifest.webmanifest',
  '/mi/icons/icon-192.svg',
  '/mi/icons/icon-512.svg',
];

self.addEventListener('install', (event) => {
  event.waitUntil(
    caches.open(CACHE).then((cache) => cache.addAll(SHELL)).then(() => self.skipWaiting())
  );
});

self.addEventListener('activate', (event) => {
  event.waitUntil(
    caches.keys().then((keys) => Promise.all(
      keys.filter((key) => key.startsWith('fintrax-portal-shell-') && key !== CACHE).map((key) => caches.delete(key))
    )).then(() => self.clients.claim())
  );
});

self.addEventListener('fetch', (event) => {
  const url = new URL(event.request.url);
  if (event.request.method !== 'GET' || url.origin !== self.location.origin) {
    return;
  }

  if (!SHELL.includes(url.pathname)) {
    if (event.request.mode === 'navigate') {
      event.respondWith(
        fetch(event.request).catch(() => caches.match('/mi/offline.html'))
      );
    }
    return;
  }

  event.respondWith(
    caches.match(event.request).then((cached) => cached || fetch(event.request))
  );
});
