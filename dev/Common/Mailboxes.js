// Quokka: a person's mailboxes in the column, each with its folders (as Outlook). The folders and unread counts of the
// mailboxes not shown come from the worker's index (worker/inbox.py, through plugins/quokka-extras: QuokkaBoxes).
import ko from 'ko';

import { AccountUserStore } from 'Stores/User/Account';
import { FolderUserStore } from 'Stores/User/Folder';
import { MessagelistUserStore } from 'Stores/User/Messagelist';
import { mailBox } from 'Common/Links';
import { getFolderHashFromCacheList, getFolderFromCacheList, getFolderInboxName } from 'Common/Cache';
import { i18n, getNotification, translateTrigger } from 'Common/Translator';
import { UNUSED_OPTION_VALUE } from 'Common/Consts';

import Remote from 'Remote/User/Fetch';
import { MessageUserStore } from 'Stores/User/Message';
import { SettingsUserStore } from 'Stores/User/Settings';
import { ContactUserStore } from 'Stores/User/Contact';
import { loadFolders, resetSystemFolders } from 'Model/FolderCollection';
import { loadAccountsAndIdentities } from 'Common/UtilsUser';

const
	// one per mailbox, in the order of Settings → Accounts: told apart by lightness too, not only by hue
	COLORS = ['#1d4ed8', '#7c3aed', '#0f766e', '#c2410c', '#be185d', '#4d7c0f', '#0369a1', '#a16207', '#6b7280'],
	REFRESH = 60000,
	deferred = { deferEvaluation: true },
	lower = s => String(s || '').toLowerCase();

export const boxUnread = ko.observable({});              // {mailbox (lower case): unread} of the INBOXes
export const boxFolders = ko.observable({});            // {mailbox (lower case): [{name, delim, role, unseen, selectable}]}

// Outlook's way: every mailbox in the column with its folders, each one closed or open (remembered on this device).
// Never touched: open on a computer, closed on a phone (a long column of folders to swipe through)
const COLLAPSED = 'quokka.collapsed', collapsedOf = {};
const collapsedSaved = (() => {
	try {
		const v = JSON.parse(localStorage.getItem(COLLAPSED) || '{}');
		return Array.isArray(v) ? Object.fromEntries(v.map(k => [k, true])) : v;   // before: the list of the closed ones
	} catch (e) { return {}; }
})();
const collapsed = email => collapsedOf[lower(email)] || (collapsedOf[lower(email)] = (() => {
	const key = lower(email),
		o = ko.observable(key in collapsedSaved ? !!collapsedSaved[key] : matchMedia('(max-width: 1023px)').matches);
	o.subscribe(v => {
		collapsedSaved[key] = v;
		try { localStorage.setItem(COLLAPSED, JSON.stringify(collapsedSaved)); } catch (e) { /* storage off: not remembered */ }
	});
	return o;
})());

const ROLE_ICONS = { inbox: '📥', sent: '📧', drafts: '🗎', junk: '⚠', trash: '🗑', archive: '🗄' },
	ROLE_LABELS = { inbox: 'INBOX_NAME', sent: 'SENT_NAME', drafts: 'DRAFTS_NAME', junk: 'SPAM_NAME', trash: 'TRASH_NAME', archive: 'ARCHIVE_NAME' },
	ROLE_STORES = { sent: 'sentFolder', drafts: 'draftsFolder', junk: 'spamFolder', trash: 'trashFolder', archive: 'archiveFolder' },
	roleLabel = role => i18n('FOLDER_LIST/' + ROLE_LABELS[role]),
	// the folder of this role in the mailbox shown (its full name), '' when it has none
	roleFolder = role => {
		const name = 'inbox' === role ? getFolderInboxName() : FolderUserStore[ROLE_STORES[role]]?.();
		return name && UNUSED_OPTION_VALUE !== name && getFolderFromCacheList(name) ? name : '';
	};

/** The folders of a mailbox that is not the one shown, as the worker saw them: a tree, its system folders first */
const remoteFolders = email => ko.computed(() => {
	translateTrigger();
	const list = boxFolders()[lower(email)] || [{ name: 'INBOX', delim: '', role: 'inbox', unseen: null, selectable: true }];
	return list.map(f => {
		let parts = f.delim ? f.name.split(f.delim) : [f.name];
		if (1 < parts.length && 'INBOX' === parts[0].toUpperCase()) parts = parts.slice(1);   // "INBOX.Clienti": a folder
		return {
			...f,
			label: f.role ? roleLabel(f.role) : parts[parts.length - 1],
			icon: ROLE_ICONS[f.role] || null,
			unread: f.unseen || null,
			indent: (f.role ? 0 : parts.length - 1) * 14 + 6 + 'px'
		};
	});
}, null, deferred);

/** The person's mailboxes: {email, name, letter, color, unread, closedUnread, current, collapsed, folders} */
export const mailboxes = ko.computed(() => {
	const list = AccountUserStore(),
		firsts = list.map(a => (a.label() || a.email).trim().charAt(0).toUpperCase());
	return list.map((a, i) => {
		const name = a.label() || a.email,
			// two mailboxes with the same first letter: two letters each
			letter = 1 < firsts.filter(f => f === firsts[i]).length
				? firsts[i] + (name.trim().charAt(1) || '').toLowerCase() : firsts[i];
		return {
			email: a.email, name, letter,
			color: COLORS[i % COLORS.length],
			unread: ko.computed(() => boxUnread()[lower(a.email)] || 0),
			// closed: the new emails of the whole mailbox, its inbox and its own folders (not junk, trash and the like)
			closedUnread: ko.computed(() => (boxUnread()[lower(a.email)] || 0)
				+ (boxFolders()[lower(a.email)] || []).filter(f => !f.role && f.selectable && 'INBOX' !== f.name.toUpperCase())
					.reduce((n, f) => n + (f.unseen || 0), 0)),
			current: ko.computed(() => lower(AccountUserStore.email()) === lower(a.email)),
			collapsed: collapsed(a.email),
			folders: remoteFolders(a.email)
		};
	});
}, null, deferred);

export const hasMailboxes = ko.computed(() => 1 < mailboxes().length, null, deferred);

/** The name of the mailbox shown, for the heading, '' with only one */
export const mailboxTitle = ko.computed(() => hasMailboxes() ? mailboxes().find(b => b.current())?.name || '' : '', null, deferred);

let timer = 0;

/** The unread counts and the folders of every mailbox, for the column (again every minute) */
export const loadBoxes = () => {
	if (!hasMailboxes()) return;
	clearTimeout(timer);
	timer = setTimeout(() => loadBoxes(), REFRESH);
	rl.pluginRemoteRequest((iError, oData) => {
		const r = oData?.Result;
		if (iError || !r?.available) return;           // the worker does not answer: the column as it was
		boxUnread(Object.fromEntries(Object.entries(r.unread || {}).map(([k, v]) => [lower(k), v])));
		boxFolders(Object.fromEntries(Object.entries(r.folders || {}).map(([k, v]) => [lower(k), v])));
	}, 'QuokkaBoxes');
};

/**
 * To another of the person's mailboxes without reloading the page: the server switches, then here its settings,
 * folders, identities and contacts take the place of the other mailbox's, and `then` runs (e.g. open an email).
 * Anything kept from the other mailbox (open email, cached bodies: uids repeat across mailboxes) goes.
 * Should something fail half way, the page starts again in the new mailbox, as before.
 */
const switchTo = (email, then) => {
	AccountUserStore.loading(true);
	Remote.request('AccountSwitch', (iError, oData) => {
		if (iError) {
			AccountUserStore.loading(false);
			alert(getNotification(iError).replace('%EMAIL%', email));
			return;
		}
		try {
			const { QuokkaToken, ...settings } = oData?.Result || {};
			QuokkaToken && rl.settings.setToken(QuokkaToken);
			Object.entries(settings).forEach(([key, value]) => rl.settings.set(key, value));
			AccountUserStore.email(rl.settings.get('Email') || email);
			MessageUserStore.message(null);
			[...(MessageUserStore.bodiesDom()?.children || [])].forEach(el => el.remove());
			MessagelistUserStore([]);
			resetSystemFolders();
			SettingsUserStore.init();
			ContactUserStore.init();
		} catch (e) {
			console.error(e);
			location.reload();
			return;
		}
		loadFolders((ok, error) => {
			AccountUserStore.loading(false);
			if (!ok) {
				console.error('Quokka: the folders of ' + email + ' did not load', error);
				location.reload();
				return;
			}
			loadAccountsAndIdentities();
			setTimeout(then, 1);       // out of loadFolders' promise: a failure there is not a failure of the folders
		});
	}, { Email: email });
};

/** Go to a mailbox address; when it is the one already shown (another mailbox now), the list is read again */
const go = hash => {
	const bare = h => String(h || '').replace(/^[#/]+/, '');
	if (bare(location.hash) === bare(hash)) {
		MessagelistUserStore.reload(true, true);
	}
	hasher.setHash(hash);
};

const inboxHash = () => getFolderHashFromCacheList(getFolderInboxName());

/** An email {account, folder, uid}: opened in its mailbox (switching to it when it is another one) */
export const openMessage = msg => {
	// in its own folder (that mailbox's Trash, Sent…): its hash is known once the folders of that mailbox are
	const open = () => {
			const folder = getFolderFromCacheList('INBOX' === msg.folder.toUpperCase() ? getFolderInboxName() : msg.folder);
			// a folder Quokka does not show (not subscribed): said, never another email with the same number
			if (!folder) {
				alert(i18n('QUOKKA/SEARCH_FOLDER_HIDDEN', { FOLDER: msg.folder }));
				return;
			}
			go(mailBox(folder.fullNameHash, 1, MessagelistUserStore.listSearch(), 0, msg.uid));
		};
	lower(msg.account) === lower(AccountUserStore.email()) ? open() : switchTo(msg.account, open);
};

/** A folder of a mailbox in the column: that mailbox alone, in that folder */
export const openBoxFolder = (box, folder) => {
	const hash = () => getFolderHashFromCacheList('inbox' === folder.role ? getFolderInboxName()
		: (folder.role && roleFolder(folder.role)) || folder.name) || inboxHash();
	box.current() ? go(mailBox(hash())) : switchTo(box.email, () => go(mailBox(hash())));
};

// the counts in the column: when the mailboxes are known, then every minute
ko.computed(() => {
	hasMailboxes() && setTimeout(() => loadBoxes(), 1);
}).extend({ throttle: 100 });
