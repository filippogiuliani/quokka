/**
 * Quokka: «Da fare», as Outlook's flagged emails: every starred email of every mailbox and folder (not Trash and
 * Spam), the ones with a due date first. A panel over the mail, like the calendar's; «Fatto» takes the star off.
 * The mail servers are read by Later.php, which keeps the due dates; on the due day, at nine, the devices with the
 * notifications on get one. Also: «Da fare» in the column, and the bar an open starred email shows.
 * What it needs of Quokka's core (the mailboxes, the calendar panel, the column): rl.quokka.
 */
(rl => { if (rl) {

	// plugins/send-later: an identity of another mailbox leaves from that mailbox
	rl.sendLaterFrom = identity => identity?.quokkaAccount || '';

	const Q = new Proxy({}, { get: (o, key) => rl.quokka?.[key] }),   // set by the core (View/User/MailBox/FolderList.js)
		t = (key, params) => rl.i18n('QUOKKA_TASKS/' + key, params),
		lower = s => String(s || '').toLowerCase(),
		pad = n => String(n).padStart(2, '0'),
		isoDay = d => `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}`,
		dayOf = s => { const [y, m, d] = s.split('-').map(Number); return new Date(y, m - 1, d); },
		today = () => isoDay(new Date()),
		inDays = n => { const d = new Date(); d.setDate(d.getDate() + n); return isoDay(d); },
		isLate = day => !!day && day < today(),
		bare = id => lower(id).replace(/^<|>$/g, ''),
		notice = text => {
			const el = document.createElement('div');
			el.className = 'quokka-notice';
			el.setAttribute('role', 'status');
			el.textContent = text;
			document.body.append(el);
			setTimeout(() => el.classList.add('out'), 3500);
			setTimeout(() => el.remove(), 4200);
		};

	const tasksDue = ko.observable(0),             // due today or before: the number next to «Da fare»
		taskDues = ko.observable({});               // {Message-ID: day}, for the open email

	/** «oggi», «domani», «gio 26 nov» */
	const dueLabel = (day, inSentence = false) => {
		if (!day) return '';
		const word = key => { const w = t(key); return inSentence ? w.charAt(0).toLowerCase() + w.slice(1) : w; };
		if (day === today()) return word('WHEN_TODAY');
		if (day === inDays(1)) return word('WHEN_TOMORROW');
		return new Intl.DateTimeFormat(document.documentElement.lang || undefined, { weekday: 'short', day: 'numeric', month: 'short' })
			.format(dayOf(day));
	};

	const refreshDue = () => rl.settings.get('Auth') && rl.pluginRemoteRequest((iError, oData) => {
		const r = oData?.Result;
		if (!iError && r && !r.error) {
			tasksDue(r.due || 0);
			taskDues(r.dues || {});
		}
	}, 'QuokkaTaskDue', {});

	const dueOf = messageId => {
		const dues = taskDues(), key = Object.keys(dues).find(k => bare(k) === bare(messageId));
		return key ? dues[key] : '';
	};

	// ---------- «Da fare entro…» ----------

	class QuokkaDuePopupView extends rl.pluginPopupView {
		constructor() {
			super('QuokkaDue');
			this.addObservables({ customDay: '', error: '', canClear: false, kooka: false, hasKooka: false });
			this.presets = ko.observableArray([]);
			this.t = t;
			this.fDone = null;
		}

		/** done(day 'YYYY-MM-DD' or '' for none, {kooka}); current: the due date it has now */
		onShow(done, current = '') {
			this.fDone = done;
			this.error('');
			this.canClear(!!current);
			this.kooka(false);
			this.hasKooka(!!rl.settings.get('QuokkaCalendarUrl'));
			const day = new Date().getDay(), list = [['WHEN_TODAY', inDays(0)], ['WHEN_TOMORROW', inDays(1)]];
			day >= 1 && day <= 3 && list.push(['WHEN_FRIDAY', inDays(5 - day)]);       // Monday to Wednesday: this Friday
			list.push(['WHEN_NEXT_MONDAY', inDays(((8 - day) % 7) || 7)]);
			const fmt = new Intl.DateTimeFormat(document.documentElement.lang || undefined, { weekday: 'short', day: 'numeric', month: 'short' });
			this.presets(list.map(([key, date]) => ({ label: t(key), when: fmt.format(dayOf(date)), date })));
			this.customDay(current || inDays(1));
		}

		pick(preset) {
			this.choose(preset.date);
		}

		pickCustom() {
			/^\d{4}-\d{2}-\d{2}$/.test(this.customDay()) ? this.choose(this.customDay()) : this.error(t('WHEN_PAST'));
		}

		clearDue() {
			this.choose('');
		}

		choose(day) {
			const done = this.fDone;
			this.fDone = null;
			this.close();
			done?.(day, { kooka: this.kooka() });
		}
	}

	/**
	 * A due date for an email ({account ('' = the open mailbox), folder, uid, subject, due}): it gets the star.
	 * Ticking «anche in Kooka» puts the deadline in Kooka too (Pocket ID sign-ins with Kooka).
	 */
	const editDue = (task, done) => QuokkaDuePopupView.showModal([(day, opts) => {
		rl.pluginRemoteRequest((iError, oData) => {
			const r = oData?.Result;
			if (iError || !r || r.error) {
				alert(t('TASK_FAILED'));
				return;
			}
			refreshDue();
			done?.(day);
			day && notice(t('TASK_DUE_SET', { WHEN: dueLabel(day, true) }));
			opts?.kooka && day && rl.pluginRemoteRequest((e2, d2) => {
				const k = d2?.Result;
				(e2 || !k || k.error) && alert(t('TASK_KOOKA_FAILED'));
			}, 'QuokkaExtrasToKooka', { title: task.subject || t('TASKS'), dueDate: day, notes: task.from || '' });
		}, 'QuokkaTaskSet', { account: task.account || '', folder: task.folder || 'INBOX', uid: task.uid, due: day,
			subject: task.subject || '' }, 30000);
	}, task.due || '']);

	/** Done: the star goes ($Completed comes); the email stays where it is */
	const taskDone = (task, done) => rl.pluginRemoteRequest((iError, oData) => {
		if (iError || oData?.Result?.error) {
			alert(t('TASK_FAILED'));
			return;
		}
		refreshDue();
		done?.();
	}, 'QuokkaTaskDone', { account: task.account || '', folder: task.folder || 'INBOX', uid: task.uid }, 30000);

	// ---------- the panel ----------

	const items = ko.observableArray([]),
		loading = ko.observable(false),
		failed = ko.observable(''),            // '' | 'down' | names of the mailboxes that did not answer
		mailboxes = () => Q.mailboxes?.() || [],
		vm = {
			tr: t,
			trCore: key => rl.i18n(key),
			loading, failed,
			several: ko.computed(() => 1 < mailboxes().length),
			groups: ko.computed(() => {
				const now = today(), week = inDays(7), list = items(),
					g = [['TASKS_LATE', m => m.due() && m.due() < now], ['WHEN_TODAY', m => m.due() === now],
						['TASKS_WEEK', m => m.due() > now && m.due() <= week], ['TASKS_LATER', m => m.due() > week],
						['TASKS_NO_DUE', m => !m.due()]];
				return g.map(([key, test]) => ({ title: t(key), late: 'TASKS_LATE' === key, items: list.filter(test) }))
					.filter(x => x.items.length);
			}),
			empty: ko.computed(() => !loading() && !failed() && !items().length),
			close: () => closeTasks(),
			reload: () => load(),
			open: m => {
				closeTasks();
				Q.openMessage?.({ account: m.account, folder: m.folder, uid: m.uid });
			},
			done: m => taskDone(m, () => {
				items.remove(m);
				notice(t('TASK_DONE'));
				rl.app.messageList.reload();
				1 < mailboxes().length && Q.loadBoxes?.();
			}),
			due: m => editDue({ ...m, due: m.due() }, day => {
				m.due(day);
				items.sort((a, b) => (a.due() || '9') < (b.due() || '9') ? -1 : (a.due() || '9') > (b.due() || '9') ? 1 : b.at - a.at);
			})
		};

	const row = m => {
		const box = mailboxes().find(b => lower(b.email) === lower(m.account)),
			due = ko.observable(m.due || '');
		return {
			...m, due,
			sender: m.from || m.address || '',
			color: box?.color || '#6b7280',
			boxName: box?.name || m.account,
			where: 'INBOX' === String(m.folder).toUpperCase() ? '' : m.folder,
			dueText: ko.computed(() => due() ? dueLabel(due()) : ''),
			late: ko.computed(() => isLate(due()))
		};
	};

	const load = () => {
		loading(true);
		failed('');
		rl.pluginRemoteRequest((iError, oData) => {
			loading(false);
			const r = oData?.Result;
			if (iError || !r || r.error) {
				failed('down');
				return;
			}
			items((r.messages || []).map(row));
			(r.failed || []).length && failed(r.failed.join(', '));
			refreshDue();
		}, 'QuokkaTasks', {}, 95000);
	};

	let panel;

	const isMobile = () => !!Q.isMobile?.(),
		place = () => {
			if (!panel) return;
			const left = document.getElementById('rl-left');
			panel.style.left = !isMobile() && left && !Q.leftPanelDisabled?.() ? left.getBoundingClientRect().right + 'px' : '';
		};

	const check = '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M20 6 9 17l-5-5"></path></svg>';
	const build = () => {
		panel = document.createElement('section');
		panel.id = 'quokka-tasks';
		panel.hidden = true;
		panel.innerHTML = `<div class="qc-bar"><button type="button" class="qc-back" data-bind="click: close"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="m15 18-6-6 6-6"></path></svg><span data-bind="text: trCore('QUOKKA/TAB_MAIL')"></span></button>
<b class="qc-title" data-bind="text: tr('TASKS')"></b>
<button type="button" class="qt-reload" data-bind="click: reload, attr: {title: trCore('MESSAGE_LIST/BUTTON_RELOAD')}, css: {busy: loading}"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M21 12a9 9 0 1 1-3-6.7L21 8"></path><path d="M21 3v5h-5"></path></svg></button></div>
<div class="qt-body">
<p class="qt-intro" data-bind="text: tr('TASKS_INTRO')"></p>
<p class="qt-state" data-bind="visible: loading() && !groups().length, text: trCore('GLOBAL/LOADING')"></p>
<p class="qt-state qt-error" data-bind="visible: 'down' === failed(), text: tr('TASKS_DOWN')"></p>
<p class="qt-state qt-error" data-bind="visible: failed() && 'down' !== failed(), text: tr('TASKS_SOME_FAILED') + ' ' + failed()"></p>
<div class="qt-empty" data-bind="visible: empty">${check}<span data-bind="text: tr('TASKS_EMPTY')"></span></div>
<!-- ko foreach: groups -->
<h3 data-bind="text: title, css: {late: late}"></h3>
<ul class="qt-list" data-bind="foreach: items">
<li class="qt-item">
<button type="button" class="qt-done" data-bind="click: $root.done, attr: {title: $root.tr('TASK_MARK_DONE')}">${check}</button>
<a href="#" class="qt-main" data-bind="click: $root.open">
<span class="qt-top"><span class="qt-box" data-bind="visible: $root.several, style: {background: color}, attr: {title: boxName}"></span><b data-bind="text: subject || $root.tr('NO_SUBJECT')"></b></span>
<small><span data-bind="text: sender"></span><!-- ko if: where --> · <span data-bind="text: where"></span><!-- /ko --></small>
</a>
<button type="button" class="qt-due" data-bind="click: $root.due, css: {late: late, set: due}"><svg viewBox="0 0 24 24" aria-hidden="true"><rect x="3" y="4" width="18" height="18" rx="2"></rect><path d="M16 2v4M8 2v4M3 10h18"></path></svg><span data-bind="text: dueText() || $root.tr('TASK_ADD_DUE')"></span></button>
</li>
</ul>
<!-- /ko -->
</div>`;
		document.body.append(panel);
		ko.applyBindingAccessorsToNode(panel, { with: () => vm }, vm);   // its children are the template
		addEventListener('resize', place);
		Q.leftPanelDisabled?.subscribe(place);
	};

	const openTasks = () => {
		panel || build();
		Q.closeCalendar?.();
		place();
		panel.hidden = false;
		document.documentElement.classList.add('quokka-tasks-open');
		isMobile() && Q.leftPanelDisabled?.(true);
		load();
	};

	const closeTasks = () => {
		if (panel && !panel.hidden) {
			panel.hidden = true;
			document.documentElement.classList.remove('quokka-tasks-open');
		}
	};

	// «Da fare» in the column opens it; the calendar, another folder, the bottom menu close it
	document.addEventListener('click', event => {
		const a = event.target.closest?.('a');
		if (!a) return;
		if (a.matches('.quokka-tasks-link')) {
			event.preventDefault();
			openTasks();
		} else if (a.closest('.quokka-tabbar, #rl-left .b-content') && !a.closest('.quokka-box-head')) {
			closeTasks();
		}
	}, true);
	addEventListener('hashchange', closeTasks);

	// the reminder's notification opens it (?quokka-tasks=1)
	if (/[?&]quokka-tasks=1/.test(location.search)) {
		setTimeout(openTasks, 1500);
		history.replaceState(null, '', location.pathname + location.search.replace(/[?&]quokka-tasks=1/, '').replace(/^&/, '?') + location.hash);
	}
	setTimeout(refreshDue, 2500);
	setInterval(refreshDue, 15 * 60000);

	// ---------- in SnappyMail's views ----------

	const inject = (templateId, callback) => {
		const template = document.getElementById(templateId);
		template?.content && callback(template.content);
	};

	// the column: «Da fare» first among the links under the folders (with the number of due ones)
	inject('MailFolderList', content => {
		const li = Element.fromHTML(`<li><a class="quokka-calendar-link quokka-tasks-link" href="#"><svg viewBox="0 0 24 24" aria-hidden="true"><rect x="3" y="3" width="18" height="18" rx="4"></rect><path d="m8 12 3 3 5-6"></path></svg><span data-bind="text: quokkaTasksLabel"></span><b class="quokka-tasks-count" data-bind="visible: quokkaTasksDue, text: quokkaTasksDue"></b></a></li>`),
			links = content.querySelector('.quokka-links');
		links?.prepend(li);
	});

	// an open starred email: when it is due, «Fatto»
	inject('MailMessageView', content => content.querySelector('#messageItem')?.prepend(Element.fromHTML(
		`<div class="quokka-task-bar" data-bind="visible: $root.taskBar, css: {late: $root.taskBar()?.late}">
			<svg viewBox="0 0 24 24" aria-hidden="true"><rect x="3" y="3" width="18" height="18" rx="4"></rect><path d="m8 12 3 3 5-6"></path></svg>
			<span data-bind="text: $root.taskBar()?.text"></span>
			<a href="#" data-bind="click: $root.taskDueClick, text: $root.taskBar()?.due ? $root.taskT('TASK_CHANGE_DUE') : $root.taskT('TASK_ADD_DUE')"></a>
			<a href="#" class="quokka-task-done" data-bind="click: $root.taskDoneClick, text: $root.taskT('TASK_MARK_DONE')"></a>
		</div>`)));

	addEventListener('rl-view-model.create', event => {
		const view = event.detail;
		switch (view.viewModelTemplateID) {
			case 'MailFolderList':
				view.quokkaTasksLabel = t('TASKS');
				view.quokkaTasksDue = tasksDue;
				break;

			case 'MailMessageView': {
				const key = message => message.messageId || `uid:${message.folder}:${message.uid}`;
				view.taskT = t;
				view.taskBar = ko.computed(() => {
					const message = view.message();
					if (!message?.isFlagged()) return null;
					const due = dueOf(key(message));
					return { due, text: due ? t('TASK_DUE', { WHEN: dueLabel(due, true) }) : t('TASK_NO_DUE'), late: isLate(due) };
				});
				view.taskDueClick = () => {
					const message = view.message();
					message && editDue({ folder: message.folder, uid: message.uid, subject: message.subject(),
						from: message.from?.[0]?.toLine?.() || '', due: dueOf(key(message)) }, () => {
						message.isFlagged() || message.flags.push('\\flagged');
					});
				};
				view.taskDoneClick = () => {
					const message = view.message();
					message && taskDone({ folder: message.folder, uid: message.uid }, () => {
						message.flags.remove('\\flagged');
						rl.app.messageList.reload();
					});
				};
				break;
			}
		}
	});

}})(window.rl);
