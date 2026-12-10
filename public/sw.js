// =====================================================
// sw.js — Service Worker (Cache + Offline)
// Ruya Platform v1.0
// =====================================================
'use strict';

const CACHE_NAME   = 'ruya-v1';
const OFFLINE_URL  = '/offline.html';

// Static assets to pre-cache
const PRECACHE = [
    '/',
    '/css/style.css',
    '/js/app.js',
    OFFLINE_URL,
];

// ---- Install ----
self.addEventListener('install', event => {
    event.waitUntil(
        caches.open(CACHE_NAME)
            .then(cache => cache.addAll(PRECACHE))
            .then(() => self.skipWaiting())
    );
});

// ---- Activate ----
self.addEventListener('activate', event => {
    event.waitUntil(
        caches.keys().then(keys =>
            Promise.all(
                keys.filter(k => k !== CACHE_NAME).map(k => caches.delete(k))
            )
        ).then(() => self.clients.claim())
    );
});

// ---- Fetch Strategy ----
self.addEventListener('fetch', event => {
    const { request } = event;
    const url = new URL(request.url);

    // Skip non-GET, cross-origin, API calls
    if (request.method !== 'GET') return;
    if (url.origin !== location.origin) return;
    if (url.pathname.startsWith('/api/')) return;
    if (url.pathname.startsWith('/admin_page')) return;

    // Static assets: Cache First
    if (
        url.pathname.startsWith('/css/') ||
        url.pathname.startsWith('/js/')  ||
        url.pathname.startsWith('/assets/')
    ) {
        event.respondWith(
            caches.match(request).then(cached => cached || fetchAndCache(request))
        );
        return;
    }

    // HTML pages: Network First, fallback to cache, then offline
    event.respondWith(
        fetch(request)
            .then(response => {
                if (response.ok) {
                    const clone = response.clone();
                    caches.open(CACHE_NAME).then(cache => cache.put(request, clone));
                }
                return response;
            })
            .catch(() =>
                caches.match(request).then(cached => cached || caches.match(OFFLINE_URL))
            )
    );
});

async function fetchAndCache(request) {
    const response = await fetch(request);
    if (response.ok) {
        const cache = await caches.open(CACHE_NAME);
        cache.put(request, response.clone());
    }
    return response;
}

// ---- Push Notifications (future) ----
self.addEventListener('push', event => {
    if (!event.data) return;
    const data = event.data.json();
    event.waitUntil(
        self.registration.showNotification(data.title || 'رؤية', {
            body:    data.body    || '',
            icon:    data.icon    || '/assets/icon-192.png',
            badge:   '/assets/badge-72.png',
            dir:     'rtl',
            lang:    'ar',
            data:    { url: data.url || '/' },
        })
    );
});

self.addEventListener('notificationclick', event => {
    event.notification.close();
    const url = event.notification.data?.url || '/';
    event.waitUntil(clients.openWindow(url));
});
