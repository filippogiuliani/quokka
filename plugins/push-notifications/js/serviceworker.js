// The webmail's service worker (served by the push-notifications plugin at ./?PushNotificationsWorker):
// - push: the notifications of new emails, also with the webmail closed;
// - notificationclick / close: SnappyMail's own notifications, shown while the webmail is open, tell the page.
'use strict';

self.addEventListener('install', () => self.skipWaiting());
self.addEventListener('activate', event => event.waitUntil(self.clients.claim()));
self.addEventListener('message', event => { self.client = event.source; });

self.addEventListener('push', event => {
	let data = {};
	try { data = event.data ? event.data.json() : {}; } catch (e) { data = { body: event.data ? event.data.text() : '' }; }
	event.waitUntil(self.registration.showNotification(data.title || '', {
		body: data.body || '',
		tag: data.tag || undefined,
		renotify: !!data.tag,
		icon: data.icon || undefined,
		badge: data.badge || undefined,
		data: { url: data.url || self.registration.scope, push: true }
	}));
});

self.addEventListener('notificationclick', event => {
	event.notification.close();
	const data = event.notification.data || {};
	if (!data.push) {
		// shown by the page: the page knows which email to open
		self.client && self.client.postMessage(JSON.stringify({ data, action: event.type }));
		return;
	}
	event.waitUntil((async () => {
		// the webmail already open: take it to that email, else open it there
		const url = data.url || self.registration.scope,
			wins = await self.clients.matchAll({ type: 'window', includeUncontrolled: true }),
			open = wins.find(w => w.url.startsWith(self.registration.scope));
		if (open) {
			try {
				const moved = 'navigate' in open ? await open.navigate(url) : null;
				return (moved || open).focus();
			} catch (e) { /* not ours to move: a new one */ }
		}
		return self.clients.openWindow(url);
	})());
});

self.addEventListener('notificationclose', event => {
	const data = event.notification.data || {};
	!data.push && self.client && self.client.postMessage(JSON.stringify({ data, action: event.type }));
});
