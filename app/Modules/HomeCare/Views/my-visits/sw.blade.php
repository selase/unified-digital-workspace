// Keeps the caregiver page available without signal. Only the page shell is cached, never client records or door codes.
const CACHE = 'hc-my-visits-v1';
const PAGE = '/home-care/my-visits';

self.addEventListener('install', (event) => { self.skipWaiting(); });
self.addEventListener('activate', (event) => { event.waitUntil(self.clients.claim()); });
self.addEventListener('fetch', (event) => {
    const url = new URL(event.request.url);
    const isPage = url.pathname === PAGE || url.pathname.startsWith(PAGE + '/visits/');
    if (event.request.method !== 'GET' || !isPage) { return; }
    event.respondWith(
        fetch(event.request).then((response) => {
            if (url.pathname === PAGE) {
                const copy = response.clone();
                caches.open(CACHE).then((cache) => cache.put(PAGE, copy));
            }
            return response;
        }).catch(() => caches.match(PAGE))
    );
});
