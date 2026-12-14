/* GwiGwi Console service worker (__VER__): bisa di-install sebagai aplikasi, notifikasi, halaman offline sederhana. */
var CACHE = 'gwpc-__VER__';
var OFFLINE = '<!doctype html><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Offline</title><body style="font:16px system-ui;padding:40vh 24px;text-align:center;color:#4B5563;background:#F6F7F9">Tidak ada koneksi internet.<br><br><button onclick="location.reload()" style="font:inherit;padding:12px 20px;border-radius:12px;border:1px solid #E5E7EB;background:#fff">Coba lagi</button></body>';

self.addEventListener('install', function () { self.skipWaiting(); });
self.addEventListener('activate', function (e) {
	e.waitUntil(caches.keys().then(function (keys) {
		return Promise.all(keys.filter(function (k) { return k.indexOf('gwpc-') === 0 && k !== CACHE; }).map(function (k) { return caches.delete(k); }));
	}).then(function () { return self.clients.claim(); }));
});

// Hanya halaman aplikasi yang ditangani (selalu dari jaringan, tidak pernah disimpan: datanya pribadi).
self.addEventListener('fetch', function (e) {
	if (e.request.mode !== 'navigate') { return; }
	e.respondWith(fetch(e.request).catch(function () {
		return new Response(OFFLINE, { headers: { 'Content-Type': 'text/html; charset=utf-8' } });
	}));
});

self.addEventListener('notificationclick', function (e) {
	e.notification.close();
	var url = (e.notification.data && e.notification.data.url) || self.registration.scope;
	e.waitUntil(self.clients.matchAll({ type: 'window' }).then(function (list) {
		if (list.length) {
			var c = list[0];
			return (c.navigate ? c.navigate(url) : Promise.resolve(c)).then(function (w) { return (w || c).focus(); });
		}
		return self.clients.openWindow(url);
	}));
});
