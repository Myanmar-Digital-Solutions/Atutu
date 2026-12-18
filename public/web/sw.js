/*
 * Atutu service worker — app shell plus read-only public catalogue cache.
 *
 * The worker is registered from /web, so its scope is /web, but it still sees
 * every request the shell makes — including the /api ones — because scope
 * decides which pages a worker controls, not which requests it is handed. What
 * it cannot know is where the app sits: this box serves Atutu from /Atutu as
 * well as from a domain root, so every prefix below is built from the script's
 * own URL rather than written as an absolute /api path.
 */
const SHELL_CACHE = 'atutu-shell-v203';
const API_CACHE = 'atutu-api-v1';

// This script sits at <app>/web/sw.js, so peeling it back names the app root.
const APP_BASE = self.location.pathname.replace(/\/web\/sw\.js$/, '');
const SHELL_ROOT = `${APP_BASE}/web/`;
const API_ROOT = `${APP_BASE}/api/`;

// Catalogue paths, matched against whatever follows API_ROOT. The shell calls
// /api/<path> and /api/v1/<path> is the same route table, so both spellings are
// accepted; every path listed here is a GET route with no auth middleware, so
// one member's cached copy is never another member's private payload.
const PUBLIC_API_PATHS = /^(v1\/)?(weather|public-services|markets|market|prices|currencies|donation-campaigns|stays|events|dining|cinema|tours|wellness|mingalarpar\/market|job-shares\/)/;
const SHELL_ASSETS = [
    './',
    './index.html',
    './boot-guard.js?v=20261120-bootguard',
    './vendor/leaflet/leaflet.css?v=1.9.4',
    './vendor/leaflet/leaflet.js?v=1.9.4',
    './styles.css?v=20261218-callpath',
    './hire.css?v=20261107-earnings',
    './qrcode.js?v=20261107-moments',
    './vendor/jsqr/jsQR.min.js?v=1.4.0-atutu1',
    './app.js?v=20261218-callpath',
    './map-basemap.js?v=20261125-osm',
    './icons/icon-192.png',
    './icons/icon-512.png',
    './icons/icon-maskable-192.png',
    './icons/icon-maskable-512.png',
    './icons/apple-touch-icon.png',
];

self.addEventListener('install', (event) => {
    event.waitUntil(
        caches.open(SHELL_CACHE)
            .then((cache) => cache.addAll(SHELL_ASSETS))
            .then(() => self.skipWaiting()),
    );
});

self.addEventListener('activate', (event) => {
    event.waitUntil(
        caches.keys()
            .then((keys) => Promise.all(
                keys.filter((key) => key !== SHELL_CACHE && key !== API_CACHE).map((key) => caches.delete(key)),
            ))
            .then(() => self.clients.claim()),
    );
});

self.addEventListener('message', (event) => {
    if (event.data === 'SKIP_WAITING') self.skipWaiting();
});

function parseTarget(value) {
    if (!value) return null;
    if (typeof value === 'object') return value;
    try {
        return JSON.parse(value);
    } catch (error) {
        return null;
    }
}

self.addEventListener('push', (event) => {
    event.waitUntil((async () => {
        let payload = {};
        try {
            payload = event.data ? event.data.json() : {};
        } catch (error) {
            payload = {};
        }
        const notification = payload.notification || {};
        const data = payload.data || {};
        const title = notification.title || data.title || 'Atutu';
        const target = parseTarget(data.target) || (data.screen
            ? { screen: data.screen, params: data }
            : null);

        // An open, visible tab gets the same fact over the realtime socket and
        // paints its own banner, so a second one here would be a duplicate.
        const clients = await self.clients.matchAll({ type: 'window', includeUncontrolled: true });
        if (clients.some((client) => client.visibilityState === 'visible')) return;

        const options = {
            body: notification.body || data.body || '',
            icon: './icons/icon-192.png',
            badge: './icons/icon-192.png',
            tag: data.tag || `atutu-notification-${data.notification_id || title}`,
            data: {
                url: data.url || './',
                target,
            },
        };
        await self.registration.showNotification(title, options);
    })());
});

self.addEventListener('notificationclick', (event) => {
    const data = (event.notification && event.notification.data) || {};
    if (event.notification) event.notification.close();

    event.waitUntil((async () => {
        const scope = self.registration.scope;
        const clientList = await self.clients.matchAll({ type: 'window', includeUncontrolled: true });
        const existing = clientList.find((client) => client.url.startsWith(scope));

        if (existing) {
            await existing.focus();
            existing.postMessage({ type: 'NOTIFICATION_CLICK', target: data.target || null });
            return;
        }

        const base = (data.url || './').split('#')[0];
        const deepLink = data.target
            ? `${base}${base.includes('?') ? '&' : '?'}notif_target=${encodeURIComponent(JSON.stringify(data.target))}`
            : base;

        await self.clients.openWindow(deepLink);
    })());
});

function isApiRequest(url) {
    const path = url.pathname;

    return path.startsWith(API_ROOT)
        || path.startsWith(`${APP_BASE}/sanctum`)
        || path.startsWith(`${APP_BASE}/broadcasting/`)
        || path.startsWith(`${APP_BASE}/back-office/`)
        || /\/manifest\.webmanifest$/.test(path);
}

function isPublicApiRequest(url) {
    if (!url.pathname.startsWith(API_ROOT)) return false;

    return PUBLIC_API_PATHS.test(url.pathname.slice(API_ROOT.length));
}

/**
 * Catalogue responses are ETag-validated server responses, so showing the
 * cached copy immediately and refreshing in the background keeps tabs fast
 * offline without risking stale member-only data (those paths are excluded).
 */
async function staleWhileRevalidate(request) {
    const cache = await caches.open(API_CACHE);
    const cached = await cache.match(request);
    const network = fetch(request)
        .then((response) => {
            if (response && response.ok) cache.put(request, response.clone());
            return response;
        })
        .catch((error) => {
            if (cached) return cached;
            throw error;
        });
    return cached || network;
}

async function networkFirst(request) {
    const cache = await caches.open(SHELL_CACHE);
    try {
        // Bypass the browser HTTP cache so a fresh shell (with matching asset
        // versions) is always picked up instead of a stale index.html.
        const response = await fetch(request, { cache: 'no-store' });
        if (response && response.ok) {
            cache.put('./index.html', response.clone());
        }
        return response;
    } catch (error) {
        const cached = await cache.match('./index.html') || await cache.match('./');
        // A rejected respondWith promise shows in the page console as an
        // uncaught error; an errored response is the same signal the browser
        // gives with no service worker installed.
        return cached || Response.error();
    }
}

async function networkFirstAsset(request) {
    const cache = await caches.open(SHELL_CACHE);
    try {
        const response = await fetch(request);
        if (response && response.ok) cache.put(request, response.clone());
        return response;
    } catch (error) {
        const cached = await cache.match(request);
        return cached || Response.error();
    }
}

self.addEventListener('fetch', (event) => {
    const { request } = event;

    if (request.method !== 'GET') return;

    const url = new URL(request.url);
    if (url.origin !== self.location.origin) return;
    if (isPublicApiRequest(url)) {
        event.respondWith(staleWhileRevalidate(request));
        return;
    }
    if (isApiRequest(url)) return;
    // Anything else outside the shell directory — a signed media URL, another
    // app on this Apache origin — must not be filed into the shell cache, which
    // is version-keyed and replayed offline. Let the browser handle it.
    if (!url.pathname.startsWith(SHELL_ROOT)) return;
    if (request.headers.has('range')) return;

    if (request.mode === 'navigate') {
        event.respondWith(networkFirst(request));
        return;
    }

    event.respondWith(networkFirstAsset(request));
});
