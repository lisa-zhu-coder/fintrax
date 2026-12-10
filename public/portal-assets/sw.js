/* Shell estático del portal. No cachea HTML de horarios, horas, perfil ni respuestas de la API. */
const CACHE = 'fintrax-portal-shell-v30';
const SHELL = [
  '/mi/offline.html',
  '/mi/css/portal.css',
  '/mi/manifest.webmanifest',
  '/mi/icons/icon-192.png',
  '/mi/icons/icon-512.png',
  '/mi/icons/icon-maskable-512.png',
  '/mi/icons/apple-touch-icon.png',
  '/mi/apple-touch-icon.png',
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
  if (url.origin !== self.location.origin || event.request.method !== 'GET') {
    return;
  }
  if (url.pathname === '/mi/sw.js' || url.pathname.startsWith('/mi/pin') || url.pathname.startsWith('/mi/perfil/solicitudes') || url.pathname.startsWith('/mi/perfil/aprobaciones')) {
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
    fetch(event.request).then((response) => {
      const copy = response.clone();
      caches.open(CACHE).then((cache) => cache.put(event.request, copy));
      return response;
    }).catch(() => caches.match(event.request, { ignoreSearch: true }))
  );
});
