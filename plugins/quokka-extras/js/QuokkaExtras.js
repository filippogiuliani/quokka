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
				// the push-notifications plugin sends them (Settings → Notifications is its own)
				rl.settings.get('PushNotifications') && rl.pluginRemoteRequest((iError, oData) => {
					const r = oData?.Result;
					!iError && r?.available && pushFlag(!!r.subscribed, r.mailbox);
				}, 'PushNotificationsStatus', { endpoint: sub.endpoint });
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

	rl.addSettingsViewModel(QuokkaAppsSettings, 'QuokkaAppsSettingsTab', 'QUOKKA_EXTRAS/TAB_APPS', 'family-apps');

	// Settings on a computer: each part of a page (a title and what follows it) as a card, the cards in columns
	// (theme: .quokka-cols, .quokka-section); done on the page's template, before it is shown
	const sections = id => {
		const form = document.getElementById(id)?.content.querySelector('.form-horizontal');
		if (!form || form.classList.contains('quokka-cols')) return;
		form.classList.add('quokka-cols');
		let section = null;
		[...form.childNodes].forEach(node => {
			if (node.classList?.contains('quokka-section')) {          // already one (a plugin's)
				section = null;
				return;
			}
			if (node.classList?.contains('legend')) {
				section = document.createElement('div');
				section.className = 'quokka-section';
				node.before(section);
			}
			section?.append(node);
		});
	};
	addEventListener('rl-view-model.create', e => {
		// a plugin's own section (quokka-security) is already a card, and one added later goes before a card
		const id = e.detail?.viewModelTemplateID;
		['SettingsGeneral', 'SettingsSecurity'].includes(id) && sections(id);
	});

}})(window.rl);
