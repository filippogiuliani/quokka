import { i18n } from 'Common/Translator';
import { showScreenPopup } from 'Knoin/Knoin';
import { QuokkaWhenPopupView } from 'View/Popup/QuokkaWhen';

/**
 * Quokka: snooze emails and send one later. The worker does both (worker/later.py), also with Quokka closed:
 * the snoozed emails wait in the mailbox's "Posticipate" folder and come back to the inbox unread at that time;
 * an email to send later waits in "Programmate" (deleting it there cancels it).
 */
const lang = () => (document.documentElement.lang || 'it').slice(0, 2);

const fmt = date => new Intl.DateTimeFormat(document.documentElement.lang || undefined,
	{ weekday: 'long', day: 'numeric', month: 'long', hour: '2-digit', minute: '2-digit' }).format(date);

/**
 * @param {Array} groups [{account ('' = the open mailbox), folder, uids}]
 * @param {Function} done called with true once every group is snoozed
 */
export const snoozeEmails = (groups, done) => {
	groups = groups.filter(g => g.uids?.length);
	groups.length && showScreenPopup(QuokkaWhenPopupView, ['snooze', date => {
		let left = groups.length, failed = '';
		groups.forEach(g => rl.pluginRemoteRequest((iError, oData) => {
			const r = oData?.Result;
			if (iError || !r || r.error) {
				failed = failed || (r?.error === 'no_message_id' ? 'QUOKKA/SNOOZE_NO_ID' : 'QUOKKA/SNOOZE_FAILED');
			}
			if (!--left) {
				failed ? alert(i18n(failed)) : notice(i18n('QUOKKA/SNOOZED', { WHEN: fmt(date) }));
				done?.(!failed);
			}
		}, 'QuokkaSnooze', { account: g.account || '', folder: g.folder || 'INBOX', uids: g.uids.map(Number),
			until: date.toISOString(), lang: lang() }, 60000));
	}]);
};

/** "when?", then save the email in "Programmate" and tell the worker (dev/View/Popup/Compose.js gives the rest) */
export const chooseSendTime = then => showScreenPopup(QuokkaWhenPopupView, ['send', then]);

export const scheduleFolder = () => new Promise((resolve, reject) => rl.pluginRemoteRequest((iError, oData) => {
	const folder = oData?.Result?.folder;
	iError || !folder ? reject(new Error(i18n('QUOKKA/SCHEDULE_FAILED'))) : resolve(folder);
}, 'QuokkaScheduleFolder', { lang: lang() }, 30000));

export const schedule = (folder, uid, from, date) => new Promise((resolve, reject) => rl.pluginRemoteRequest((iError, oData) => {
	const r = oData?.Result;
	iError || !r || r.error ? reject(new Error(i18n('QUOKKA/SCHEDULE_FAILED'))) : resolve(r);
}, 'QuokkaSchedule', { folder, uid, from, at: date.toISOString() }, 30000));

export const scheduledNotice = date => notice(i18n('QUOKKA/SCHEDULED', { WHEN: fmt(date) }));

/** A short line at the bottom for a few seconds (no popup to close) */
export const notice = text => {
	const el = document.createElement('div');
	el.className = 'quokka-notice';
	el.setAttribute('role', 'status');
	el.textContent = text;
	document.body.append(el);
	setTimeout(() => el.classList.add('out'), 3500);
	setTimeout(() => el.remove(), 4200);
};
