// Quokka: "Da fare", as Outlook's flagged emails: every starred email of every mailbox and folder (not Trash and
// Spam), the ones with a due date first. A panel over the mail, like the calendar's; "Fatto" takes the star off.
// The worker reads them on the mail servers and keeps the due dates (worker/tasks.py); on the due day, at nine, the
// devices with the notifications on get one.
import ko from 'ko';
import { i18n, translateTrigger } from 'Common/Translator';
import { leftPanelDisabled } from 'Common/Globals';
import { ThemeStore } from 'Stores/Theme';
import { MessagelistUserStore } from 'Stores/User/Messagelist';
import { showScreenPopup } from 'Knoin/Knoin';
import { QuokkaWhenPopupView } from 'View/Popup/QuokkaWhen';
import { mailboxes, hasMailboxes, openUnified, loadUnified } from 'Common/Mailboxes';
import { closeCalendar } from 'Common/CalendarPanel';
import { notice } from 'Common/QuokkaLater';

const lower = s => String(s || '').toLowerCase(),
	pad = n => String(n).padStart(2, '0'),
	isoDay = d => `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}`,
	dayOf = s => { const [y, m, d] = s.split('-').map(Number); return new Date(y, m - 1, d); },
	today = () => isoDay(new Date()),
	inDays = n => { const d = new Date(); d.setDate(d.getDate() + n); return isoDay(d); };

/** a due day before today (the local day, not UTC's) */
export const isLate = day => !!day && day < today();

export const tasksDue = ko.observable(0);          // due today or before: the number next to "Da fare"
export const taskDues = ko.observable({});         // {Message-ID: day}, for the open email
export const tasksOpen = ko.observable(false);

/** "oggi", "domani", "gio 26 nov" */
export const dueLabel = (day, inSentence = false) => {
	if (!day) return '';
	const word = key => { const w = i18n(key); return inSentence ? w.charAt(0).toLowerCase() + w.slice(1) : w; };
	if (day === today()) return word('QUOKKA/WHEN_TODAY');
	if (day === inDays(1)) return word('QUOKKA/WHEN_TOMORROW');
	return new Intl.DateTimeFormat(document.documentElement.lang || undefined, { weekday: 'short', day: 'numeric', month: 'short' })
		.format(dayOf(day));
};

export const refreshDue = () => rl.pluginRemoteRequest((iError, oData) => {
	const r = oData?.Result;
	if (!iError && r && !r.error) {
		tasksDue(r.due || 0);
		taskDues(r.dues || {});
	}
}, 'QuokkaTaskDue', {});

const bare = id => lower(id).replace(/^<|>$/g, '');
export const dueOf = messageId => {
	const dues = taskDues(), key = Object.keys(dues).find(k => bare(k) === bare(messageId));
	return key ? dues[key] : '';
};

/**
 * Choose a due date for an email ({account ('' = the open mailbox), folder, uid, subject, due}): it gets the star.
 * Ticking "anche in Kooka" puts the deadline in Kooka too (Pocket ID sign-ins with Kooka).
 */
export const editDue = (task, done) => showScreenPopup(QuokkaWhenPopupView, ['due', (day, opts) => {
	rl.pluginRemoteRequest((iError, oData) => {
		const r = oData?.Result;
		if (iError || !r || r.error) {
			alert(i18n('QUOKKA/TASK_FAILED'));
			return;
		}
		refreshDue();
		done?.(day);
		day && notice(i18n('QUOKKA/TASK_DUE_SET', { WHEN: dueLabel(day, true) }));
		opts?.kooka && day && rl.pluginRemoteRequest((e2, d2) => {
			const k = d2?.Result;
			(e2 || !k || k.error) && alert(i18n('QUOKKA/TASK_KOOKA_FAILED'));
		}, 'QuokkaExtrasToKooka', { title: task.subject || i18n('QUOKKA/TASKS'), dueDate: day, notes: task.from || '' });
	}, 'QuokkaTaskSet', { account: task.account || '', folder: task.folder || 'INBOX', uid: task.uid, due: day,
		subject: task.subject || '' }, 30000);
}, task.due || '']);

/** Done: the star goes ($Completed comes); the email stays where it is */
export const taskDone = (task, done) => rl.pluginRemoteRequest((iError, oData) => {
	if (iError || oData?.Result?.error) {
		alert(i18n('QUOKKA/TASK_FAILED'));
		return;
	}
	refreshDue();
	done?.();
}, 'QuokkaTaskDone', { account: task.account || '', folder: task.folder || 'INBOX', uid: task.uid }, 30000);

// ---------- the panel ----------

const items = ko.observableArray([]),
	loading = ko.observable(false),
	failed = ko.observable(''),            // '' | 'down' | names of the mailboxes that did not answer
	vm = {
		tr: key => (translateTrigger(), i18n(key)),
		loading, failed,
		several: hasMailboxes,
		groups: ko.computed(() => {
			translateTrigger();
			const t = today(), week = inDays(7), list = items(),
				g = [['QUOKKA/TASKS_LATE', m => m.due() && m.due() < t], ['QUOKKA/WHEN_TODAY', m => m.due() === t],
					['QUOKKA/TASKS_WEEK', m => m.due() > t && m.due() <= week], ['QUOKKA/TASKS_LATER', m => m.due() > week],
					['QUOKKA/TASKS_NO_DUE', m => !m.due()]];
			return g.map(([key, test]) => ({ title: i18n(key), late: 'QUOKKA/TASKS_LATE' === key, items: list.filter(test) }))
				.filter(x => x.items.length);
		}),
		empty: ko.computed(() => !loading() && !failed() && !items().length),
		close: () => closeTasks(),
		reload: () => load(),
		open: m => {
			closeTasks();
			openUnified({ account: m.account, folder: m.folder, uid: m.uid, unseen: ko.observable(false) });
		},
		done: m => taskDone(m, () => {
			items.remove(m);
			notice(i18n('QUOKKA/TASK_DONE'));
			MessagelistUserStore.reload();
			hasMailboxes() && loadUnified();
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
		dueText: ko.computed(() => (translateTrigger(), due() ? dueLabel(due()) : '')),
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

const place = () => {
	if (!panel) return;
	const left = document.getElementById('rl-left');
	panel.style.left = !ThemeStore.isMobile() && left && !leftPanelDisabled() ? left.getBoundingClientRect().right + 'px' : '';
};

const check = '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M20 6 9 17l-5-5"></path></svg>';
const build = () => {
	panel = document.createElement('section');
	panel.id = 'quokka-tasks';
	panel.hidden = true;
	panel.innerHTML = `<div class="qc-bar"><button type="button" class="qc-back" data-bind="click: close"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="m15 18-6-6 6-6"></path></svg><span data-bind="text: tr('QUOKKA/TAB_MAIL')"></span></button>
<b class="qc-title" data-bind="text: tr('QUOKKA/TASKS')"></b>
<button type="button" class="qt-reload" data-bind="click: reload, attr: {title: tr('MESSAGE_LIST/BUTTON_RELOAD')}, css: {busy: loading}"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M21 12a9 9 0 1 1-3-6.7L21 8"></path><path d="M21 3v5h-5"></path></svg></button></div>
<div class="qt-body">
<p class="qt-intro" data-bind="text: tr('QUOKKA/TASKS_INTRO')"></p>
<p class="qt-state" data-bind="visible: loading() && !groups().length, text: tr('GLOBAL/LOADING')"></p>
<p class="qt-state qt-error" data-bind="visible: 'down' === failed(), text: tr('QUOKKA/TASKS_DOWN')"></p>
<p class="qt-state qt-error" data-bind="visible: failed() && 'down' !== failed(), text: tr('QUOKKA/TASKS_SOME_FAILED') + ' ' + failed()"></p>
<div class="qt-empty" data-bind="visible: empty">${check}<span data-bind="text: tr('QUOKKA/TASKS_EMPTY')"></span></div>
<!-- ko foreach: groups -->
<h3 data-bind="text: title, css: {late: late}"></h3>
<ul class="qt-list" data-bind="foreach: items">
<li class="qt-item">
<button type="button" class="qt-done" data-bind="click: $root.done, attr: {title: $root.tr('QUOKKA/TASK_MARK_DONE')}">${check}</button>
<a href="#" class="qt-main" data-bind="click: $root.open">
<span class="qt-top"><span class="qt-box" data-bind="visible: $root.several, style: {background: color}, attr: {title: boxName}"></span><b data-bind="text: subject || $root.tr('QUOKKA/NO_SUBJECT')"></b></span>
<small><span data-bind="text: sender"></span><!-- ko if: where --> · <span data-bind="text: where"></span><!-- /ko --></small>
</a>
<button type="button" class="qt-due" data-bind="click: $root.due, css: {late: late, set: due}"><svg viewBox="0 0 24 24" aria-hidden="true"><rect x="3" y="4" width="18" height="18" rx="2"></rect><path d="M16 2v4M8 2v4M3 10h18"></path></svg><span data-bind="text: dueText() || $root.tr('QUOKKA/TASK_ADD_DUE')"></span></button>
</li>
</ul>
<!-- /ko -->
</div>`;
	document.body.append(panel);
	ko.applyBindingAccessorsToNode(panel, { with: () => vm }, vm);   // its children are the template
	addEventListener('resize', place);
	leftPanelDisabled.subscribe(place);
};

export const openTasks = () => {
	panel || build();
	closeCalendar();
	place();
	panel.hidden = false;
	tasksOpen(true);
	document.documentElement.classList.add('quokka-tasks-open');
	ThemeStore.isMobile() && leftPanelDisabled(true);
	load();
};

export const closeTasks = () => {
	if (panel && !panel.hidden) {
		panel.hidden = true;
		tasksOpen(false);
		document.documentElement.classList.remove('quokka-tasks-open');
	}
};

// "Da fare" in the column opens it; the calendar, another folder, the bottom menu close it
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
