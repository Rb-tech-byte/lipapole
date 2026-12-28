const CACHE_NAME = 'lipa-cache-v4';

// Local core assets to pre-cache on install (avoid dynamic PHP/auth pages & cross-origin CDNs)
const PRECACHE_ASSETS = [
    './offline.html',
    './assets/css/global.css',
    './assets/css/components.css',
    './assets/css/main.css',
    './assets/js/core.js',
    './assets/js/realtime.js'
];

// Install Event
self.addEventListener('install', event => {
    event.waitUntil(
        caches.open(CACHE_NAME)
            .then(cache => {
                console.log('Lipa PWA: Pre-caching static assets');
                return cache.addAll(PRECACHE_ASSETS);
            })
            .then(() => self.skipWaiting())
    );
});

// Activate Event (clean up old caches)
self.addEventListener('activate', event => {
    event.waitUntil(
        caches.keys().then(cacheNames => {
            return Promise.all(
                cacheNames.map(cache => {
                    if (cache !== CACHE_NAME) {
                        console.log('Lipa PWA: Clearing old cache:', cache);
                        return caches.delete(cache);
                    }
                })
            );
        }).then(() => self.clients.claim())
    );
});

// Fetch Event (Advanced standard strategies)
self.addEventListener('fetch', event => {
    // Only handle GET requests
    if (event.request.method !== 'GET') return;

    const url = new URL(event.request.url);

    // Never intercept or cache cross-origin CDN requests
    if (url.origin !== self.location.origin) {
        return;
    }

    // Skip API, cron, auth, webhook, dynamic PHP, or settings sync calls from caching
    if (
        url.pathname.includes('/apis/') ||
        url.pathname.includes('/api/') ||
        url.pathname.includes('/webhook/') ||
        url.pathname.endsWith('.php') ||
        url.search.includes('action=')
    ) {
        return;
    }

    // Strategy 1: Network-Only for HTML/navigation requests (never cache authenticated/dynamic pages)
    const acceptHeader = event.request.headers.get('accept') || '';
    if (event.request.mode === 'navigate' || acceptHeader.includes('text/html')) {
        event.respondWith(
            fetch(event.request).catch(() => caches.match('./offline.html'))
        );
        return;
    }

    // Strategy 2: Stale-While-Revalidate/Cache-First for Static Assets (CSS, JS, Fonts, Images)
    const isStatic = (
        url.pathname.includes('/assets/') ||
        url.pathname.match(/\.(js|css|png|jpg|jpeg|gif|svg|ico|woff|woff2|ttf|eot)$/i)
    );

    if (isStatic) {
        event.respondWith(
            caches.match(event.request)
                .then(cachedResponse => {
                    if (cachedResponse) {
                        // Fetch in background to update cache (Stale-While-Revalidate)
                        fetch(event.request).then(networkResponse => {
                            if (networkResponse.status === 200) {
                                caches.open(CACHE_NAME).then(cache => cache.put(event.request, networkResponse));
                            }
                        }).catch(() => {});
                        return cachedResponse;
                    }
                    // Fallback to network
                    return fetch(event.request).then(networkResponse => {
                        if (networkResponse.status === 200) {
                            const clone = networkResponse.clone();
                            caches.open(CACHE_NAME).then(cache => cache.put(event.request, clone));
                        }
                        return networkResponse;
                    });
                })
        );
    }
});
