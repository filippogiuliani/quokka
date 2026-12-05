(rl => { if (rl) {

	// Sign-in: the code field appears only when the server asks for it (two-step verification turned on)
	const messages = {
		QUOKKA_2FA_REQUIRED: 'QUOKKA_SECURITY/CODE_REQUIRED',
		QUOKKA_2FA_WRONG: 'QUOKKA_SECURITY/CODE_WRONG',
		QUOKKA_2FA_LOCKED: 'QUOKKA_SECURITY/CODE_LOCKED'
	};
	let login = null, field = null;

	addEventListener('rl-view-model', e => {
		const vm = e.detail;
		if ('Login' === vm?.viewModelTemplateID) {
			login = vm;
			const place = vm.viewModelDom?.querySelector('#plugin-Login-BottomControlGroup');
			if (place && !field) {
				field = Element.fromHTML('<div class="controls quokka-code" hidden>'
					+ '<input name="quokka_code" type="text" inputmode="numeric" autocomplete="one-time-code"'
					+ ' autocorrect="off" autocapitalize="none" maxlength="9" placeholder="' + rl.i18n('QUOKKA_SECURITY/CODE_PLACEHOLDER').replace(/"/g, '&quot;') + '">'
					+ '</div>');
				place.prepend(field);
			}
		}
		if ('MailFolderList' === vm?.viewModelTemplateID) {
			setTimeout(warnPwned, 1500);
		}
	});

	addEventListener('sm-user-login-response', e => {
		const key = e.detail?.error && e.detail.data?.messageAdditional;
		if (field && messages[key]) {
			field.hidden = false;
			const input = field.querySelector('input');
			'QUOKKA_2FA_REQUIRED' === key || (input.value = '');
			setTimeout(() => {
				login?.submitError?.(rl.i18n(messages[key]));
				login?.submitErrorAdditional?.('');
				input.focus();
			}, 0);
		}
	});

	// Stolen password (only when the person turned the check on): said once per session
	const warnPwned = () => {
		const count = rl.settings.get('QuokkaPwned');
		let told = false;
		try { told = !!sessionStorage.getItem('quokka-pwned-told'); } catch (e) {}
		if (!count || told || !rl.app?.ask) return;
		try { sessionStorage.setItem('quokka-pwned-told', '1'); } catch (e) {}
		rl.app.ask.showModal([
			rl.i18n('QUOKKA_SECURITY/STOLEN_ALERT', { COUNT: count.toLocaleString(document.documentElement.lang || undefined) }),
			() => { location.hash = '#/settings/security'; },
			null, true, 0, 'QUOKKA_SECURITY/GO_TO_SECURITY'
		]);
	};

	// ---------- Settings → Security: two-step verification, the latest sign-ins, stolen passwords ----------

	const t = (key, params) => rl.i18n('QUOKKA_SECURITY/' + key, params),
		lang = () => document.documentElement.lang || undefined,
		// "iPhone · Safari" from a User-Agent
		deviceName = ua => {
			ua = ua || '';
			const os = /iPhone/.test(ua) ? 'iPhone' : /iPad/.test(ua) ? 'iPad' : /Android/.test(ua) ? 'Android'
				: /Windows/.test(ua) ? 'Windows' : /Mac OS X|Macintosh/.test(ua) ? 'Mac' : /Linux/.test(ua) ? 'Linux' : '';
			const browser = /Edg\//.test(ua) ? 'Edge' : /Firefox\//.test(ua) ? 'Firefox' : /OPR\//.test(ua) ? 'Opera'
				: /Chrome\//.test(ua) ? 'Chrome' : /Safari\//.test(ua) ? 'Safari' : '';
			return [os, browser].filter(Boolean).join(' · ') || t('UNKNOWN_DEVICE');
		};

	/** The sections into the page's template, before "Privacy" (or at the end) */
	const addSections = () => {
		const page = document.getElementById('SettingsSecurity')?.content.querySelector('.form-horizontal'),
			mine = document.getElementById('QuokkaSecuritySections')?.content;
		if (!page || !mine || page.querySelector('[data-i18n="QUOKKA_SECURITY/TWO_STEP"]')) return;
		const privacy = page.querySelector('[data-i18n="QUOKKA/PRIVACY"]'),
			before = privacy?.closest('.quokka-section') || privacy;
		before ? before.before(mine.cloneNode(true)) : page.append(mine.cloneNode(true));
	};

	/** What those sections use, on the page's view */
	const extend = vm => {
		const ko = window.ko, computed = f => ko.computed(f);
		Object.assign(vm, {
			sec: ko.observable(null),
			secBusy: ko.observable(false),
			secMessage: ko.observable(''),
			secError: ko.observable(false),
			totpSetup: ko.observable(null),
			totpCode: ko.observable(''),
			codeFor: ko.observable(''),
			backupShown: ko.observableArray([]),
			pwnedCheck: ko.observable(false)
		});
		let pwnedLoading = false;
		vm.backupLeftText = computed(() => t('BACKUP_LEFT', { COUNT: vm.sec()?.backupLeft || 0 }));
		vm.codeForText = computed(() => t('disable' === vm.codeFor() ? 'CODE_TO_TURN_OFF' : 'CODE_TO_RENEW'));
		vm.totpCodeReady = computed(() => !vm.secBusy() && 6 <= vm.totpCode().replace(/\D/g, '').length);
		vm.logins = computed(() => { let hereSeen = false; return (vm.sec()?.logins || []).map(l => ({
			when: new Date(l.time * 1000).toLocaleString(lang(), { weekday: 'short', day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' }),
			device: deviceName(l.ua),
			where: l.local ? t('HOME_NETWORK') : (l.ip || t('UNKNOWN_ADDRESS')),
			how: l.ok ? ({ pocketid: t('HOW_POCKETID'), 'password+code': t('HOW_PASSWORD_CODE'), password: t('HOW_PASSWORD') }[l.how] || l.how) : t('WRONG_CODE'),
			ok: l.ok,
			here: l.here && l.ok && !hereSeen && (hereSeen = true)
		})); });
		vm.totpSince = computed(() => {
			const s = vm.sec();
			return s?.totpSince ? t('TWO_STEP_ON_SINCE', { DATE: new Date(s.totpSince * 1000).toLocaleDateString(lang(), { day: 'numeric', month: 'long', year: 'numeric' }) }) : '';
		});
		vm.pwnedText = computed(() => {
			const p = vm.sec()?.pwned;
			if (!vm.sec()?.pwnedCheck || !p) return '';
			const day = new Date(p.time * 1000).toLocaleDateString(lang(), { day: 'numeric', month: 'long' });
			return p.count ? t('STOLEN_FOUND', { COUNT: p.count.toLocaleString(lang()), DATE: day }) : t('STOLEN_CLEAN', { DATE: day });
		});

		const request = (action, params, then) => {
			vm.secBusy(true);
			vm.secMessage('');
			rl.pluginRemoteRequest((iError, oData) => {
				vm.secBusy(false);
				const r = oData?.Result;
				if (iError || !r || r.error) {
					vm.secError(true);
					vm.secMessage(t(r?.error || 'SEC_FAILED'));
					return;
				}
				vm.secError(false);
				if ('logins' in r) {
					vm.sec(r);
					pwnedLoading = true;
					vm.pwnedCheck(!!r.pwnedCheck);
					pwnedLoading = false;
				}
				then?.(r);
			}, action, params || {}, 30000);
		};
		vm.pwnedCheck.subscribe(on => pwnedLoading || request('QuokkaSecurityPwned', { enabled: on ? 1 : 0 }));

		vm.totpStart = () => {
			vm.totpCode('');
			request('QuokkaSecurityTotpStart', {}, r => vm.totpSetup(r));
		};
		vm.totpConfirm = () => request('QuokkaSecurityTotpEnable', { code: vm.totpCode() }, r => {
			vm.totpSetup(null);
			vm.totpCode('');
			vm.backupShown(r.backup || []);
		});
		vm.totpCancel = () => {
			vm.totpSetup(null);
			vm.codeFor('');
			vm.totpCode('');
			vm.secMessage('');
		};
		vm.askCode = what => {
			vm.codeFor(what);
			vm.totpCode('');
			vm.secMessage('');
		};
		vm.codeConfirm = () => {
			const what = vm.codeFor();
			request('disable' === what ? 'QuokkaSecurityTotpDisable' : 'QuokkaSecurityTotpBackup', { code: vm.totpCode() }, r => {
				vm.codeFor('');
				vm.totpCode('');
				vm.backupShown(r.backup || []);
				vm.secMessage('disable' === what ? t('TWO_STEP_TURNED_OFF') : '');
			});
		};
		vm.backupDone = () => vm.backupShown([]);

		// each time the page is shown: read again
		const onShow = vm.onShow;
		vm.onShow = function () {
			onShow?.apply(this, arguments);
			vm.totpSetup(null);
			vm.codeFor('');
			vm.backupShown([]);
			vm.secMessage('');
			request('QuokkaSecurityGet');
		};
	};

	addEventListener('rl-view-model.create', e => {
		if ('SettingsSecurity' === e.detail?.viewModelTemplateID) {
			addSections();
			extend(e.detail);
		}
	});

}})(window.rl);
