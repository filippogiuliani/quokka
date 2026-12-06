// Quokka: what Quokka adds to SnappyMail's own message list: a heading (the folder, or the category shown) with the
// unread count, quick filters (Tutte, Non lette, Con allegati; plugins/auto-categories adds the categories on a phone),
// the selection bar (phone, tablet), the first words of each email and the mailbox it was merged from, and on touch
// screens a long press to select and a swipe to bin or archive. What it needs of the core: rl.quokka.
(() => {
	const Q = new Proxy({}, { get: (o, key) => rl.quokka?.[key] }),
		fragment = html => { const t = document.createElement('template'); t.innerHTML = html.trim(); return t.content; },
		i18n = (...args) => rl.i18n(...args);

	// ---------- touch: long press to select, swipe to bin or archive ----------
	// Quokka: the message list under a finger (phone, tablet).
	//   - hold an email half a second: it is selected (a short vibration); from then on a tap selects or deselects
	//     the others, instead of opening them; the selection mode ends when nothing is selected;
	//   - swipe an email left: to the bin; right: to the archive. Past a third of the row it goes, otherwise it comes back.
	// The drag of an email onto a folder (SnappyMail's long press) stays for the mouse.

	const LONG_PRESS = 450,         // ms
		SLOP = 10,                  // px a finger may wander before it is a scroll or a swipe
		ARM = 0.33;                 // of the row's width

	const selecting = () => 0 < Q.MessagelistUserStore.listChecked().length;

	/** The message and its thread, as moveMessagesToFolderType wants them */
	const uidsOf = message => {
		const uids = new Set([message.uid]);
		1 < message.threadsLen() && message.threads().forEach(uids.add, uids);
		uids.folder = message.folder;
		return uids;
	};

	const initTouchList = list => {
		let row = null, message = null, start = null, mode = '', dx = 0, timer = 0, under = null, eatUntil = 0;

		const reset = () => {
			clearTimeout(timer);
			row = message = start = null;
			mode = '';
			dx = 0;
		};

		const drawSwipe = () => {
			if (!under) {
				under = document.createElement('div');
				under.className = 'quokka-swipe-under';
				const archive = document.createElement('span'), del = document.createElement('span');
				archive.className = 'quokka-swipe-archive';
				archive.textContent = rl.i18n('QUOKKA/SWIPE_ARCHIVE');
				del.className = 'quokka-swipe-delete';
				del.textContent = rl.i18n('QUOKKA/SWIPE_DELETE');
				under.append(archive, del);
				row.parentNode.insertBefore(under, row);
			}
			under.style.top = row.offsetTop + 'px';
			under.style.height = row.offsetHeight + 'px';
			under.classList.toggle('to-delete', dx < 0);
			under.classList.toggle('to-archive', dx > 0);
			under.classList.toggle('armed', Math.abs(dx) > row.offsetWidth * ARM);
			row.classList.add('quokka-swiping');
			row.style.transform = 'translateX(' + dx + 'px)';
		};

		const endSwipe = () => {
			const el = row, msg = message, width = el.offsetWidth, go = Math.abs(dx) > width * ARM, toDelete = dx < 0,
				layer = under;
			under = null;
			el.style.transition = 'transform .18s ease-out';
			el.style.transform = go ? 'translateX(' + (toDelete ? -width : width) + 'px)' : '';
			setTimeout(() => {
				el.style.transition = '';
				el.classList.remove('quokka-swiping');
				layer?.remove();
				if (go && msg) {
					el.style.transform = '';
					rl.app.moveMessagesToFolderType(toDelete ? 5 /* Trash */ : 6 /* Archive */, msg.folder, uidsOf(msg));
				}
			}, 190);
		};

		list.addEventListener('touchstart', e => {
			if (1 !== e.touches.length) return reset();
			const el = e.target.closest('.messageListItem');
			if (!el || e.target.closest('.flagParent')) return reset();
			el.removeAttribute('draggable');       // no drag-to-folder under a finger: it is the long press now
			row = el;
			message = ko.dataFor(el);
			start = { x: e.touches[0].clientX, y: e.touches[0].clientY };
			mode = '';
			dx = 0;
			clearTimeout(timer);
			timer = setTimeout(() => {
				if (!mode && message) {
					mode = 'press';
					message.checked(true);
					navigator.vibrate?.(15);
				}
			}, LONG_PRESS);
		}, { passive: true });

		list.addEventListener('touchmove', e => {
			if (!row || !start) return;
			const x = e.touches[0].clientX - start.x, y = e.touches[0].clientY - start.y;
			if (!mode) {
				if (Math.abs(x) > SLOP && Math.abs(x) > 1.5 * Math.abs(y) && !selecting()) {
					mode = 'swipe';
				} else if (Math.abs(x) > SLOP || Math.abs(y) > SLOP) {
					mode = 'scroll';
				}
				mode && clearTimeout(timer);
			}
			if ('swipe' === mode) {
				e.preventDefault();
				dx = x;
				drawSwipe();
			}
		}, { passive: false });

		const end = () => {
			clearTimeout(timer);
			// the click that may follow a long press must not open the email (some browsers send none: it expires)
			'press' === mode && (eatUntil = Date.now() + 600);
			'swipe' === mode && row && endSwipe();
			reset();
		};
		list.addEventListener('touchend', end);
		list.addEventListener('touchcancel', end);

		// no text-selection menu on a long press
		list.addEventListener('contextmenu', e => {
			e.target.closest('.messageListItem') && matchMedia('(pointer: coarse)').matches && e.preventDefault();
		});

		// In selection mode a tap selects instead of opening; the click after a long press does nothing
		list.addEventListener('click', e => {
			const el = e.target.closest('.messageListItem');
			if (!el) return;
			if (Date.now() < eatUntil) {
				eatUntil = 0;
				e.preventDefault();
				e.stopImmediatePropagation();
				return;
			}
			if (selecting() && matchMedia('(pointer: coarse)').matches && !e.target.closest('.flagParent')) {
				e.preventDefault();
				e.stopImmediatePropagation();
				const msg = ko.dataFor(el);
				msg?.checked(!msg.checked());
			}
		}, true);
	};

	const content = document.getElementById('MailMessageList')?.content;
	if (!content) return;
	content.querySelector('.messageList')?.prepend(fragment(`<div class="quokka-selbar" data-bind="visible: checkedCount">
		<a class="quokka-sel-close" href="#" data-bind="click: selClear" data-i18n="[title]QUOKKA/CLEAR_SELECTION"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M18 6 6 18M6 6l12 12"></path></svg></a>
		<span class="quokka-sel-count" data-bind="text: checkedText"></span>
		<a class="quokka-sel-all" href="#" data-bind="click: selAll, visible: isIncompleteChecked" data-i18n="QUOKKA/SELECT_ALL"></a>
		<span class="quokka-sel-actions">
			<a href="#" data-i18n="[title]QUOKKA/MARK_READ" data-bind="click: selRead"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M22 12h-6l-2 3h-4l-2-3H2"></path><path d="M5.5 5.1 2 12v6a2 2 0 0 0 2 2h16a2 2 0 0 0 2-2v-6l-3.5-6.9A2 2 0 0 0 16.8 4H7.2a2 2 0 0 0-1.7 1.1z"></path></svg><span data-i18n="QUOKKA/READ"></span></a>
			<a href="#" data-i18n="[title]QUOKKA/MOVE" data-bind="command: moveCommand"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M3 7a2 2 0 0 1 2-2h4l2 2h8a2 2 0 0 1 2 2v8a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2z"></path></svg><span data-i18n="QUOKKA/MOVE"></span></a>
			<a href="#" data-i18n="[title]QUOKKA/ARCHIVE" data-bind="click: selArchive, css: {disabled: !selCanArchive()}"><svg viewBox="0 0 24 24" aria-hidden="true"><rect x="3" y="4" width="18" height="4" rx="1"></rect><path d="M5 8v11h14V8M10 12h4"></path></svg><span data-i18n="QUOKKA/ARCHIVE"></span></a>
			<a href="#" class="danger" data-i18n="[title]QUOKKA/DELETE" data-bind="click: selDelete, css: {disabled: !selCanDelete()}"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M3 6h18M8 6V4h8v2M19 6l-1 14H6L5 6"></path></svg><span data-i18n="QUOKKA/DELETE"></span></a>
		</span>
	</div>
	<div class="quokka-head">
		<a class="quokka-menu toggleLeft" href="#" data-i18n="[title]QUOKKA/FOLDERS_AND_CATEGORIES"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 6h16M4 12h16M4 18h16"></path></svg></a>
		<div class="quokka-titles">
			<h1 class="quokka-title" data-bind="text: listTitle"></h1>
		</div>
		<span class="quokka-unread" data-bind="text: listUnread"></span>
	</div>`));
	content.querySelector('.messageList > .second-toolbar')?.after(fragment(`<nav class="quokka-filters" data-bind="foreach: quickFilters">
		<a data-bind="attr: {href: href, 'data-category': key || null}, css: {selected: selected, 'phone-only': phoneOnly}">
			<span class="dot"></span><!-- ko text: label --><!-- /ko -->
		</a>
	</nav>`));
	content.querySelectorAll('.messageListItem .subjectParent').forEach(subject => subject.after(fragment(
		`<div class="previewParent" data-bind="text: preview"></div>
		<!-- ko with: $root.quokkaMergedFrom($data) --><div class="mergedParent" data-bind="text: name, attr: {title: $root.mergedTitle(email)}"></div><!-- /ko -->`)));

	// capture: before the other plugins' listeners (auto-categories adds to the quick filters)
	addEventListener('rl-view-model.create', event => {
		const view = event.detail;
		if ('MailMessageList' !== view.viewModelTemplateID) return;
		const list = Q.MessagelistUserStore, folders = Q.FolderUserStore,
			inboxHash = () => Q.folderHash(folders.currentFolder()?.fullName || 'INBOX'),
			// label: a translation key, shown in the interface's language
			filter = (labelKey, search) => ({
				label: ko.computed(() => i18n(labelKey)), key: '', phoneOnly: false,
				href: ko.computed(() => Q.mailBox(inboxHash(), 1, search)),
				selected: ko.computed(() => (list.listSearch() || '') === search)
			});
		view.quickFilters = [
			filter('QUOKKA/FILTER_ALL', ''),
			filter('QUOKKA/FILTER_UNREAD', 'unseen=1'),
			filter('QUOKKA/FILTER_ATTACHMENTS', 'attachment=1')
		];
		view.listTitle = ko.computed(() => {
			const keyword = (list.listSearch() || '').match(/^keyword=([^\s]+)$/)?.[1],
				tag = keyword && i18n('MESSAGE_TAGS/' + keyword);
			return keyword && !tag.startsWith('MESSAGE_TAGS/') ? tag : (folders.currentFolder()?.localName() || '');
		});
		view.listUnread = ko.computed(() => {
			const n = folders.currentFolder()?.unreadCount() || 0;
			return n ? i18n('QUOKKA/UNREAD_COUNT', { COUNT: n }) : '';
		});

		// arrived at another mailbox, merged into this one (the label "mailbox:<address>", put by the mail server's
		// Sieve as fetchmail brings it): which one
		view.quokkaMergedFrom = message => {
			const email = message.flags().find(f => f.startsWith('mailbox:'))?.slice(8);
			return email ? { email, name: email.split('@')[0] } : null;
		};
		view.mergedTitle = name => i18n('QUOKKA/MAILBOX_FROM', { NAME: name });

		// the selection bar
		view.checkedCount = ko.computed(() => list.listChecked().length);
		view.checkedText = ko.computed(() => {
			const n = view.checkedCount();
			return 1 === n ? i18n('QUOKKA/SELECTED_ONE') : i18n('QUOKKA/SELECTED_MANY', { COUNT: n });
		});
		view.selCanArchive = ko.computed(() => view.archiveCommand.canExecute());
		view.selCanDelete = ko.computed(() => view.deleteCommand.canExecute());
		view.selClear = () => view.checkAll(false);
		view.selAll = () => view.checkAll(true);
		view.selRead = () => view.listSetSeen();
		view.selArchive = () => view.archiveCommand();
		view.selDelete = () => view.deleteCommand();
	}, true);

	// once built: the gestures (also on the rows of "All mailboxes", outside .b-content)
	addEventListener('rl-view-model', event => {
		const view = event.detail;
		'MailMessageList' === view.viewModelTemplateID && initTouchList(view.viewModelDom.querySelector('.messageList'));
	});
})();
