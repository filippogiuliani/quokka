import { addObservablesTo } from 'External/ko';
import { i18n, translateTrigger } from 'Common/Translator';
import { AbstractViewPopup } from 'Knoin/AbstractViews';
import { SettingsGet } from 'Common/Globals';

/**
 * Quokka: "when?" for snoozing emails and for sending one later. A few usual times with one tap (later today,
 * tomorrow morning, the weekend, next week), or a day and time of one's choice. The chosen time goes to the
 * callback as a Date; the sorter does the rest (sorter/later.py).
 */
const at = (date, hour) => {
	const d = new Date(date);
	d.setHours(hour, 0, 0, 0);
	return d;
};
const inDays = n => {
	const d = new Date();
	d.setDate(d.getDate() + n);
	return d;
};
const pad = n => String(n).padStart(2, '0');
const isoDay = d => `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}`;
const localInput = d => `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}T${pad(d.getHours())}:${pad(d.getMinutes())}`;

export class QuokkaWhenPopupView extends AbstractViewPopup {
	constructor() {
		super('QuokkaWhen');
		this.tr = key => (translateTrigger(), i18n(key));
		addObservablesTo(this, {
			title: '',
			custom: '',
			customDay: '',
			error: '',
			dayOnly: false,         // a due date: a day, no time
			canClear: false,        // "No due date" (it had one)
			kooka: false,           // "also in Kooka" ticked
			hasKooka: false
		});
		this.presets = ko.observableArray([]);
		this.fDone = null;
	}

	/**
	 * @param {string} kind 'snooze' | 'send' | 'due'
	 * @param {Function} done called with the chosen Date; for 'due' with the day ('YYYY-MM-DD', '' = none) and {kooka}
	 * @param {string} current 'due': the due date it has now
	 */
	onShow(kind, done, current = '') {
		this.fDone = done;
		this.error('');
		this.dayOnly('due' === kind);
		if ('due' === kind) {
			this.title(i18n('QUOKKA/WHEN_DUE_TITLE'));
			this.canClear(!!current);
			this.kooka(false);
			this.hasKooka(!!SettingsGet('QuokkaCalendarUrl'));
			const now = new Date(), day = now.getDay(),
				list = [['QUOKKA/WHEN_TODAY', now], ['QUOKKA/WHEN_TOMORROW', inDays(1)]];
			if (day >= 1 && day <= 3) {                       // Monday to Wednesday: this Friday
				list.push(['QUOKKA/WHEN_FRIDAY', inDays(5 - day)]);
			}
			list.push(['QUOKKA/WHEN_NEXT_MONDAY', inDays(((8 - day) % 7) || 7)]);
			const fmt = new Intl.DateTimeFormat(document.documentElement.lang || undefined, { weekday: 'short', day: 'numeric', month: 'short' });
			this.presets(list.map(([key, date]) => ({ label: i18n(key), when: fmt.format(date), date: isoDay(date) })));
			this.customDay(current || isoDay(inDays(1)));
			return;
		}
		this.title(i18n(kind === 'send' ? 'QUOKKA/WHEN_SEND_TITLE' : 'QUOKKA/WHEN_SNOOZE_TITLE'));
		const now = new Date(), day = now.getDay(),
			list = [];
		if (now.getHours() < 17) {
			list.push(['QUOKKA/WHEN_LATER_TODAY', at(now, 18)]);
		}
		list.push(['QUOKKA/WHEN_TOMORROW_MORNING', at(inDays(1), 8)]);
		if (kind === 'send') {
			list.push(['QUOKKA/WHEN_TOMORROW_AFTERNOON', at(inDays(1), 14)]);
		}
		if (day >= 1 && day <= 4) {                          // Monday to Thursday: this Saturday
			list.push(['QUOKKA/WHEN_WEEKEND', at(inDays(6 - day), 9)]);
		}
		list.push(['QUOKKA/WHEN_NEXT_WEEK', at(inDays(((8 - day) % 7) || 7), 8)]);   // next Monday
		const fmt = new Intl.DateTimeFormat(document.documentElement.lang || undefined,
			{ weekday: 'short', day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' });
		this.presets(list.map(([key, date]) => ({ label: i18n(key), when: fmt.format(date), date })));
		this.custom(localInput(at(inDays(1), 8)));
	}

	pick(preset) {
		this.choose(preset.date);
	}

	pickCustom() {
		if (this.dayOnly()) {
			/^\d{4}-\d{2}-\d{2}$/.test(this.customDay()) ? this.choose(this.customDay()) : this.error(i18n('QUOKKA/WHEN_PAST'));
			return;
		}
		const date = new Date(this.custom());
		if (isNaN(date) || date <= new Date()) {
			this.error(i18n('QUOKKA/WHEN_PAST'));
			return;
		}
		this.choose(date);
	}

	clearDue() {
		this.choose('');
	}

	choose(date) {
		const done = this.fDone;
		this.fDone = null;
		this.close();
		done?.(date, { kooka: this.kooka() });
	}
}
