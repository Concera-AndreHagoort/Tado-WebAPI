'use strict';
// Network-first app entry, no Cache Storage, no credential or API interception.
const appScope = new URL(self.registration?.scope || './', self.location.href || self.location.origin + '/sw.js');
const appPath = appScope.pathname.endsWith('/') ? appScope.pathname : appScope.pathname + '/';
self.addEventListener('install', event => event.waitUntil(self.skipWaiting()));
self.addEventListener('activate', event => event.waitUntil(self.clients.claim()));
self.addEventListener('fetch', event => {
    const request = event.request;
    const url = new URL(request.url);
    if (request.method !== 'GET' || request.mode !== 'navigate' || url.origin !== self.location.origin || url.search || ![appPath, appPath + 'app.html'].includes(url.pathname)) return;
    event.respondWith(fetch(request, {cache: 'no-store'}).catch(() => new Response(
        '<!doctype html><html lang="en"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Climate Gateway offline</title><h1>Climate Gateway is offline</h1><p>Connect to the gateway network and reload. Measurements and heating controls are unavailable offline.</p><p><a href="' + appPath.replace(/[&"<>]/g, c => ({'&':'&amp;','"':'&quot;','<':'&lt;','>':'&gt;'}[c])) + '">Retry</a></p></html>',
        {status: 503, headers: {'Content-Type': 'text/html; charset=utf-8', 'Cache-Control': 'no-store', 'Content-Security-Policy': "default-src 'none'; base-uri 'none'; frame-ancestors 'none'", 'X-Content-Type-Options': 'nosniff'}}
    )));
});
