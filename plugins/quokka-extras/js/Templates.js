// Quokka: small additions to SnappyMail's own screens, so that the core templates stay untouched.

// The address book stays SnappyMail's own; only the list lines (initial, name, address)
// and the head of the open contact (big initial, name) are Quokka's.
(() => {
	const template = document.getElementById('PopupsContacts')?.content;
	if (!template) return;

	const initial = fallback => `(display() || '${fallback}').replace(/^[^A-Za-zÀ-ÿ0-9]+/, '').charAt(0).toUpperCase() || '${fallback}'`;

	template.querySelector('.e-contact-item .nameParent')?.replaceWith(Element.fromHTML(
		`<span class="quokka-ct-line-wrap">
			<span class="quokka-ct-initial" aria-hidden="true" data-bind="text: ${initial('?')}"></span>
			<span class="quokka-ct-line">
				<b data-bind="text: fullName() || email()[0]?.value() || display()"></b>
				<small data-bind="text: fullName() ? (email()[0]?.value() || tel()[0]?.value() || '') : (org() || '')"></small>
			</span>
		</span>`));

	template.querySelector('.right .tabs')?.before(Element.fromHTML(
		`<div class="quokka-ct-top" data-bind="with: contact">
			<span class="quokka-ct-initial big" aria-hidden="true" data-bind="text: ${initial('+')}"></span>
			<b class="quokka-ct-name" data-bind="text: fullName() || email()[0]?.value() || display()"></b>
		</div>`));
})();

// Settings menu: each page's link says which page it is (data-route), for the theme's icons
(() => {
	const link = document.getElementById('SettingsMenu')?.content.querySelector('nav a');
	link?.setAttribute('data-bind', link.getAttribute('data-bind').replace("'href':", "'data-route': route, 'href':"));
})();

// Settings → General: the notification sounds by name, in the interface's language (QUOKKA/SOUND_<FILE>, e.g. two-notes → SOUND_TWO_NOTES)
(() => {
	const select = document.getElementById('SettingsGeneral')?.content.querySelector('select[data-bind*="notificationSounds"]');
	select?.setAttribute('data-bind', select.getAttribute('data-bind').replace('options: notificationSounds,', 'options: notificationSounds, optionsText: quokkaSoundLabel,'));
	addEventListener('rl-view-model.create', event => {
		const view = event.detail;
		if ('SettingsGeneral' === view.viewModelTemplateID) {
			view.quokkaSoundLabel = name => rl.i18n('QUOKKA/SOUND_' + name.toUpperCase().replace(/-/g, '_'), null, name);
		}
	});
})();

// Top right: the family apps (after a Pocket ID sign-in, with Wombat set up), as in the other apps of the family;
// on a phone, the bottom menu (Mail, Categories, Archive, Calendar, Settings) on every screen
(() => {
	const content = document.getElementById('SystemDropDown')?.content;
	if (!content) return;
	content.querySelector('.btn-group.dropdown')?.before(Element.fromHTML(
		`<div class="btn-group dropdown quokka-family-apps" data-bind="visible: quokkaFamilyApps, registerBootstrapDropdown: true">
			<a id="top-family-apps-id" href="#" tabindex="-1" class="btn single dropdown-toggle" data-i18n="[title]QUOKKA/FAMILY_APPS" aria-haspopup="menu">
				<svg viewBox="0 0 24 24" aria-hidden="true"><rect x="3" y="3" width="7" height="7" rx="2"></rect><rect x="14" y="3" width="7" height="7" rx="2"></rect><rect x="3" y="14" width="7" height="7" rx="2"></rect><rect x="14" y="14" width="7" height="7" rx="2"></rect></svg>
			</a>
			<menu class="dropdown-menu right-edge" tabindex="-1" role="menu" aria-labelledby="top-family-apps-id" data-bind="with: quokkaFamilyApps">
				<!-- ko if: home -->
				<li role="presentation"><a tabindex="-1" role="menuitem" data-bind="attr: {href: home}">
					<img alt="" width="28" height="28" data-bind="attr: {src: icon}"><span><b>Wombat</b><small data-i18n="QUOKKA/FAMILY_HOME"></small></span></a></li>
				<!-- /ko -->
				<!-- ko foreach: apps -->
				<li role="presentation"><a tabindex="-1" role="menuitem" data-bind="attr: {href: url}">
					<img alt="" width="28" height="28" data-bind="attr: {src: icon}"><span><b data-bind="text: name"></b></span></a></li>
				<!-- /ko -->
				<li role="presentation" class="current"><a tabindex="-1" role="menuitem" href="#/" aria-current="page">
					<img alt="" width="28" height="28" data-bind="attr: {src: self}"><span><b>Quokka</b></span>
					<svg class="check" viewBox="0 0 24 24" aria-hidden="true"><path d="M20 6 9 17l-5-5"></path></svg></a></li>
			</menu>
		</div>`));
	content.append(Element.fromHTML(
		`<nav class="quokka-tabbar">
			<a class="tab-mail" data-bind="attr: {href: quokkaInboxHref}, click: quokkaTabClick"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M22 12h-6l-2 3h-4l-2-3H2"></path><path d="M5.45 5.11 2 12v6a2 2 0 0 0 2 2h16a2 2 0 0 0 2-2v-6l-3.45-6.89A2 2 0 0 0 16.76 4H7.24a2 2 0 0 0-1.79 1.11z"></path></svg><span data-i18n="QUOKKA/TAB_MAIL"></span></a>
			<a class="tab-categories" href="#" data-bind="click: quokkaCategoriesClick"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M20 20a2 2 0 0 0 2-2V8a2 2 0 0 0-2-2h-7.9a2 2 0 0 1-1.69-.9L9.6 3.9A2 2 0 0 0 7.93 3H4a2 2 0 0 0-2 2v13a2 2 0 0 0 2 2Z"></path></svg><span data-i18n="QUOKKA/TAB_CATEGORIES"></span></a>
			<a class="tab-archive" data-bind="attr: {href: quokkaArchiveHref}, visible: quokkaArchiveHref, click: quokkaTabClick"><svg viewBox="0 0 24 24" aria-hidden="true"><rect x="2" y="3" width="20" height="5" rx="1"></rect><path d="M4 8v11a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8M10 12h4"></path></svg><span data-i18n="QUOKKA/TAB_ARCHIVE"></span></a>
			<a class="tab-calendar" target="_blank" rel="noopener" data-bind="visible: quokkaCalendarUrl, attr: {href: quokkaCalendarUrl}"><svg viewBox="0 0 24 24" aria-hidden="true"><rect x="3" y="4" width="18" height="18" rx="2"></rect><path d="M16 2v4M8 2v4M3 10h18"></path></svg><span data-i18n="QUOKKA/TAB_CALENDAR"></span></a>
			<a class="tab-settings" href="#/settings"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12.22 2h-.44a2 2 0 0 0-2 2v.18a2 2 0 0 1-1 1.73l-.43.25a2 2 0 0 1-2 0l-.15-.08a2 2 0 0 0-2.73.73l-.22.38a2 2 0 0 0 .73 2.73l.15.1a2 2 0 0 1 1 1.72v.51a2 2 0 0 1-1 1.74l-.15.09a2 2 0 0 0-.73 2.73l.22.38a2 2 0 0 0 2.73.73l.15-.08a2 2 0 0 1 2 0l.43.25a2 2 0 0 1 1 1.73V20a2 2 0 0 0 2 2h.44a2 2 0 0 0 2-2v-.18a2 2 0 0 1 1-1.73l.43-.25a2 2 0 0 1 2 0l.15.08a2 2 0 0 0 2.73-.73l.22-.39a2 2 0 0 0-.73-2.73l-.15-.08a2 2 0 0 1-1-1.74v-.5a2 2 0 0 1 1-1.74l.15-.09a2 2 0 0 0 .73-2.73l-.22-.38a2 2 0 0 0-2.73-.73l-.15.08a2 2 0 0 1-2 0l-.43-.25a2 2 0 0 1-1-1.73V4a2 2 0 0 0-2-2z"></path><circle cx="12" cy="12" r="3"></circle></svg><span data-i18n="QUOKKA/TAB_SETTINGS"></span></a>
		</nav>`));

	addEventListener('rl-view-model.create', event => {
		const view = event.detail, Q = new Proxy({}, { get: (o, key) => rl.quokka?.[key] });
		if ('SystemDropDown' !== view.viewModelTemplateID) return;
		view.quokkaFamilyApps = rl.settings.get('QuokkaFamilyApps') || null;
		view.quokkaCalendarUrl = rl.settings.get('QuokkaCalendarUrl') || '';
		view.quokkaInboxHref = ko.computed(() => Q.inboxHref?.() || '#/');
		view.quokkaArchiveHref = ko.computed(() => Q.archiveHref?.() || '');
		// Mail and Archive close the folders and categories panel (opened by Categories), then go
		view.quokkaTabClick = () => (Q.leftPanelDisabled?.(true), true);
		// the folders and categories; from Settings, back to the mail first
		view.quokkaCategoriesClick = () => {
			if ((location.hash || '').startsWith('#/settings')) {
				hasher.setHash(view.quokkaInboxHref());
				setTimeout(() => Q.leftPanelDisabled?.(false), 300);
			} else {
				Q.leftPanelDisabled?.(!Q.leftPanelDisabled());
			}
		};
	});
})();

// The column: the app's name on top; under the folders "New folder" and "Manage" (SnappyMail's footer is hidden),
// then the links (Kooka's calendar when Kooka is there; Tasks.js adds «Da fare»). Who is signed in is top right.
(() => {
	const content = document.getElementById('MailFolderList')?.content;
	if (!content) return;
	content.querySelector('.b-folders')?.prepend(Element.fromHTML(`<div class="quokka-brand"><span class="quokka-wordmark" role="img" aria-label="Quokka"><svg viewBox="0 0 300 320" aria-hidden="true"><circle class="qf-fur" cx="70" cy="62" r="44" stroke-width="26"></circle><circle class="qf-fur" cx="230" cy="62" r="44" stroke-width="26"></circle><ellipse class="qf-fur" cx="150" cy="180" rx="122" ry="118" stroke-width="30"></ellipse><circle cx="108" cy="166" r="15" fill="#1e3a5f"></circle><circle cx="192" cy="166" r="15" fill="#1e3a5f"></circle><ellipse cx="150" cy="202" rx="20" ry="14" fill="#1e3a5f"></ellipse><path class="qf-smile" d="M120 232 Q150 258 180 232" stroke-width="16" stroke-linecap="round"></path></svg>quokka</span></div>`));
	const after = content.querySelector('.b-folders .move-action-content-wrapper');
	after?.after(Element.fromHTML(`<ul class="b-categories quokka-links">
			<!-- ko if: quokkaCalendarUrl -->
			<li><a class="quokka-calendar-link" target="_blank" rel="noopener" data-bind="attr: {href: quokkaCalendarUrl}"><svg viewBox="0 0 24 24" aria-hidden="true"><rect x="3" y="4" width="18" height="18" rx="2"></rect><path d="M16 2v4M8 2v4M3 10h18"></path></svg><span data-bind="text: quokkaCalendarLabel"></span></a></li>
			<!-- /ko -->
		</ul>`));
	after?.after(Element.fromHTML(`<div class="quokka-folder-actions">
			<a href="#" data-bind="click: createFolder"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 5v14M5 12h14"></path></svg><span data-i18n="QUOKKA/NEW_FOLDER"></span></a>
			<a href="#" data-bind="click: configureFolders" data-i18n="[title]QUOKKA/MANAGE_FOLDERS"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12.22 2h-.44a2 2 0 0 0-2 2v.18a2 2 0 0 1-1 1.73l-.43.25a2 2 0 0 1-2 0l-.15-.08a2 2 0 0 0-2.73.73l-.22.38a2 2 0 0 0 .73 2.73l.15.1a2 2 0 0 1 1 1.72v.51a2 2 0 0 1-1 1.74l-.15.09a2 2 0 0 0-.73 2.73l.22.38a2 2 0 0 0 2.73.73l.15-.08a2 2 0 0 1 2 0l.43.25a2 2 0 0 1 1 1.73V20a2 2 0 0 0 2 2h.44a2 2 0 0 0 2-2v-.18a2 2 0 0 1 1-1.73l.43-.25a2 2 0 0 1 2 0l.15.08a2 2 0 0 0 2.73-.73l.22-.39a2 2 0 0 0-.73-2.73l-.15-.08a2 2 0 0 1-1-1.74v-.5a2 2 0 0 1 1-1.74l.15-.09a2 2 0 0 0 .73-2.73l-.22-.38a2 2 0 0 0-2.73-.73l-.15.08a2 2 0 0 1-2 0l-.43-.25a2 2 0 0 1-1-1.73V4a2 2 0 0 0-2-2z"></path><circle cx="12" cy="12" r="3"></circle></svg><span data-i18n="QUOKKA/MANAGE"></span></a>
		</div>`));
	addEventListener('rl-view-model.create', event => {
		const view = event.detail;
		if ('MailFolderList' === view.viewModelTemplateID) {
			view.quokkaCalendarUrl = rl.settings.get('QuokkaCalendarUrl') || '';
			view.quokkaCalendarLabel = ko.computed(() => rl.i18n('QUOKKA/CALENDAR'));
		}
	});
})();

// Sign-in: the app's name above the form
document.getElementById('Login')?.content.querySelector('form')?.before(Element.fromHTML(`<div class="quokka-login-logo"><span class="quokka-wordmark" role="img" aria-label="Quokka"><svg viewBox="0 0 300 320" aria-hidden="true"><circle class="qf-fur" cx="70" cy="62" r="44" stroke-width="26"></circle><circle class="qf-fur" cx="230" cy="62" r="44" stroke-width="26"></circle><ellipse class="qf-fur" cx="150" cy="180" rx="122" ry="118" stroke-width="30"></ellipse><circle cx="108" cy="166" r="15" fill="#1e3a5f"></circle><circle cx="192" cy="166" r="15" fill="#1e3a5f"></circle><ellipse cx="150" cy="202" rx="20" ry="14" fill="#1e3a5f"></ellipse><path class="qf-smile" d="M120 232 Q150 258 180 232" stroke-width="16" stroke-linecap="round"></path></svg>quokka</span></div>`));

// The browser's bar (phones, installed app) in Quokka's blue
document.querySelector('meta[name="theme-color"]')?.setAttribute('content', '#1e3a5f');
