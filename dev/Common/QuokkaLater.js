import { i18n } from 'Common/Translator';
import { showScreenPopup } from 'Knoin/Knoin';
import { QuokkaWhenPopupView } from 'View/Popup/QuokkaWhen';

/**
 * Quokka: send an email later. plugins/quokka-extras (Later.php) does it, also with Quokka closed: the email waits
 * in "Programmate" (deleting it there cancels it).
 */
const lang = () => (document.documentElement.lang || 'it').slice(0, 2);

const fmt = date => new Intl.DateTimeFormat(document.documentElement.lang || undefined,
	{ weekday: 'long', day: 'numeric', month: 'long', hour: '2-digit', minute: '2-digit' }).format(date);

/** "when?", then save the email in "Programmate" and say when (dev/View/Popup/Compose.js gives the rest) */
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
