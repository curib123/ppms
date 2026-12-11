'use strict';

const cacheName = 'ppms-offline-production-v2';
const scope = new URL(self.registration.scope);
const shell = new URL('offline-production.html', scope);
const worksheet = new URL('offline-worksheet.html', scope);
const artwork = new Set(['letterhead.png', 'peanut-kisses.png'].map(name => new URL('assets/images/' + name, scope).href));
const optionalArtwork = new URL('assets/images/pi-flow-diagram.png', scope).href;
const worksheetAssets = [
    'assets/vendor/bootstrap.min.css', 'assets/vendor/tom-select.bootstrap5.min.css',
    'assets/ppm.css', 'assets/record-worksheet.css', 'assets/sheet.css',
    'assets/vendor/tom-select.complete.min.js', 'assets/ui.js', 'assets/document.js',
];
const staticUrls = new Set([
    shell.href, worksheet.href, ...worksheetAssets.map(path => new URL(path, scope).href),
    ...artwork,
    ...['assets/offline-production.js', 'assets/offline-vault.js'].map(path => new URL(path, scope).href),
]);

self.addEventListener('install', event => {
    event.waitUntil((async () => {
        const cache = await caches.open(cacheName);
        await cache.addAll([...staticUrls].map(url => new Request(url, {cache: 'reload'})));
        // The private product sheet drawing is present only on installations that use it.
        await cache.add(new Request(optionalArtwork, {cache: 'reload'})).catch(() => {});
        await self.skipWaiting();
    })());
});

self.addEventListener('activate', event => {
    event.waitUntil((async () => {
        for (const name of await caches.keys()) {
            if (name.startsWith('ppms-offline-production-') && name !== cacheName) await caches.delete(name);
        }
        await self.clients.claim();
    })());
});

self.addEventListener('fetch', event => {
    const request = event.request;
    if (request.method !== 'GET') return;
    const url = new URL(request.url);
    if (url.origin !== scope.origin || !url.pathname.startsWith(scope.pathname)) return;
    const path = url.pathname.slice(scope.pathname.length).replace(/^index\.php\/?/, '').replace(/\/$/, '');
    const staticUrl = new URL(url.pathname, url.origin).href;
    const cachedAsset = staticUrls.has(staticUrl) && (staticUrl === shell.href || staticUrl === worksheet.href
        || artwork.has(staticUrl) || url.searchParams.has('ppms-offline'));
    if (cachedAsset || staticUrl === optionalArtwork) {
        event.respondWith((async () => (await (await caches.open(cacheName)).match(staticUrl)) ?? fetch(request))());
        return;
    }
    if (request.mode !== 'navigate' || !/^(?:|login|production(?:\/(?:new|record)\/[^/]+)?)$/.test(path)) return;
    event.respondWith((async () => {
        try {
            const response = await fetch(request, {signal: AbortSignal.timeout(5000)});
            if (response.status < 500) return response;
        } catch {
            // A maintenance page or a stopped server both use the public offline shell.
        }
        return Response.redirect(shell.href, 302);
    })());
});
