(rl => { if (rl) {

	const WORKER = './?PushNotificationsWorker';

	const urlKey = b64 => {
		const s = atob((b64 + '='.repeat((4 - b64.length % 4) % 4)).replace(/-/g, '+').replace(/_/g, '/'));
		return Uint8Array.from(s, c => c.charCodeAt(0));
	};

	const sameKey = (sub, key) => {
		const mine = sub?.options?.applicationServerKey;
		if (!mine) return true;                        // the browser does not say: assume it is ours
		const a = new Uint8Array(mine), b = urlKey(key);
		return a.length === b.length && a.every((v, i) => v === b[i]);
	};

	// Settings → Notifications: this device gets the notifications of the open mailbox, or not
	class PushNotificationsSettings
	{
		constructor()
		{
			this.state = ko.observable('loading');     // loading | unsupported | ios | off | ready
			this.on = ko.observable(false);
			this.busy = ko.observable(false);
			this.notBusy = ko.computed(() => !this.busy());
			this.message = ko.observable('');
			this.error = ko.observable(false);
			this.mailbox = ko.observable('');
			this.on.subscribe(value => this.loaded && !this.busy() && (value ? this.enable() : this.disable()));
		}

		say(key, error, extra) {
			this.error(!!error);
			this.message(key ? rl.i18n('PUSH_NOTIFICATIONS/' + key) + (extra ? ' (' + extra + ')' : '') : '');
		}

		back() { this.loaded = false; this.on(!this.on()); this.loaded = true; }

		async onShow()
		{
			this.loaded = false;
			this.say('');
			const ios = /iPad|iPhone|iPod/.test(navigator.userAgent) || (navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1);
			if (!('serviceWorker' in navigator) || !('PushManager' in window) || !('Notification' in window)) {
				// on iPhone the notifications work only from the app added to the home screen
				this.state(ios && !navigator.standalone ? 'ios' : 'unsupported');
				return;
			}
			try {
				this.reg = await navigator.serviceWorker.register(WORKER, { scope: './' });
				await navigator.serviceWorker.ready;
				this.sub = await this.reg.pushManager.getSubscription();
			} catch (e) {
				console.log('Push notifications:', e);
				this.state('unsupported');
				return;
			}
			rl.pluginRemoteRequest((iError, oData) => {
				const r = oData?.Result || {};
				this.key = r.key;
				this.mailbox(r.mailbox || '');
				this.state(iError || !r.available ? 'off' : 'ready');
				this.on(!!r.subscribed);
				this.loaded = true;
			}, 'PushNotificationsStatus', { endpoint: this.sub?.endpoint || '' });
		}

		async enable()
		{
			this.busy(true);
			this.say('');
			try {
				if (await Notification.requestPermission() !== 'granted') {
					this.busy(false);
					this.say('DENIED', true);
					return this.back();
				}
				// a subscription made for another server key (an earlier service) cannot be reused
				if (this.sub && !sameKey(this.sub, this.key)) {
					await this.sub.unsubscribe();
					this.sub = null;
				}
				this.sub = this.sub || await this.reg.pushManager.subscribe({ userVisibleOnly: true, applicationServerKey: urlKey(this.key) });
			} catch (e) {
				console.log('Push notifications:', e);
				this.busy(false);
				this.say('FAILED', true);
				return this.back();
			}
			rl.pluginRemoteRequest((iError, oData) => {
				const r = oData?.Result;
				this.busy(false);
				if (iError || !r || r.error) {
					this.say(r?.error === 'no_metadata' ? 'NO_METADATA' : 'FAILED', true);
					return this.back();
				}
				this.say(r.test_sent ? 'ON' : 'ON_NO_TEST', !r.test_sent, r.test_error);
				dispatchEvent(new CustomEvent('push-notifications', { detail: { on: true, mailbox: this.mailbox() } }));
			}, 'PushNotificationsSubscribe', {
				subscription: this.sub.toJSON(),
				url: location.href,
				lang: document.documentElement.lang || 'en'
			});
		}

		disable()
		{
			this.busy(true);
			// the browser's subscription stays: it may serve the other mailboxes of this device
			rl.pluginRemoteRequest(() => {
				this.busy(false);
				this.say('OFF');
				dispatchEvent(new CustomEvent('push-notifications', { detail: { on: false, mailbox: this.mailbox() } }));
			}, 'PushNotificationsUnsubscribe', { endpoint: this.sub?.endpoint || '' });
		}
	}

	rl.settings.get('PushNotifications')
		&& rl.addSettingsViewModel(PushNotificationsSettings, 'PushNotificationsSettingsTab', 'PUSH_NOTIFICATIONS/TAB', 'push-notifications');

}})(window.rl);
