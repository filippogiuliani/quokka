(rl => { if (rl) {

	const conf = rl.settings.get('SimpleRules') || {};

	// Settings → Rules: the rules and the automatic reply of one of the person's mailboxes, the mailbox's Sieve script
	class SimpleRulesSettings
	{
		constructor()
		{
			this.t = key => rl.i18n('SIMPLE_RULES/' + key);
			this.state = ko.observable('loading');      // loading | ready | off
			this.busy = ko.observable(false);
			this.mailboxes = ko.observableArray([]);
			this.account = ko.observable('');
			this.rules = ko.observableArray([]);
			this.folders = ko.observableArray([]);
			this.folderOptions = ko.computed(() => [{ value: '', label: this.t('RULE_NO_MOVE') }]
				.concat(this.folders().map(f => ({ value: f, label: f }))));
			// the labels other plugins offer (simple-rules.labels), by their names in MESSAGE_TAGS when there are some
			const name = key => { const s = rl.i18n('MESSAGE_TAGS/' + key); return s && !s.startsWith('MESSAGE_TAGS/') ? s : key; };
			this.labels = (conf.labels || []).map(value => ({ value, label: name(value) }));
			this.labelTitle = conf.title ? rl.i18n(conf.title) : this.t('RULE_LABEL');
			this.labelOptions = [{ value: '', label: conf.none ? rl.i18n(conf.none) : this.t('RULE_NO_LABEL') }].concat(this.labels);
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
				folder: ko.observable(r.folder || ''), label: ko.observable(r.label || ''),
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
				// a folder a rule names that the list does not have (renamed, not there any more): kept, so it is not lost
				const named = (r.rules || []).map(x => x.folder).filter(f => f && !(r.folders || []).includes(f));
				this.folders((r.folders || []).concat(named));
				this.rules((r.rules || []).map(x => this.rule(x)));
				this.state('ready');
			}, 'SimpleRules', { account });
			rl.pluginRemoteRequest((iError, oData) => {
				const v = oData?.Result?.vacation || {};
				this.vacOn(!!v.on); this.vacStart(v.start || ''); this.vacEnd(v.end || '');
				this.vacName(v.name || ''); this.vacSubject(v.subject || ''); this.vacText(v.text || '');
				this.vacActive(!!oData?.Result?.active);
			}, 'SimpleRulesVacation', { account });
		}

		saveRules()
		{
			const rules = this.rules().map(r => ({ from: r.from().trim(), to: r.to().trim(), subject: r.subject().trim(),
				folder: r.folder(), label: r.label(), read: r.read(), flag: r.flag() }));
			const lacking = rules.some(r => !(r.from || r.to || r.subject) || !(r.folder || r.label || r.read || r.flag));
			this.busy(true);
			rl.pluginRemoteRequest((iError, oData) => {
				this.busy(false);
				const r = oData?.Result;
				const failed = !!(iError || !r || r.error);
				this.rulesError(failed);
				this.rulesMessage(this.t(failed ? 'NOT_SAVED' : lacking ? 'RULES_SAVED_SOME' : 'SAVED'));
				failed || this.rules((r.rules || []).map(x => this.rule(x)));
			}, 'SimpleRules', { account: this.account(), rules });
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
			}, 'SimpleRulesVacation', { account: this.account(), vacation });
		}
	}

	conf.enabled && rl.addSettingsViewModel(SimpleRulesSettings, 'SimpleRulesSettingsTab', 'SIMPLE_RULES/TAB', 'rules');

}})(window.rl);
