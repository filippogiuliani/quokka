// Quokka: what Quokka adds to an open email, on SnappyMail's own message view: the sender's initial, "Unsubscribe"
// next to the sender, Reply / Reply all / Forward with words, the signs of a scam, an invitation (Kooka) and what a
// bill says (to Pelican, its deadline to Kooka). The texts are QUOKKA/… in the interface's translations.
(() => {
	const i18n = (...args) => rl.i18n(...args),
		fragment = html => { const t = document.createElement('template'); t.innerHTML = html.trim(); return t.content; };

	// ---------- a bill: amount, due date, period ----------
	const { readBill, euros, dayMonth } = (() => {
		// Quokka: what a bill says, read from its text: the amount, the due date, the period. The patterns read Italian bills
		// (the words and month names below are what Italian utilities write); the results are shown in the interface's language.

		const MONTHS = ['gennaio', 'febbraio', 'marzo', 'aprile', 'maggio', 'giugno', 'luglio', 'agosto', 'settembre',
			'ottobre', 'novembre', 'dicembre'];
		const MONTH = MONTHS.join('|');

		const pad = n => String(n).padStart(2, '0');

		/** "84,30" / "1.234,56" / "84.30" → 84.3 */
		const number = s => {
			s = s.replace(/\s/g, '');
			if (/,\d{1,2}$/.test(s)) s = s.replace(/\./g, '').replace(',', '.');
			else s = s.replace(/,/g, '');
			const n = parseFloat(s);
			return isFinite(n) ? n : null;
		};

		/** The amount to pay: the euros near "importo", "totale", "da pagare", else the first sum in euros. */
		const billAmount = text => {
			const money = '(\\d{1,3}(?:[.\\s]\\d{3})*(?:,\\d{1,2})?|\\d+(?:[.,]\\d{1,2})?)';
			const near = new RegExp('(?:importo|totale|da pagare|ammontare|addebit\\w*)[^\\d€]{0,40}(?:€|eur(?:o)?)?\\s*' + money + '\\s*(?:€|eur(?:o)?)?', 'i');
			const any = new RegExp('(?:€\\s*' + money + ')|(?:' + money + '\\s*(?:€|eur(?:o)?\\b))', 'i');
			let m = text.match(near);
			let n = m && number(m[1]);
			if (n === null || n === undefined) {
				m = text.match(any);
				n = m && number(m[1] || m[2]);
			}
			return n ? n : null;
		};

		/** A date as YYYY-MM-DD from "05/12/2026", "5-12-26", "5 dicembre 2026", "5 dicembre" (this year or the next). */
		const parseDate = (s, today = new Date()) => {
			let m = s.match(/(\d{1,2})[/.-](\d{1,2})[/.-](\d{2,4})/);
			if (m) {
				let y = +m[3];
				if (y < 100) y += 2000;
				const d = +m[1], mo = +m[2];
				return (d >= 1 && d <= 31 && mo >= 1 && mo <= 12) ? `${y}-${pad(mo)}-${pad(d)}` : null;
			}
			m = s.match(new RegExp('(\\d{1,2})\\s+(' + MONTH + ')(?:\\s+(\\d{4}))?', 'i'));
			if (m) {
				const mo = MONTHS.indexOf(m[2].toLowerCase()) + 1;
				let y = m[3] ? +m[3] : today.getFullYear();
				// "5 gennaio" read in December is next year's
				if (!m[3] && new Date(y, mo - 1, +m[1]) < new Date(today.getFullYear(), today.getMonth(), today.getDate() - 31)) y++;
				return `${y}-${pad(mo)}-${pad(+m[1])}`;
			}
			return null;
		};

		/** The due date: the date after "scadenza", "entro il", "da pagare entro"… */
		const billDue = (text, today) => {
			const m = text.match(new RegExp('(?:scadenza|scade(?:nte)?|entro (?:il|e non oltre il)?|pagare entro|data di pagamento)[^\\d]{0,30}'
				+ '((?:\\d{1,2}[/.-]\\d{1,2}[/.-]\\d{2,4})|(?:\\d{1,2}\\s+(?:' + MONTH + ')(?:\\s+\\d{4})?))', 'i'));
			return m ? parseDate(m[1], today) : null;
		};

		/** The period: "novembre 2026", "periodo ottobre-novembre 2026"… */
		const billPeriod = text => {
			const m = text.match(new RegExp('(?:periodo|relativa al|di|bolletta di|fattura di)\\s+(?:(?:' + MONTH + ')\\s*[-–/]\\s*)?((?:' + MONTH + ')\\s+\\d{4})', 'i'));
			return m ? m[1].charAt(0).toUpperCase() + m[1].slice(1).toLowerCase() : null;
		};

		/** {amount, due, period} for a bill's text (each null when not found) */
		const readBill = (text, today) => {
			text = (text || '').replace(/ /g, ' ');
			return { amount: billAmount(text), due: billDue(text, today), period: billPeriod(text) };
		};

		const lang = () => document.documentElement.lang || undefined;

		/** 84.3 → "84,30 €" (as the interface's language writes euros) */
		const euros = n => n.toLocaleString(lang(), { style: 'currency', currency: 'EUR' });

		/** "2026-12-05" → "5 December" / "5 dicembre" (with the year when it is not this year's) */
		const dayMonth = (iso, today = new Date()) => {
			const [y, mo, d] = iso.split('-').map(Number);
			return new Date(y, mo - 1, d).toLocaleDateString(lang(),
				y !== today.getFullYear() ? { day: 'numeric', month: 'long', year: 'numeric' } : { day: 'numeric', month: 'long' });
		};
		return { readBill, euros, dayMonth };
	})();

	// ---------- the signs of a scam ----------
	const { suspiciousReasons } = (() => {
		// Quokka: why an email may be a scam (phishing). Signs only, never a verdict: the page says "may be".
		// The list of brands is the one Italian families meet most; add yours.
		//   - the mail server checked the sender and it failed (DMARC; or SPF "fail" without a good DKIM);
		//   - the name says a bank, Poste, a courier… but the address is from another domain;
		//   - the name is itself an address, different from the real one ("info@banca.it" <x@altro.com>);
		//   - a link shows the address of one of those companies but leads elsewhere, or to a bare IP address.

		/** Who is often impersonated, and the domains they really write from */
		const BRANDS = [
			['Poste Italiane|Poste|PostePay|BancoPosta', 'poste.it posteitaliane.it postepay.it'],
			['Intesa Sanpaolo|Intesa', 'intesasanpaolo.com intesasanpaolo.it'],
			['UniCredit', 'unicredit.it unicredit.eu unicreditgroup.eu'],
			['BPER', 'bper.it'],
			['Banco BPM', 'bancobpm.it'],
			['Fineco', 'finecobank.com fineco.it'],
			['Mediolanum', 'bancamediolanum.it mediolanum.it'],
			['BNL', 'bnl.it'],
			['Crédit Agricole|Credit Agricole', 'credit-agricole.it'],
			['ING', 'ing.it ing.com'],
			['N26', 'n26.com'],
			['Revolut', 'revolut.com'],
			['Nexi', 'nexi.it'],
			['Satispay', 'satispay.com'],
			['PayPal', 'paypal.com paypal.it'],
			['Amazon', 'amazon.it amazon.com amazon.de amazon.fr amazon.es amazon.co.uk primevideo.com'],
			['Apple|iCloud', 'apple.com icloud.com'],
			['Microsoft|Outlook|Office 365', 'microsoft.com outlook.com live.com office.com'],
			['Netflix', 'netflix.com'],
			['Agenzia delle Entrate|Agenzia Entrate', 'agenziaentrate.it agenziaentrate.gov.it'],
			['INPS', 'inps.it inps.gov.it'],
			['Aruba', 'aruba.it'],
			['Enel', 'enel.it enel.com'],
			['Telepass', 'telepass.com telepass.it'],
			['DHL', 'dhl.com dhl.it'],
			['BRT|Bartolini', 'brt.it'],
			['GLS', 'gls-italy.com gls-group.eu gls-group.com'],
			['SDA', 'sda.it'],
			['UPS', 'ups.com'],
			['FedEx', 'fedex.com'],
			['Vodafone', 'vodafone.it vodafone.com'],
			['TIM', 'tim.it telecomitalia.it'],
			['WindTre|Wind Tre', 'windtre.it'],
			['Iliad', 'iliad.it'],
			['Facebook|Meta', 'facebookmail.com facebook.com meta.com'],
			['Instagram', 'instagram.com mail.instagram.com'],
			['WhatsApp', 'whatsapp.com']
		].map(([names, domains]) => ({
			label: names.split('|')[0],
			re: new RegExp('(^|[^\\p{L}\\p{N}])(' + names.replace(/ /g, '\\s+') + ')($|[^\\p{L}\\p{N}])', 'iu'),
			domains: domains.split(' ')
		}));

		const hostOf = address => (address || '').split('@').pop().toLowerCase().replace(/\.$/, '');

		const within = (host, domain) => host === domain || host.endsWith('.' + domain);

		/** "a.b.poste.it" → "poste.it"; "x.gov.it" style second levels keep one more part */
		const baseDomain = host => {
			const parts = host.split('.');
			const n = /^(gov|co|com|org|net|edu|ac)$/.test(parts[parts.length - 2] || '') ? 3 : 2;
			return parts.slice(-n).join('.');
		};

		const brandOfHost = host => BRANDS.find(b => b.domains.some(d => within(host, d)));

		const urlHost = href => {
			try {
				return new URL(href).hostname.toLowerCase();
			} catch (e) {
				return '';
			}
		};

		/** The reasons (sentences in the interface's language) why this email looks like a scam; [] when nothing is odd */
		const suspiciousReasons = message => {
			const reasons = [],
				from = message.from?.[0],
				email = (from?.email || '').toLowerCase(),
				host = hostOf(email),
				name = (from?.name || '').trim();
			if (!host) {
				return reasons;
			}

			// 1. what the mail server checked when the email arrived
			const dmarc = message.dmarc?.[0]?.[0], dkim = message.dkim?.[0]?.[0], spf = message.spf?.[0]?.[0];
			if ('fail' === dmarc) {
				reasons.push(i18n('QUOKKA/SCAM_DMARC', { HOST: host }));
			} else if ('fail' === spf && 'pass' !== dkim) {
				reasons.push(i18n('QUOKKA/SCAM_SPF', { HOST: host }));
			}

			// 2. a name that is an address, not the real one
			const nameAddress = name.match(/[\w.+-]+@([\w-]+\.)+[a-z]{2,}/i)?.[0]?.toLowerCase();
			if (nameAddress && nameAddress !== email && baseDomain(hostOf(nameAddress)) !== baseDomain(host)) {
				reasons.push(i18n('QUOKKA/SCAM_NAME_ADDRESS', { NAME: nameAddress, EMAIL: email }));
			}

			// 3. a known name, a domain that isn't theirs
			const brand = BRANDS.find(b => b.re.test(name));
			if (brand && !brand.domains.some(d => within(host, d))) {
				reasons.push(i18n('QUOKKA/SCAM_BRAND', { BRAND: brand.label, HOST: host }).replace('%BRAND%', brand.label));
			}

			// 4. links that show one address and lead to another
			const html = message.html?.() || '';
			if (html) {
				const doc = new DOMParser().parseFromString(html, 'text/html');
				const seen = new Set();
				for (const a of doc.querySelectorAll('a[href]')) {
					const href = a.getAttribute('href') || '';
					if (!/^https?:/i.test(href)) continue;
					const to = urlHost(href);
					if (!to) continue;
					if (/^\d{1,3}(\.\d{1,3}){3}$/.test(to) && !seen.has(to)) {
						seen.add(to);
						reasons.push(i18n('QUOKKA/SCAM_IP_LINK', { HOST: to }));
						continue;
					}
					const shown = (a.textContent || '').trim().match(/^(https?:\/\/)?((?:[a-z0-9-]+\.)+[a-z]{2,})(?=$|[\/?#:\s])/i)?.[2]?.toLowerCase();
					const brandShown = shown && brandOfHost(shown);
					if (brandShown && baseDomain(shown) !== baseDomain(to) && !brandShown.domains.some(d => within(to, d)) && !seen.has(shown)) {
						seen.add(shown);
						reasons.push(i18n('QUOKKA/SCAM_LINK', { SHOWN: shown, TO: to }));
					}
				}
			}
			return reasons;
		};
		return { suspiciousReasons };
	})();

	// ---------- an invitation (.ics) ----------
	const { inviteCard } = (() => {
		// Quokka: an invitation in an email (.ics): what it is, what is already on at that time in Kooka, and the answer
		// (plugins/quokka-extras: QuokkaInvite, QuokkaInviteAnswer; Kooka is the calendar)

		const
			isIcs = a => /^(text\/calendar|application\/ics)$/i.test(a.mimeType || '') || /\.ics$/i.test(a.fileName || ''),
			lang = () => document.documentElement.lang || 'it',
			day = (iso, opts) => new Intl.DateTimeFormat(lang(), { timeZone: 'UTC', ...opts }).format(new Date(iso + 'T12:00:00Z')),
			longDay = iso => day(iso, { weekday: 'long', day: 'numeric', month: 'long', year: 'numeric' }),
			shortDay = iso => day(iso, { weekday: 'short', day: 'numeric', month: 'short' }),
			hours = (from, to) => from ? from + (to ? ' – ' + to : '') : '';

		/** When, in words: "giovedì 3 dicembre 2026 · 15:00 – 16:00", over days "gio 3 dic 15:00 – sab 5 dic 10:00" */
		const inviteWhen = e => {
			if (e.start.date === e.end.date) {
				return longDay(e.start.date) + ' · ' + (e.allDay ? i18n('QUOKKA/INVITE_ALL_DAY') : hours(e.start.time, e.end.time));
			}
			return shortDay(e.start.date) + (e.start.time ? ' ' + e.start.time : '') + ' – '
				+ shortDay(e.end.date) + (e.end.time ? ' ' + e.end.time : '');
		};

		const busyText = b => (b.all_day ? (b.date !== b.end_date ? shortDay(b.date) + ' – ' + shortDay(b.end_date) : i18n('QUOKKA/INVITE_ALL_DAY'))
			: hours(b.time, b.end_time)) + '  ' + b.title;

		/** The card for the email shown: null without an invitation. Follows the message (folder, uid). */
		const inviteCard = currentMessage => {
			const card = ko.observable(null);
			let shown = '';
			ko.computed(() => {
				const message = currentMessage(),
					key = message && message.attachments().some(isIcs) ? message.folder + '/' + message.uid : '';
				if (key === shown) return;
				shown = key;
				card(null);
				key && rl.pluginRemoteRequest((iError, oData) => {
					const r = oData?.Result;
					if (shown !== key || iError || !r?.event) return;
					const e = r.event,
						cancelled = 'CANCEL' === e.method || 'CANCELLED' === e.status,
						saved = ko.observable(r.saved),
						busy = ko.observable(false),
						status = ko.observable(''),
						answer = what => {
							if (busy()) return;
							busy(true);
							status(i18n('QUOKKA/INVITE_SENDING'));
							rl.pluginRemoteRequest((iError, oData) => {
								busy(false);
								const a = oData?.Result;
								if (iError || !a) return status(i18n('QUOKKA/INVITE_DOWN'));
								('decline' === what || 'remove' === what) ? saved(null) : a.saved && saved(a.saved);
								status(a.error
									? i18n('QUOKKA_EXTRAS/' + a.error, { APP: a.app || 'Kooka' }) + (a.replied ? ' ' + i18n('QUOKKA/INVITE_REPLY_SENT') : '')
									: i18n('QUOKKA/INVITE_DONE_' + what.toUpperCase()));
							}, 'QuokkaInviteAnswer', { folder: message.folder, uid: message.uid, answer: what, lang: lang() }, 30000);
						};
					card({
						title: e.summary || i18n('QUOKKA/INVITE_EVENT'),
						when: inviteWhen(e),
						where: e.location,
						by: e.organizer ? (e.organizer.name || e.organizer.email) : '',
						recurring: e.recurring,
						cancelled, reply: 'REPLY' === e.method,
						canReply: !!r.canReply && !cancelled,
						canSave: !r.canReply && !cancelled && 'REPLY' !== e.method && r.kooka,
						kooka: !!r.kooka,
						conflicts: (r.conflicts || []).map(b => ({ text: busyText(b), url: b.url })),
						sameDay: (r.sameDay || []).map(b => ({ text: busyText(b), url: b.url })),
						free: r.kooka && !e.allDay && !(r.conflicts || []).length,
						saved, busy, status,
						texts: Object.fromEntries(['INVITE_TITLE', 'INVITE_BY', 'INVITE_CONFLICT', 'INVITE_FREE', 'INVITE_SAME_DAY',
							'INVITE_NO_KOOKA', 'INVITE_ACCEPT', 'INVITE_TENTATIVE', 'INVITE_DECLINE', 'INVITE_SAVE', 'INVITE_SAVED',
							'INVITE_OPEN', 'INVITE_REMOVE', 'INVITE_CANCELLED', 'INVITE_REPLY_INFO', 'INVITE_RECURRING']
							.map(k => [k, i18n('QUOKKA/' + k)])),
						accept: () => answer('accept'), tentative: () => answer('tentative'), decline: () => answer('decline'),
						save: () => answer('save'), remove: () => answer('remove')
					});
				}, 'QuokkaInvite', { folder: message.folder, uid: message.uid }, 30000);
			});
			return card;
		};
		return { inviteCard };
	})();

	/** an error of this plugin ({error: 'ERR_…', app, status}) in the person's language */
	const appError = r => i18n('QUOKKA_EXTRAS/' + r.error, { APP: r.app || '', STATUS: r.status || '', FAMILY: r.family || '', MESSAGE: r.message || '' });

	const content = document.getElementById('MailMessageView')?.content;
	if (!content) return;
	const head = [...content.querySelectorAll('.messageItemHeader')].find(el => !el.closest('#messageItem')),
		short = head?.querySelector('.informationShort');
	short?.prepend(fragment(`<span class="quokka-avatar quokka-sender-avatar" data-bind="text: $root.senderInitial"></span>`));
	short?.append(fragment(`<a class="quokka-unsubscribe" target="_blank" href="#" data-bind="visible: $root.firstUnsubsribeLink, attr: { href: $root.firstUnsubsribeLink }, click: $root.unsubscribe" data-i18n="QUOKKA/UNSUBSCRIBE"></a>`));
	head?.after(fragment(`<div class="quokka-actions" data-bind="visible: canBeRepliedOrForwarded">
			<a class="btn" href="#" data-bind="command: replyCommand"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M9 14 4 9l5-5"></path><path d="M4 9h11a5 5 0 0 1 5 5v6"></path></svg><span data-i18n="MESSAGE/BUTTON_REPLY"></span></a>
			<a class="btn" href="#" data-bind="command: replyAllCommand"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="m7 17-5-5 5-5"></path><path d="m12 17-5-5 5-5"></path><path d="M22 18v-2a4 4 0 0 0-4-4H7"></path></svg><span data-i18n="MESSAGE/BUTTON_REPLY_ALL"></span></a>
			<a class="btn" href="#" data-bind="command: forwardCommand"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="m15 14 5-5-5-5"></path><path d="M20 9H9a5 5 0 0 0-5 5v6"></path></svg><span data-i18n="MESSAGE/BUTTON_FORWARD"></span></a>
		</div>`));
	content.querySelector('#messageItem')?.prepend(fragment(`			<!-- Quokka: signs of a scam -->
			<div class="quokka-warning" data-bind="visible: $root.suspicious().length">
				<div class="quokka-warning-title"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M10.3 3.9 1.8 18a2 2 0 0 0 1.7 3h17a2 2 0 0 0 1.7-3L13.7 3.9a2 2 0 0 0-3.4 0z"></path><path d="M12 9v4M12 17h.01"></path></svg><span data-i18n="QUOKKA/SCAM_TITLE"></span></div>
				<ul data-bind="foreach: $root.suspicious"><li data-bind="text: $data"></li></ul>
				<p data-i18n="QUOKKA/SCAM_ADVICE"></p>
				<div class="quokka-warning-actions">
					<a class="btn" href="#" data-bind="visible: $root.canMarkAsSpam, command: $root.spamCommand" data-i18n="QUOKKA/SCAM_TO_SPAM"></a>
					<a class="quokka-warning-trust" href="#" data-bind="click: $root.trustSender" data-i18n="QUOKKA/SCAM_TRUST"></a>
				</div>
			</div>
			<!-- Quokka: an invitation: the event, what is already on at that time (Kooka), the answer -->
			<!-- ko with: invite -->
			<div class="quokka-invite" data-bind="css: {cancelled: cancelled}">
				<div class="quokka-invite-head">
					<svg viewBox="0 0 24 24" aria-hidden="true"><rect x="3" y="4" width="18" height="18" rx="2"></rect><path d="M16 2v4M8 2v4M3 10h18"></path></svg>
					<div>
						<div class="quokka-invite-kind" data-bind="text: reply ? texts.INVITE_REPLY_INFO : texts.INVITE_TITLE"></div>
						<div class="quokka-invite-title" data-bind="text: title"></div>
						<div class="quokka-invite-when" data-bind="text: when"></div>
						<div class="quokka-invite-meta" data-bind="visible: where || by">
							<span data-bind="visible: where, text: where"></span>
							<span data-bind="visible: by"><span data-bind="text: texts.INVITE_BY"></span> <span data-bind="text: by"></span></span>
						</div>
					</div>
				</div>
				<div class="quokka-invite-cancelled" data-bind="visible: cancelled, text: texts.INVITE_CANCELLED"></div>
				<div class="quokka-invite-busy conflict" data-bind="visible: conflicts.length">
					<b data-bind="text: texts.INVITE_CONFLICT"></b>
					<!-- ko foreach: conflicts --><a target="_blank" rel="noopener" data-bind="attr: {href: url}, text: text"></a><!-- /ko -->
				</div>
				<div class="quokka-invite-busy free" data-bind="visible: free && !cancelled, text: texts.INVITE_FREE"></div>
				<div class="quokka-invite-busy" data-bind="visible: sameDay.length">
					<b data-bind="text: texts.INVITE_SAME_DAY"></b>
					<!-- ko foreach: sameDay --><a target="_blank" rel="noopener" data-bind="attr: {href: url}, text: text"></a><!-- /ko -->
				</div>
				<div class="quokka-invite-note" data-bind="visible: !kooka, text: texts.INVITE_NO_KOOKA"></div>
				<div class="quokka-invite-note" data-bind="visible: recurring && kooka, text: texts.INVITE_RECURRING"></div>
				<div class="quokka-invite-actions">
					<!-- ko if: canReply -->
					<a class="btn quokka-primary" href="#" data-bind="click: accept, css: {disabled: busy}, text: texts.INVITE_ACCEPT"></a>
					<a class="btn" href="#" data-bind="click: tentative, css: {disabled: busy}, text: texts.INVITE_TENTATIVE"></a>
					<a class="btn" href="#" data-bind="click: decline, css: {disabled: busy}, text: texts.INVITE_DECLINE"></a>
					<!-- /ko -->
					<a class="btn quokka-primary" href="#" data-bind="visible: canSave && !saved(), click: save, css: {disabled: busy}, text: texts.INVITE_SAVE"></a>
					<a class="btn" href="#" data-bind="visible: cancelled && saved(), click: remove, css: {disabled: busy}, text: texts.INVITE_REMOVE"></a>
					<span class="quokka-invite-saved" data-bind="visible: saved() && !cancelled">
						<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M20 6 9 17l-5-5"></path></svg><span data-bind="text: texts.INVITE_SAVED"></span>
						<a target="_blank" rel="noopener" data-bind="attr: {href: saved()?.url}, text: texts.INVITE_OPEN"></a>
					</span>
				</div>
				<div class="quokka-invite-status" data-bind="visible: status, text: status"></div>
			</div>
			<!-- /ko -->
			<!-- Quokka: what the bill says, and where it can go (scrolls with the email) -->
			<!-- ko with: bill -->
			<div class="quokka-bill" data-bind="i18nUpdate: true">
				<div class="quokka-bill-intro"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 3v3M12 18v3M3 12h3M18 12h3M5.6 5.6l2.1 2.1M16.3 16.3l2.1 2.1M5.6 18.4l2.1-2.1M16.3 7.7l2.1-2.1"></path></svg><span data-i18n="QUOKKA/BILL_INTRO"></span></div>
				<div class="quokka-bill-facts">
					<div><span data-i18n="QUOKKA/BILL_AMOUNT"></span><b data-bind="text: amount || '—'"></b></div>
					<div><span data-i18n="QUOKKA/BILL_DUE"></span><b data-bind="text: due || '—'"></b></div>
					<div><span data-i18n="QUOKKA/BILL_PERIOD"></span><b data-bind="text: period || '—'"></b></div>
				</div>
				<div class="quokka-bill-actions">
					<a class="btn quokka-primary" href="#" data-bind="click: $root.billToPelican, css: {disabled: $root.billBusy}, attr: {title: pelicanTitle}"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M14 3H6a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V9z"></path><path d="M14 3v6h6M9 15l2 2 4-4"></path></svg><span data-i18n="QUOKKA/BILL_TO_PELICAN"></span></a>
					<a class="btn" href="#" data-bind="click: $root.billToKooka, css: {disabled: $root.billBusy() || !dueIso}, attr: {title: kookaTitle}"><svg viewBox="0 0 24 24" aria-hidden="true"><rect x="3" y="4" width="18" height="18" rx="2"></rect><path d="M16 2v4M8 2v4M3 10h18"></path></svg><span data-i18n="QUOKKA/BILL_TO_KOOKA"></span></a>
					<a class="quokka-bill-no" href="#" data-bind="click: $root.notABill" data-i18n="QUOKKA/BILL_NOT_A_BILL"></a>
				</div>
				<div class="quokka-bill-status" data-bind="visible: $root.billStatus, text: $root.billStatus"></div>
			</div>
			<!-- /ko -->
`));

	addEventListener('rl-view-model.create', event => {
		const view = event.detail;
		if ('MailMessageView' !== view.viewModelTemplateID) return;
		const currentMessage = view.message;
		// Quokka: a bill's amount, due date and period, and the way to Pelican and Kooka
		view.billStatus = ko.observable('');
		view.billBusy = ko.observable(false);
		view.bill = ko.computed(() => {
			const message = currentMessage();
			if (!message?.flags().includes('bills')) {    // the keyword plugins/auto-categories gives bills
				return null;
			}
			const text = message.plain() || (message.html() || '').replace(/<(style|script)[\s\S]*?<\/\1>|<[^>]+>/gi, ' ')
				.replace(/&nbsp;/g, ' ').replace(/&euro;/g, '€').replace(/&#?\w+;/g, ' ');
			const found = readBill(text),
				pdf = message.attachments().find(a => /pdf$/i.test(a.mimeType) || /\.pdf$/i.test(a.fileName));
			return {
				amount: found.amount ? euros(found.amount) : '',
				due: found.due ? dayMonth(found.due) : '',
				dueIso: found.due,
				period: found.period || '',
				pdf: pdf || null,
				what: pdf ? pdf.fileName : i18n('QUOKKA/BILL_WHOLE_EMAIL'),
				pelicanTitle: i18n('QUOKKA/BILL_PELICAN_TITLE', { WHAT: pdf ? pdf.fileName : i18n('QUOKKA/BILL_WHOLE_EMAIL') }),
				kookaTitle: found.due ? '' : i18n('QUOKKA/BILL_NO_DUE')
			};
		});
		view.bill.subscribe(() => view.billStatus(''));
		view.billToPelican = () => {
			const message = currentMessage(), bill = view.bill();
			if (!message || !bill || view.billBusy()) return;
			view.billBusy(true);
			view.billStatus(i18n('QUOKKA/BILL_SENDING_PELICAN'));
			rl.pluginRemoteRequest((iError, oData) => {
				view.billBusy(false);
				const r = oData?.Result;
				view.billStatus(iError ? i18n('QUOKKA/BILL_PELICAN_DOWN') : r?.error ? appError(r) : i18n('duplicate' === r?.status ? 'QUOKKA/BILL_PELICAN_DUPLICATE' : 'QUOKKA/BILL_PELICAN_DONE'));
			}, 'QuokkaExtrasToPelican', {
				folder: message.folder,
				uid: message.uid,
				mimeIndex: bill.pdf ? bill.pdf.mimeIndex : '',
				fileName: bill.pdf ? bill.pdf.fileName : (message.subject() || 'email') + '.eml',
				title: [message.from?.[0]?.name || message.from?.[0]?.email, bill.period || message.subject()].filter(Boolean).join(' – ')
			}, 60000);
		};
		view.billToKooka = () => {
			const message = currentMessage(), bill = view.bill();
			if (!message || !bill?.dueIso || view.billBusy()) return;
			view.billBusy(true);
			view.billStatus(i18n('QUOKKA/BILL_SENDING_KOOKA'));
			rl.pluginRemoteRequest((iError, oData) => {
				view.billBusy(false);
				const r = oData?.Result;
				view.billStatus(iError ? i18n('QUOKKA/BILL_KOOKA_DOWN') : r?.error ? appError(r) : i18n('QUOKKA/BILL_KOOKA_DONE'));
			}, 'QuokkaExtrasToKooka', {
				title: i18n('QUOKKA/BILL_PAY', { WHAT: [message.from?.[0]?.name || message.from?.[0]?.email, bill.period].filter(Boolean).join(' – ')
					+ (bill.amount ? ' (' + bill.amount + ')' : '') }),
				dueDate: bill.dueIso,
				notes: message.subject()
			});
		};
		view.notABill = () => currentMessage()?.flags().includes('bills') && currentMessage().toggleTag('bills');

		// Quokka: an invitation (.ics): the event, what is already on then in Kooka, accept / maybe / decline
		view.invite = inviteCard(currentMessage);

		// Quokka: an email that may be a scam (above); "Mi fido" is remembered on this device
		const trustedKey = 'quokka-trusted-senders',
			readTrusted = () => { try { return JSON.parse(localStorage.getItem(trustedKey) || '[]'); } catch (e) { return []; } };
		view.trustedSenders = ko.observableArray(readTrusted());
		view.suspicious = ko.computed(() => {
			const message = currentMessage();
			if (!message || view.isSpamFolder?.()) return [];
			message.html(); message.plain();          // again once the body has arrived
			const email = (message.from?.[0]?.email || '').toLowerCase();
			return view.trustedSenders().includes(email) ? [] : suspiciousReasons(message);
		});
		view.trustSender = () => {
			const email = (currentMessage()?.from?.[0]?.email || '').toLowerCase();
			if (!email) return;
			const list = readTrusted().filter(e => e !== email).concat(email).slice(-200);
			try { localStorage.setItem(trustedKey, JSON.stringify(list)); } catch (e) {}
			view.trustedSenders(list);
		};

		// Quokka: the sender's initial, in a circle next to the name
		view.senderInitial = ko.computed(() => {
			const from = currentMessage()?.from?.[0];
			return ((from?.name || from?.email || '?').trim().charAt(0) || '?').toUpperCase();
		});
	});
})();
