(rl => { if (rl) {

	// The sender's picture in an open email (avatars plugin): inside Quokka's round badge in place of the initial when
	// there is one; when there is none (a 404) the badge keeps the initial and no broken image shows
	const senderPic = (img, ok) => {
		const badge = img.closest('#V-MailMessageView')?.querySelector('.quokka-sender-avatar');
		if (!badge) return;
		if (ok && img.naturalWidth) {
			badge.style.backgroundImage = `url("${img.currentSrc || img.src}")`;
			badge.classList.add('has-picture');
		} else {
			badge.style.backgroundImage = '';
			badge.classList.remove('has-picture');
		}
	};
	document.addEventListener('load', e => e.target.matches?.('#V-MailMessageView img.fromPic') && senderPic(e.target, true), true);
	document.addEventListener('error', e => e.target.matches?.('#V-MailMessageView img.fromPic') && senderPic(e.target, false), true);

	// A tap on a notification of new email: ?quokka-account=<mailbox>#/mailbox/INBOX/m<uid> (worker/push.py).
	// In another of the person's mailboxes: switch to it, then the same address without the parameter opens the email.
	const openAccount = new URLSearchParams(location.search).get('quokka-account');
	if (openAccount) {
		const clean = location.pathname + location.hash;
		const wait = setInterval(() => {
			if (!rl.settings?.get?.('Auth')) return;          // not signed in yet
			clearInterval(wait);
			rl.pluginRemoteRequest((iError, oData) => {
				if (!iError && oData?.Result?.switched) {
					location.replace(clean);
				} else {
					history.replaceState(null, '', clean);
				}
			}, 'QuokkaOpenAccount', { email: openAccount });
		}, 200);
		setTimeout(() => clearInterval(wait), 30000);
	}

	// This device gets the push notifications of a mailbox: remembered, so the page does not show a second one
	const pushFlag = (on, mailbox) => {
		try {
			const key = 'quokka.push.' + String(mailbox || '').toLowerCase();
			on ? localStorage.setItem(key, '1') : localStorage.removeItem(key);
		} catch (e) { /* storage off: at worst two notifications */ }
	};

	// the push-notifications plugin's switch (Settings → Notifications with your own Dovecot)
	addEventListener('push-notifications', e => pushFlag(!!e.detail?.on, e.detail?.mailbox));

	// At every start: does this device get this mailbox's push notifications? Then the page shows none of its own,
	// or the same email would notify twice (closed: the push one; then again when Quokka opens)
	(() => {
		if (!('serviceWorker' in navigator) || !('PushManager' in window) || window.Notification?.permission !== 'granted') return;
		const wait = setInterval(async () => {
			if (!rl.settings?.get?.('Auth')) return;
			clearInterval(wait);
			try {
				const reg = await navigator.serviceWorker.getRegistration('./');
				const sub = reg && await reg.pushManager.getSubscription();
				if (!sub) return pushFlag(false, rl.settings.get('Email'));
				// with your own Dovecot the push-notifications plugin sends them (Settings → Notifications is its own)
				rl.pluginRemoteRequest((iError, oData) => {
					const r = oData?.Result;
					!iError && r?.available && pushFlag(!!r.subscribed, r.mailbox);
				}, rl.settings.get('PushNotifications') ? 'PushNotificationsStatus' : 'QuokkaPushStatus', { endpoint: sub.endpoint });
			} catch (e) { /* no service worker yet: nothing to check */ }
		}, 300);
		setTimeout(() => clearInterval(wait), 30000);
	})();

	// Settings → Family apps: Kooka and Pelican through Wombat, for whoever signed in with Pocket ID (nothing to paste)
	class QuokkaAppsSettings
	{
		constructor()
		{
			this.state = ko.observable('loading');   // loading | off | no_pocket_id | unknown | no_family | down | ok
			this.name = ko.observable('');
			this.families = ko.observableArray([]);
			this.family = ko.observable(0);
			this.kooka = ko.observable(false);
			this.pelican = ko.observable(false);
			this.onText = rl.i18n('QUOKKA_EXTRAS/APP_ON');
			this.offText = rl.i18n('QUOKKA_EXTRAS/APP_OFF');
			this.hello = ko.computed(() => rl.i18n('QUOKKA_EXTRAS/APPS_HELLO', { NAME: this.name() }));
			this.stateText = ko.computed(() => rl.i18n('QUOKKA_EXTRAS/STATE_' + this.state().toUpperCase()));
			this.saving = ko.observable(false);
			this.message = ko.observable('');
			this.error = ko.observable(false);
			this.loading = false;
			this.family.subscribe(id => {
				if (this.loading || !id) return;
				this.saving(true);
				rl.pluginRemoteRequest((iError, oData) => {
					this.saving(false);
					const r = oData?.Result;
					this.error(!!(iError || r?.error));
					this.message(this.error() ? rl.i18n('QUOKKA_EXTRAS/NOT_SAVED') : rl.i18n('QUOKKA_EXTRAS/SAVED'));
					this.load();
				}, 'QuokkaExtrasSave', { family: id });
			});
		}

		load(fresh)
		{
			rl.pluginRemoteRequest((iError, oData) => {
				const r = oData?.Result;
				this.saving(false);
				if (iError || !r) {
					this.state('down');
					return;
				}
				this.loading = true;
				this.state(r.state);
				this.name(r.name || '');
				this.families(r.families || []);
				this.family(r.family || 0);
				this.kooka(!!r.kooka);
				this.pelican(!!r.pelican);
				this.loading = false;
			}, 'QuokkaExtrasGet', { fresh: !!fresh });
		}

		onShow()
		{
			this.message('');
			this.load();
		}

		refresh()
		{
			this.message('');
			this.saving(true);
			this.load(true);
		}
	}

	// Settings → Notifications: one switch per mailbox and device; every new email of the inbox, at once, also with
	// Quokka closed (the worker reads the mailboxes and sends them). Turning it on sends a first one: proof it works.
	class QuokkaPushSettings
	{
		constructor()
		{
			this.state = ko.observable('loading');     // loading | unsupported | ios | off | not_watched | ready
			this.on = ko.observable(false);
			this.busy = ko.observable(false);
			this.notBusy = ko.computed(() => !this.busy());
			this.message = ko.observable('');
			this.error = ko.observable(false);
			this.checkedAt = ko.observable(null);
			this.checkedText = ko.computed(() => {
				const at = this.checkedAt();
				if (!at) return rl.i18n('QUOKKA_EXTRAS/PUSH_NOT_CHECKED');
				const s = Math.max(0, Math.round((Date.now() - new Date(at)) / 1000));
				const ago = s < 90 ? rl.i18n('QUOKKA_EXTRAS/PUSH_SECONDS', { N: s }) : rl.i18n('QUOKKA_EXTRAS/PUSH_MINUTES', { N: Math.round(s / 60) });
				return rl.i18n('QUOKKA_EXTRAS/PUSH_CHECKED', { AGO: ago });
			});
			this.on.subscribe(value => this.loaded && !this.busy() && (value ? this.enable() : this.disable()));
		}

		say(key, error) { this.error(!!error); this.message(key ? rl.i18n('QUOKKA_EXTRAS/' + key) : ''); }

		call(action, params, done)
		{
			rl.pluginRemoteRequest((iError, oData) => {
				const r = oData?.Result;
				if (iError || !r || r.error) {
					this.busy(false);
					this.say(r?.error === 'not_watched' ? 'PUSH_NOT_WATCHED' : 'PUSH_FAILED', true);
					this.loaded = false; this.on(!this.on()); this.loaded = true;     // back as it was
				} else {
					done(r);
				}
			}, action, params);
		}

		async onShow()
		{
			this.loaded = false;
			this.say('');
			const ios = /iPad|iPhone|iPod/.test(navigator.userAgent) || (navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1);
			if (!('serviceWorker' in navigator) || !('PushManager' in window) || !('Notification' in window)) {
				// on iPhone the notifications work only from the app on the home screen
				this.state(ios && !navigator.standalone ? 'ios' : 'unsupported');
				return;
			}
			let endpoint = '';
			try {
				this.reg = await navigator.serviceWorker.register('./quokka-sw.js', { scope: './' });
				await navigator.serviceWorker.ready;
				this.sub = await this.reg.pushManager.getSubscription();
				endpoint = this.sub?.endpoint || '';
			} catch (e) {
				console.log('Quokka notifications:', e);
				this.state('unsupported');
				return;
			}
			rl.pluginRemoteRequest((iError, oData) => {
				const r = oData?.Result || {};
				this.mailbox = r.mailbox || '';
				this.key = r.key;
				this.state(iError || !r.available ? 'off' : r.watched ? 'ready' : 'not_watched');
				this.on(!!r.subscribed);
				this.checkedAt(r.checked_at || null);
				r.available && pushFlag(!!r.subscribed, r.mailbox);
				this.loaded = true;
			}, 'QuokkaPushStatus', { endpoint });
		}

		static urlKey(b64)
		{
			const s = atob((b64 + '='.repeat((4 - b64.length % 4) % 4)).replace(/-/g, '+').replace(/_/g, '/'));
			return Uint8Array.from(s, c => c.charCodeAt(0));
		}

		async enable()
		{
			this.busy(true);
			this.say('');
			try {
				if (await Notification.requestPermission() !== 'granted') {
					this.busy(false);
					this.say('PUSH_DENIED', true);
					this.loaded = false; this.on(false); this.loaded = true;
					return;
				}
				this.sub = await this.reg.pushManager.getSubscription()
					|| await this.reg.pushManager.subscribe({ userVisibleOnly: true, applicationServerKey: QuokkaPushSettings.urlKey(this.key) });
			} catch (e) {
				console.log('Quokka notifications:', e);
				this.busy(false);
				this.say('PUSH_FAILED', true);
				this.loaded = false; this.on(false); this.loaded = true;
				return;
			}
			this.call('QuokkaPushSubscribe', { subscription: this.sub.toJSON(), lang: document.documentElement.lang || 'it' }, r => {
				this.busy(false);
				pushFlag(true, this.mailbox);
				this.say(r.test_sent ? 'PUSH_ON' : 'PUSH_ON_NO_TEST', !r.test_sent);
				r.test_error && this.message(this.message() + ' (' + r.test_error + ')');   // what the push service said
			});
		}

		disable()
		{
			this.busy(true);
			// the browser's subscription stays: it may serve the other mailboxes of this device
			this.call('QuokkaPushUnsubscribe', { endpoint: this.sub?.endpoint || '' }, () => {
				this.busy(false);
				pushFlag(false, this.mailbox);
				this.say('PUSH_OFF');
			});
		}
	}

	// Settings → Categories: which of the worker's categories this person sees
	class QuokkaCategoriesSettings
	{
		constructor()
		{
			const cats = rl.quokkaCategories;
			this.message = ko.observable('');
			this.error = ko.observable(false);
			this.categories = (cats?.all?.() || []).map(([key, label]) => {
				const on = ko.observable(true);
				on.subscribe(() => this.save());
				return { key, label, on };
			});
			this.loading = false;
		}

		onShow()
		{
			const shown = rl.quokkaCategories?.visible ? rl.quokkaCategories.visible().map(([k]) => k) : null;
			this.loading = true;
			this.categories.forEach(c => c.on(!shown || shown.includes(c.key)));
			this.loading = false;
			this.message('');
		}

		save()
		{
			if (this.loading) return;
			const hidden = this.categories.filter(c => !c.on()).map(c => c.key);
			rl.quokkaCategories?.hidden(hidden);
			rl.pluginRemoteRequest((iError, oData) => {
				const failed = !!(iError || !oData?.Result);
				this.error(failed);
				this.message(rl.i18n(failed ? 'QUOKKA_EXTRAS/NOT_SAVED' : 'QUOKKA_EXTRAS/SAVED'));
			}, 'QuokkaCategoriesSave', { hidden });
		}
	}


	// Settings → Rules: the rules and the automatic reply of one of the person's mailboxes. The worker applies them to
	// the new emails of the inbox, also with Quokka closed (the mail provider may have no filters of its own).
	class QuokkaRulesSettings
	{
		constructor()
		{
			this.t = key => rl.i18n('QUOKKA_EXTRAS/' + key);
			this.state = ko.observable('loading');      // loading | ready | off
			this.busy = ko.observable(false);
			this.mailboxes = ko.observableArray([]);
			this.account = ko.observable('');
			this.rules = ko.observableArray([]);
			this.folders = ko.observableArray([]);
			this.folderOptions = ko.computed(() => [{ value: '', label: this.t('RULE_NO_MOVE') }]
				.concat(this.folders().map(f => ({ value: f, label: f }))));
			this.categoryOptions = [{ value: '', label: this.t('RULE_NO_CATEGORY') }]
				.concat((rl.quokkaCategories?.all?.() || []).map(([value, label]) => ({ value, label })));
			this.rulesMessage = ko.observable(''); this.rulesError = ko.observable(false);
			this.vacMessage = ko.observable(''); this.vacError = ko.observable(false);
			this.vacOn = ko.observable(false); this.vacStart = ko.observable(''); this.vacEnd = ko.observable('');
			this.vacName = ko.observable(''); this.vacSubject = ko.observable(''); this.vacText = ko.observable('');
			this.vacActive = ko.observable(false);
			this.account.subscribe(value => this.loaded && value && this.load(value));
		}

		rule(r = {})
		{
			return { from: ko.observable(r.from || ''), to: ko.observable(r.to || ''), subject: ko.observable(r.subject || ''),
				folder: ko.observable(r.folder || ''), category: ko.observable(r.category || ''),
				read: ko.observable(!!r.read), flag: ko.observable(!!r.flag) };
		}

		add() { this.rules.push(this.rule()); }
		remove(rule) { this.rules.remove(rule); }

		onShow() { this.loaded = false; this.load(''); }

		load(account)
		{
			this.rulesMessage(''); this.vacMessage('');
			rl.pluginRemoteRequest((iError, oData) => {
				const r = oData?.Result;
				if (iError || !r || r.error) { this.state('off'); return; }
				this.mailboxes(r.mailboxes || []);
				this.loaded = false; this.account(r.account); this.loaded = true;
				// a folder a rule names that the list does not have (renamed, not yet read): kept, so it is not lost
				const named = (r.rules || []).map(x => x.folder).filter(f => f && !(r.folders || []).includes(f));
				this.folders((r.folders || []).concat(named));
				this.rules((r.rules || []).map(x => this.rule(x)));
				this.state('ready');
			}, 'QuokkaRules', { account });
			rl.pluginRemoteRequest((iError, oData) => {
				const v = oData?.Result?.vacation || {};
				this.vacOn(!!v.on); this.vacStart(v.start || ''); this.vacEnd(v.end || '');
				this.vacName(v.name || ''); this.vacSubject(v.subject || ''); this.vacText(v.text || '');
				this.vacActive(!!oData?.Result?.active);
			}, 'QuokkaVacation', { account });
		}

		saveRules()
		{
			const rules = this.rules().map(r => ({ from: r.from().trim(), to: r.to().trim(), subject: r.subject().trim(),
				folder: r.folder(), category: r.category(), read: r.read(), flag: r.flag() }));
			const lacking = rules.some(r => !(r.from || r.to || r.subject) || !(r.folder || r.category || r.read || r.flag));
			this.busy(true);
			rl.pluginRemoteRequest((iError, oData) => {
				this.busy(false);
				const r = oData?.Result;
				const failed = !!(iError || !r || r.error);
				this.rulesError(failed);
				this.rulesMessage(this.t(failed ? 'NOT_SAVED' : lacking ? 'RULES_SAVED_SOME' : 'SAVED'));
				failed || this.rules((r.rules || []).map(x => this.rule(x)));
			}, 'QuokkaRules', { account: this.account(), rules });
		}

		saveVacation()
		{
			const vacation = { on: this.vacOn(), start: this.vacStart(), end: this.vacEnd(), name: this.vacName().trim(),
				subject: this.vacSubject().trim(), text: this.vacText().trim() };
			this.busy(true);
			rl.pluginRemoteRequest((iError, oData) => {
				this.busy(false);
				const r = oData?.Result;
				const failed = !!(iError || !r || r.error);
				this.vacError(failed);
				this.vacMessage(failed
					? this.t(r?.field === 'text' ? 'VACATION_NEEDS_TEXT' : r?.field === 'dates' ? 'VACATION_BAD_DATES' : 'NOT_SAVED')
					: this.t(r.active ? 'VACATION_SAVED_ON' : 'SAVED'));
				failed || this.vacActive(!!r.active);
			}, 'QuokkaVacation', { account: this.account(), vacation });
		}
	}

	rl.addSettingsViewModel(QuokkaCategoriesSettings, 'QuokkaCategoriesSettingsTab', 'QUOKKA_EXTRAS/TAB_CATEGORIES', 'categories');
	rl.addSettingsViewModel(QuokkaRulesSettings, 'QuokkaRulesSettingsTab', 'QUOKKA_EXTRAS/TAB_RULES', 'rules');
	// the worker's notifications; with your own Dovecot the push-notifications plugin's tab takes its place
	rl.settings.get('PushNotifications')
		|| rl.addSettingsViewModel(QuokkaPushSettings, 'QuokkaPushSettingsTab', 'QUOKKA_EXTRAS/TAB_PUSH', 'notifications');
	rl.addSettingsViewModel(QuokkaAppsSettings, 'QuokkaAppsSettingsTab', 'QUOKKA_EXTRAS/TAB_APPS', 'family-apps');

}})(window.rl);
