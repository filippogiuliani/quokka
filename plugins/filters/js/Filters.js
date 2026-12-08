/**
 * Settings → Filters (index.php says what is saved where): Simple rules and the automatic reply, Advanced (blocks, to
 * come), Sieve (the person's own script as text).
 */
(rl => { if (rl) {

	const t = (key, vars) => {
			let text = rl.i18n('FILTERS/' + key);
			Object.entries(vars || {}).forEach(([name, value]) => text = text.replace('%' + name + '%', value));
			return text;
		},
		FIELDS = ['from', 'to', 'subject', 'body', 'header', 'size'],
		opsOf = field => 'size' === field ? ['over', 'under']
			: 'body' === field ? ['contains', 'not_contains', 'regex']
			: ['contains', 'not_contains', 'is', 'not_is', 'regex'],
		// the tags (plugins/tags), named and coloured; none without that plugin
		tagList = () => rl.tags?.list() || [],
		tagOf = key => tagList().find(tag => tag.key.toLowerCase() === key.toLowerCase()) || { key, name: key, color: 'gray' },
		// the folders a rule can move to (not INBOX), a subfolder with its path (Lavoro / Clienti)
		folders = () => {
			const out = [], walk = (list, path) => (list || []).forEach(folder => {
				const name = (path ? path + ' / ' : '') + (folder.localName?.() || folder.name());
				folder.selectable() && !folder.isInbox() && out.push({ value: folder.fullName, label: name });
				walk(folder.subFolders?.(), name);
			});
			walk(rl.app.folderList(), '');
			return out;
		},
		folderName = fullName => folders().find(folder => folder.value === fullName)?.label || fullName,
		request = (action, params) => new Promise(resolve => rl.pluginRemoteRequest((iError, oData) =>
			resolve(iError || !oData?.Result ? { error: 'sieve' } : oData.Result), action, params || {})),
		errorText = result => 'invalid' === result.error ? t('ERROR_' + String(result.field || '').toUpperCase())
			: 'server' === result.error ? t('ERROR_SERVER', { MESSAGE: serverText(result.message) })
			: t('ERROR_SIEVE'),
		// the server's words without its "NO" and its temporary file's name
		serverText = message => String(message || '').replace(/^NO\s+/, '').replace(/\S+\.tmp: /g, '').trim(),
		el = (tag, className, text) => {
			const node = document.createElement(tag);
			className && (node.className = className);
			null != text && (node.textContent = text);
			return node;
		},
		formatDay = day => day ? new Date(day + 'T12:00:00').toLocaleDateString(rl.settings.get('language') || undefined,
			{ day: 'numeric', month: 'short', year: 'numeric' }) : '';

	// <p data-bind="filtersSummary: rule">: "If the sender contains school.example → move to School, star, tag [Kids]"
	ko.bindingHandlers.filtersSummary = {
		update: (element, fValueAccessor) => {
			const rule = ko.unwrap(fValueAccessor()), parts = [el('span', '', t('IF') + ' ')];
			rule.conds.forEach((cond, i) => {
				i && parts.push(el('span', '', ' ' + t('any' === rule.match ? 'OR' : 'AND') + ' '));
				parts.push(el('b', '', t('FIELD_' + cond.field.toUpperCase()).replace('…', '')
					+ ('header' === cond.field ? ' ' + cond.header : '')));
				parts.push(el('span', '', ' ' + t('OP_' + cond.op.toUpperCase()) + ' '));
				parts.push(el('b', '', cond.value));
			});
			const actions = [];
			rule.folder && actions.push([t('DO_MOVE') + ' ', el('b', '', folderName(rule.folder))]);
			rule.star && actions.push([t('DO_STAR')]);
			rule.read && actions.push([t('DO_READ')]);
			rule.tags.length && actions.push([t('DO_TAG') + ' ', ...rule.tags.map(key => {
				const tag = tagOf(key), pill = el('span', 'tag-pill tag-c-' + tag.color, tag.name);
				return pill;
			})]);
			rule.forward && actions.push([t(rule.keep ? 'DO_FORWARD_COPY' : 'DO_FORWARD') + ' ', el('b', '', rule.forward)]);
			rule.delete && actions.push([t('DO_DELETE')]);
			rule.reject && actions.push([t('DO_REJECT')]);
			rule.stop && actions.push([t('DO_STOP')]);
			parts.push(el('span', 'filters-arrow', ' → '));
			actions.forEach((action, i) => {
				i && parts.push(', ');
				parts.push(...action);
			});
			element.replaceChildren(...parts);
		}
	};

	// <dialog data-bind="filtersDialog: cancel">: the theme's own window, open while in the page;
	// Escape and a click outside it cancel
	ko.bindingHandlers.filtersDialog = {
		init: (element, fValueAccessor) => {
			const cancel = fValueAccessor();
			element.addEventListener('cancel', event => (event.preventDefault(), cancel()));
			element.addEventListener('click', event => event.target === element && cancel());
			element.showModal?.() ?? element.setAttribute('open', '');
			// the core's dialogs come in with .animate (dialog:not(.animate) is hidden)
			requestAnimationFrame(() => element.classList.add('animate'));
		}
	};

	class FiltersSettings
	{
		constructor()
		{
			this.t = t;
			this.fields = FIELDS;
			this.state = ko.observable('loading');        // loading | ready | off
			// the part shown (the Simple rules, their own script) and how their own script is shown (blocks, text)
			this.tab = ko.observable(localStorage.getItem('filters-tab') || 'rules');
			this.tab.subscribe(tab => localStorage.setItem('filters-tab', tab));
			this.view = ko.observable(localStorage.getItem('filters-view') || 'text');
			this.view.subscribe(view => localStorage.setItem('filters-view', view));
			this.busy = ko.observable(false);
			this.message = ko.observable('');
			this.error = ko.observable(false);

			this.rules = ko.observableArray([]);
			this.editing = ko.observable(null);           // the rule open in its window

			this.vacation = ko.observable({ on: false });
			this.vacActive = ko.observable(false);
			this.vacEditing = ko.observable(null);
			this.vacSummary = ko.computed(() => {
				const vac = this.vacation(), dates = vac.start || vac.end
					? (vac.start ? formatDay(vac.start) : '…') + ' – ' + (vac.end ? formatDay(vac.end) : '…') : '';
				return { title: t(vac.on ? (this.vacActive() ? 'VAC_ON_NOW' : 'VAC_ON') : 'VAC_OFF'),
					dates: dates ? t(vac.on ? 'VAC_DATES' : 'VAC_LAST', { DATES: dates }) : '' };
			});

			this.rulesOff = ko.observable(false);
			this.ownOff = ko.observable(false);
			this.running = ko.observable(false);
			this.own = ko.observable('');
			this.ownFrom = ko.observable('');
			this.ownCheck = ko.observable(null);          // null | {ok, message}
			this.own.subscribe(() => this.ownCheck(null));
			this.extensions = ko.observableArray([]);
		}

		onShow()
		{
			this.message('');
			this.editing(null);
			this.vacEditing(null);
			request('FiltersLoad').then(result => {
				if (result.error) {
					this.state('off');
					return;
				}
				this.apply(result);
				this.extensions(result.extensions || []);
				this.state('ready');
			});
		}

		apply(result)
		{
			this.rules(result.rules || []);
			this.vacation(result.vacation || { on: false });
			this.vacActive(!!result.active);
			this.own(result.own || '');
			this.ownFrom(result.ownFrom || '');
			const switches = result.switches || {};
			this.rulesOff(!!switches.rulesOff);
			this.ownOff(!!switches.ownOff);
			this.running(!!result.running);
		}

		/** the Simple rules on or off (their own script and the automatic reply go on) */
		toggleRules()
		{
			this.save({ rulesEnabled: this.rulesOff() });
			return true;
		}

		/** their own script on or off (the Simple rules go on) */
		toggleOwn()
		{
			this.save({ ownEnabled: this.ownOff() });
			return true;
		}

		/** {rules?, vacation?, own?} saved; the result (an error included) */
		save(params)
		{
			this.busy(true);
			return request('FiltersSave', params).then(result => {
				this.busy(false);
				this.error(!!result.error);
				this.message(result.error ? errorText(result) : t('SAVED'));
				result.error || this.apply(result);
				return result;
			});
		}

		// ---------- the rules ----------

		toggle(rule)
		{
			const rules = this.rules().map(item => item === rule ? { ...item, on: !item.on } : item);
			this.save({ rules });
			return true;
		}

		remove(rule)
		{
			confirm(t('DELETE_CONFIRM')) && this.save({ rules: this.rules().filter(item => item !== rule) });
		}

		move(rule, by)
		{
			const rules = this.rules().slice(), from = rules.indexOf(rule), to = from + by;
			if (to < 0 || to >= rules.length) return;
			rules.splice(from, 1);
			rules.splice(to, 0, rule);
			this.save({ rules });
		}

		edit(rule)
		{
			const source = rule || { match: 'all', conds: [{ field: 'from', op: 'contains', value: '' }], tags: [] },
				cond = c => {
					const item = { field: ko.observable(c.field), header: ko.observable(c.header || ''), op: ko.observable(c.op),
						value: ko.observable(c.value || '') };
					item.ops = ko.computed(() => opsOf(item.field()).map(op => ({ value: op, label: t('OP_' + op.toUpperCase()) })));
					item.field.subscribe(() => item.ops().some(op => op.value === item.op()) || item.op(item.ops()[0].value));
					return item;
				},
				editor = {
					t,
					rule,
					title: t(rule ? 'EDIT_RULE' : 'NEW_RULE'),
					match: ko.observable(source.match || 'all'),
					conds: ko.observableArray((source.conds || []).map(cond)),
					folderOn: ko.observable(!!source.folder),
					folder: ko.observable(source.folder || ''),
					folders: [{ value: '', label: '—' }].concat(folders()),
					fieldOptions: FIELDS.map(field => ({ value: field, label: t('FIELD_' + field.toUpperCase()) })),
					star: ko.observable(!!source.star),
					read: ko.observable(!!source.read),
					tags: ko.observableArray((source.tags || []).slice()),
					tagList: tagList(),
					forwardOn: ko.observable(!!source.forward),
					forward: ko.observable(source.forward || ''),
					keep: ko.observable(rule ? !!source.keep : true),
					delete: ko.observable(!!source.delete),
					rejectOn: ko.observable(!!source.reject),
					reject: ko.observable(source.reject || ''),
					stop: ko.observable(!!source.stop),
					more: ko.observable(!!(source.forward || source.delete || source.reject || source.stop)),
					error: ko.observable('')
				};
			editor.addCond = () => editor.conds.push(cond({ field: 'subject', op: 'contains', value: '' }));
			editor.removeCond = item => editor.conds.remove(item);
			editor.hasTag = key => editor.tags().includes(key);
			editor.toggleTag = key => editor.hasTag(key) ? editor.tags.remove(key) : editor.tags.push(key);
			editor.folder.subscribe(value => value && editor.folderOn(true));
			editor.forward.subscribe(value => value && editor.forwardOn(true));
			editor.reject.subscribe(value => value && editor.rejectOn(true));
			editor.cancel = () => this.editing(null);
			editor.save = () => {
				const out = {
					on: rule ? rule.on !== false : true,
					match: editor.match(),
					conds: editor.conds().map(c => ({ field: c.field(), header: c.header().trim(), op: c.op(), value: c.value().trim() }))
						.filter(c => c.value),
					folder: editor.folderOn() ? editor.folder() : '',
					star: editor.star(), read: editor.read(), tags: editor.tags(),
					forward: editor.forwardOn() ? editor.forward().trim() : '', keep: editor.keep(),
					delete: editor.delete(),
					reject: editor.rejectOn() ? editor.reject().trim() : '',
					stop: editor.stop()
				};
				if (!out.conds.length) return editor.error(t('ERROR_NO_CONDITION'));
				if (!(out.folder || out.star || out.read || out.tags.length || out.forward || out.delete || out.reject || out.stop)) {
					return editor.error(t('ERROR_NO_ACTION'));
				}
				const rules = this.rules().slice();
				rule ? rules.splice(rules.indexOf(rule), 1, out) : rules.push(out);
				this.save({ rules }).then(result => result.error ? editor.error(errorText(result)) : this.editing(null));
			};
			this.editing(editor);
		}

		// ---------- the automatic reply ----------

		vacToggle()
		{
			const vac = this.vacation();
			// switched on with nothing to say: its window
			if (!vac.on && !(vac.text || '').trim()) {
				this.vacEdit(true);
				return false;
			}
			this.save({ vacation: { ...vac, on: !vac.on } });
			return true;
		}

		vacEdit(on)
		{
			const vac = this.vacation(), editor = {
				t,
				on: ko.observable(true === on || !!vac.on || !(vac.text || '').trim()),
				start: ko.observable(vac.start || ''),
				end: ko.observable(vac.end || ''),
				name: ko.observable(vac.name || rl.app?.accounts?.()?.[0]?.name || ''),
				subject: ko.observable(vac.subject || ''),
				text: ko.observable(vac.text || ''),
				error: ko.observable('')
			};
			editor.cancel = () => this.vacEditing(null);
			editor.save = () => this.save({ vacation: { on: editor.on(), start: editor.start(), end: editor.end(),
				name: editor.name().trim(), subject: editor.subject().trim(), text: editor.text().trim() } })
				.then(result => result.error ? editor.error(errorText(result)) : this.vacEditing(null));
			this.vacEditing(editor);
		}

		// ---------- the person's own script (Sieve) ----------

		check()
		{
			request('FiltersCheck', { own: this.own() }).then(result => this.ownCheck(result.error
				? { ok: false, message: t('ERROR_SIEVE') } : { ok: !!result.ok, message: result.ok ? t('SYNTAX_OK') : serverText(result.message) }));
		}

		saveOwn()
		{
			this.save({ own: this.own() });
		}

		// ---------- import, export ----------

		exportFile()
		{
			const data = { app: 'snappymail-filters', version: 1, rules: this.rules(), vacation: this.vacation(), own: this.own() },
				link = el('a');
			link.href = URL.createObjectURL(new Blob([JSON.stringify(data, null, '\t')], { type: 'application/json' }));
			link.download = t('EXPORT_FILE') + '.json';
			link.click();
			setTimeout(() => URL.revokeObjectURL(link.href), 1000);
		}

		importFile()
		{
			const input = el('input');
			input.type = 'file';
			input.accept = '.json,application/json';
			input.onchange = () => input.files[0]?.text().then(text => {
				let data;
				try { data = JSON.parse(text); } catch (e) { data = null; }
				if (!Array.isArray(data?.rules)) {
					this.error(true);
					this.message(t('IMPORT_BAD'));
					return;
				}
				const params = { rules: this.rules().concat(data.rules) };
				// their own script only when there is none here (never overwritten)
				!this.own().trim() && data.own && (params.own = data.own);
				this.save(params).then(result => result.error || this.message(t('IMPORTED', { COUNT: data.rules.length })));
			});
			input.click();
		}
	}

	(rl.settings.get('Filters') || {}).enabled !== false
		&& rl.addSettingsViewModel(FiltersSettings, 'FiltersSettingsTab', 'FILTERS/TAB', 'filters');

}})(window.rl);
