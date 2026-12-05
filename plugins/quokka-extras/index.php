<?php
/**
 * Quokka – the family apps from an email: "Archivia in Pelican" (the PDF attached, or the whole email),
 * "Promemoria in Kooka" (a deadline) and invitations in Kooka's calendar. For whoever signed in with Pocket ID, through
 * Wombat, which knows who they are and which apps they may use in which family (plugins/quokka-sso/Hub.php):
 * QUOKKA_HUB_URL and QUOKKA_HUB_KEY in the environment, nothing for people to paste.
 *
 * Kooka's calendar inside Quokka: its address from Wombat, or QUOKKA_KOOKA_URL (that one for everybody, also without
 * Pocket ID: the calendar has its own sign-in). Kooka allows it with KOOKA_EMBED_FROM=<Quokka's address>.
 *
 * Also: which categories each person sees (Settings → Categories), and "Unsubscribe" on newsletters, from their List-Unsubscribe header (RFC 2369, one-click RFC 8058).
 */
require_once __DIR__ . '/../quokka-sso/Hub.php';

class QuokkaExtrasPlugin extends \RainLoop\Plugins\AbstractPlugin
{
	const
		NAME     = 'Quokka extras',
		AUTHOR   = 'Quokka',
		VERSION  = '1.0',
		RELEASE  = '2026-11-18',
		REQUIRED = '2.36.0',
		CATEGORY = 'General',
		LICENSE  = 'AGPL-3.0',
		DESCRIPTION = 'Categories settings, one-click unsubscribe, an email to Pelican and its deadline to Kooka.';

	// a file goes through Wombat as base64 (a third more), and Wombat passes on at most 30 MB
	const MAX_FILE = 20 * 1024 * 1024;

	/** The user's settings, without the personal app tokens of before Wombat (until 2026-11): no longer used */
	private function settings() : array
	{
		return \array_diff_key($this->getUserSettings(),
			\array_flip(array('pelicanToken', 'kookaToken', 'patrackToken', 'dotrackToken')));
	}

	/** The person as Wombat sees them (QuokkaHub::who), from the main mailbox of this session */
	private function who(bool $bFresh = false) : array
	{
		$oMain = \RainLoop\Api::Actions()->getMainAccountFromToken(false);
		return $oMain ? \QuokkaHub::who($oMain->Email(), $bFresh) : array('state' => 'no_pocket_id');
	}

	/** [who, family] when this person may use the app here, else [null, error for the page] */
	private function linked(string $sApp) : array
	{
		$aWho = $this->who();
		$aFamily = 'ok' === $aWho['state'] ? \QuokkaHub::family($aWho, (int) ($this->settings()['hubFamily'] ?? 0)) : null;
		if (!$aFamily) {
			return array(null, null, array('error' => 'down' === $aWho['state'] ? 'ERR_APP_DOWN' : 'ERR_NOT_LINKED',
				'app' => 'down' === $aWho['state'] ? 'Wombat' : \ucfirst($sApp), 'why' => $aWho['state']));
		}
		if (!\in_array($sApp, $aFamily['apps'], true)) {
			return array(null, null, array('error' => 'ERR_APP_ACCESS', 'app' => \ucfirst($sApp), 'family' => $aFamily['name']));
		}
		return array($aWho, $aFamily, null);
	}

	/** Kooka's calendar for the page: QUOKKA_KOOKA_URL, else Kooka's address from Wombat when this person uses it */
	private function calendarBase() : string
	{
		$sUrl = self::appUrl('QUOKKA_KOOKA_URL');
		if ($sUrl) {
			return $sUrl;
		}
		try {
			$aWho = $this->who();
			$aFamily = 'ok' === $aWho['state'] ? \QuokkaHub::family($aWho, (int) ($this->settings()['hubFamily'] ?? 0)) : null;
			return $aFamily && \in_array('kooka', $aFamily['apps'], true) ? ($aFamily['urls']['kooka'] ?? '') : '';
		} catch (\Throwable $oException) {
			return '';
		}
	}

	/** An answer of Kooka or Pelican (through Wombat) for the page */
	private static function appResult(int $iStatus, array $aData, string $sApp) : array
	{
		if (200 <= $iStatus && 300 > $iStatus) {
			return array('ok' => true, 'status' => (string) ($aData['status'] ?? ''));
		}
		return array('app' => $sApp, 'status' => $iStatus, 'message' => \mb_substr((string) ($aData['error'] ?? ''), 0, 200),
			'error' => match (true) {
				0 === $iStatus => 'ERR_APP_DOWN',
				403 === $iStatus => 'ERR_APP_REFUSED',
				404 === $iStatus => 'ERR_APP_FAMILY',
				default => 'ERR_APP_STATUS'
			});
	}

	public function Init() : void
	{
		$this->UseLangs(true);      // langs/*.json: the texts, QUOKKA_EXTRAS/…; errors go to the page as ERR_… keys
		$this->addJs('js/QuokkaExtras.js');
		$this->addTemplate('templates/QuokkaAppsSettingsTab.html');
		$this->addTemplate('templates/QuokkaCategoriesSettingsTab.html');
		$this->addTemplate('templates/QuokkaRulesSettingsTab.html');
		$this->addHook('filter.app-data', 'FilterAppData');
		$this->addHook('main.content-security-policy', 'ContentSecurityPolicy');
		$this->addJsonHook('QuokkaCategoriesSave', 'JsonCategorieSave');
		$this->addJsonHook('QuokkaExtrasGet', 'JsonGet');
		$this->addJsonHook('QuokkaExtrasSave', 'JsonSave');
		$this->addJsonHook('QuokkaExtrasToPelican', 'JsonToPelican');
		$this->addJsonHook('QuokkaExtrasToKooka', 'JsonToKooka');
		$this->addJsonHook('QuokkaExtrasUnsubscribe', 'JsonUnsubscribe');
		// the worker reads every mailbox people sign in to (categories, notifications): Quokka passes them on
		$this->addHook('login.success', 'RegisterMailboxes');
		$this->addHook('json.after-AccountSetup', 'RegisterMailboxes');
		$this->addJsonHook('QuokkaPushStatus', 'JsonPushStatus');
		$this->addHook('push-notifications.payload', 'PushPayload');
		$this->addJsonHook('QuokkaPushSubscribe', 'JsonPushSubscribe');
		$this->addJsonHook('QuokkaPushUnsubscribe', 'JsonPushUnsubscribe');
		$this->addJsonHook('QuokkaPushEvery', 'JsonPushEvery');
		$this->addJsonHook('QuokkaPushTest', 'JsonPushTest');
		$this->addJsonHook('QuokkaOpenAccount', 'JsonOpenAccount');
		$this->addJsonHook('QuokkaBoxInfo', 'JsonBoxInfo');
		$this->addJsonHook('QuokkaBoxRefresh', 'JsonBoxRefresh');
		// the column: every mailbox of the person with its folders and unread counts (the worker's index, worker/inbox.py)
		$this->addJsonHook('QuokkaBoxes', 'JsonBoxes');
		// invitations in emails (.ics): what is on in Kooka at that time, saved there, answered to the organiser
		$this->addJsonHook('QuokkaInvite', 'JsonInvite');
		$this->addJsonHook('QuokkaInviteAnswer', 'JsonInviteAnswer');
		$this->addTemplate('templates/QuokkaPushSettingsTab.html');
		// Wombat's home: the unread emails of a person (asked by Wombat with QUOKKA_HUB_KEY, server to server)
		$this->addPartHook('QuokkaHubSummary', 'HubSummary');
		$this->addHook('main.fabrica', 'MainFabrica');
		// rules, automatic reply, snooze and scheduled sending: done by the worker (worker/rules.py, worker/later.py)
		$this->addJsonHook('QuokkaRules', 'JsonRules');
		$this->addJsonHook('QuokkaMerge', 'JsonMerge');
		$this->addJsonHook('QuokkaVacation', 'JsonVacation');
		$this->addJsonHook('QuokkaSnooze', 'JsonSnooze');
		$this->addJsonHook('QuokkaSnoozed', 'JsonSnoozed');
		$this->addJsonHook('QuokkaUnsnooze', 'JsonUnsnooze');
		$this->addJsonHook('QuokkaScheduleFolder', 'JsonScheduleFolder');
		$this->addJsonHook('QuokkaSchedule', 'JsonSchedule');
		$this->addJsonHook('QuokkaScheduled', 'JsonScheduled');
		// to do: the starred emails, with due dates (worker/tasks.py)
		$this->addJsonHook('QuokkaTasks', 'JsonTasks');
		$this->addJsonHook('QuokkaTaskSet', 'JsonTaskSet');
		$this->addJsonHook('QuokkaTaskDone', 'JsonTaskDone');
		$this->addJsonHook('QuokkaTaskDue', 'JsonTaskDue');
	}

	private static function appUrl(string $sName) : string
	{
		$sUrl = \trim((string) \getenv($sName));
		return \preg_match('#^https?://#i', $sUrl) ? \rtrim($sUrl, '/') : '';
	}

	/** Kooka's calendar is shown inside Quokka (Common/CalendarPanel.js): its address, and only it, may be framed */
	public function ContentSecurityPolicy(\SnappyMail\HTTP\CSP $CSP) : void
	{
		$aUrl = \parse_url($this->calendarBase());
		if (!empty($aUrl['scheme']) && !empty($aUrl['host'])) {
			$CSP->add('frame-src', "'self'");
			$CSP->add('frame-src', $aUrl['scheme'] . '://' . $aUrl['host'] . (empty($aUrl['port']) ? '' : ':' . $aUrl['port']));
		}
	}

	/** The categories this person turned off, and Kooka's calendar (when Kooka is there), for the page from the start */
	public function FilterAppData($bAdmin, &$aResult) : void
	{
		if (!$bAdmin && \is_array($aResult) && !empty($aResult['Auth'])) {
			$sKooka = $this->calendarBase();
			$aResult['QuokkaCalendarUrl'] = $sKooka ? $sKooka . '/#/calendar' : '';
			$aResult['QuokkaFamilyApps'] = $this->familyApps();
			// rules are Settings → Rules (on Sieve where there is Sieve): SnappyMail's own filters would activate another
			// script, and Quokka's would stop
			isset($aResult['Capa']) && \is_array($aResult['Capa']) && $aResult['Capa']['Sieve'] = false;
			try {
				$aResult['QuokkaHiddenCategories'] = \array_values($this->settings()['hiddenCategories'] ?? array());
			} catch (\Throwable $oException) {
			}
		}
	}

	/**
	 * The app switcher, as in the other family apps: {home: Wombat's address, icon, self, apps [{id, name, url, icon}]}, or null
	 * (no Pocket ID sign-in, Wombat not set up or not answering). Also tells Wombat's home which mailboxes are this
	 * person's (QuokkaHub::seen), for the unread emails.
	 */
	private function familyApps() : ?array
	{
		try {
			$aWho = $this->who();
			if ('ok' !== $aWho['state']) {
				return null;
			}
			\QuokkaHub::seen((int) $aWho['user']['hub_id'], self::mailboxes());
			$aFamily = \QuokkaHub::family($aWho, (int) ($this->settings()['hubFamily'] ?? 0));
			$aApps = array();
			foreach ($aFamily['switch'] ?? array() as $aApp) {
				$aApps[] = $aApp + array('icon' => self::appIcon($aApp['id']));
			}
			return array('home' => $aWho['hub_url'] ?? '', 'icon' => self::appIcon('wombat'), 'self' => self::appIcon('quokka'),
				'apps' => $aApps);
		} catch (\Throwable $oException) {
			\error_log('Quokka: family apps: ' . $oException->getMessage());
			return null;
		}
	}

	/** The others of the family as suggestions when writing (FamilySuggestions.php) */
	public function MainFabrica(string $sName, &$mResult) : void
	{
		if ('suggestions' === $sName && \class_exists('QuokkaHub')) {
			require_once __DIR__ . '/FamilySuggestions.php';
			\is_array($mResult) || $mResult = array();
			$mResult[] = new \QuokkaFamilySuggestions();
		}
	}

	/** The family apps' logos (apps/*.svg, the same as famkit's), as data: addresses for the page */
	private static function appIcon(string $sId) : string
	{
		$sFile = __DIR__ . '/apps/' . \preg_replace('/[^a-z]/', '', $sId) . '.svg';
		return \is_file($sFile) ? 'data:image/svg+xml;base64,' . \base64_encode((string) \file_get_contents($sFile)) : '';
	}

	/**
	 * ?QuokkaHubSummary/<family>&user=<hub id>: Wombat's home asks for the unread emails of that person
	 * → {linked: false} (never opened Quokka after a Pocket ID sign-in, or not for 90 days)
	 * | {linked: true, unread: n, mailboxes: [{address, unread}], url}
	 * Only the counts of the INBOX, as the worker last saw them (it reads every mailbox each minute): no email, no
	 * subject. Wombat asks only for the person viewing its home, and only when they may use Quokka in that family.
	 */
	public function HubSummary(string $sName = '', string $sFamily = '') : bool
	{
		\header('Content-Type: application/json; charset=utf-8');
		\header('Cache-Control: no-store');
		if (!\QuokkaHub::isWombat()) {
			\MailSo\Base\Http::StatusHeader(401);
			echo \json_encode(array('error' => 'Unknown key'));
			return true;
		}
		$aBoxes = \QuokkaHub::mailboxesOf((int) ($_GET['user'] ?? 0));
		if (!$aBoxes) {
			echo \json_encode(array('linked' => false));
			return true;
		}
		[$iStatus, $aOut] = self::worker('/inbox', array('accounts' => $aBoxes, 'limit' => 1, 'folders' => true), 3);
		if (200 !== $iStatus) {
			\MailSo\Base\Http::StatusHeader(502);
			echo \json_encode(array('error' => 'The worker does not answer'));
			return true;
		}
		$aList = array();
		foreach ($aBoxes as $sBox) {
			// INBOX's count from the mail server (STATUS), else the worker's index (the last INDEX_DAYS days)
			$iUnread = null;
			foreach ($aOut['folders'][$sBox] ?? array() as $aFolder) {
				if ('inbox' === ($aFolder['role'] ?? '') && null !== ($aFolder['unseen'] ?? null)) {
					$iUnread = (int) $aFolder['unseen'];
				}
			}
			$iUnread = $iUnread ?? (isset($aOut['unread'][$sBox]) ? (int) $aOut['unread'][$sBox] : null);
			if (null !== $iUnread) {
				$aList[] = array('address' => $sBox, 'unread' => $iUnread);
			}
		}
		$sUrl = \rtrim(\trim((string) \getenv('QUOKKA_PUBLIC_URL')), '/');
		echo \json_encode(array('linked' => true, 'unread' => \array_sum(\array_column($aList, 'unread')), 'mailboxes' => $aList,
			'url' => \preg_match('#^https?://#i', $sUrl) ? $sUrl : null));
		return true;
	}

	/** {hidden: ["social", …]}: the category keys not to show */
	public function JsonCategorieSave()
	{
		$aHidden = \array_values(\array_unique(\array_filter((array) $this->jsonParam('hidden', array()),
			fn($s) => \is_string($s) && \preg_match('/^[a-z]{1,30}$/D', $s))));
		$aSettings = $this->settings();
		$aSettings['hiddenCategories'] = \array_slice($aHidden, 0, 30);
		return $this->jsonResponse(__FUNCTION__, $this->saveUserSettings($aSettings));
	}

	/**
	 * Settings → Family apps: {state: off | no_pocket_id | unknown | no_family | down | ok, name, families [{id, name,
	 * apps}], family (the one in use), kooka, pelican (may use them there)}
	 */
	public function JsonGet()
	{
		$aWho = $this->who((bool) $this->jsonParam('fresh', false));
		$aOut = array('state' => $aWho['state'], 'name' => '', 'families' => array(), 'family' => 0, 'kooka' => false, 'pelican' => false);
		if ('ok' === $aWho['state']) {
			$aFamily = \QuokkaHub::family($aWho, (int) ($this->settings()['hubFamily'] ?? 0));
			$aOut['name'] = $aWho['user']['name'];
			$aOut['families'] = \array_map(fn($f) => array('id' => $f['id'], 'name' => $f['name'], 'apps' => $f['apps']), $aWho['families']);
			$aOut['family'] = $aFamily['id'];
			$aOut['kooka'] = \in_array('kooka', $aFamily['apps'], true);
			$aOut['pelican'] = \in_array('pelican', $aFamily['apps'], true);
		}
		return $this->jsonResponse(__FUNCTION__, $aOut);
	}

	/** {family: Wombat id}: the family the apps are used in, for who is in more than one */
	public function JsonSave()
	{
		$aWho = $this->who();
		$iFamily = (int) $this->jsonParam('family', 0);
		if ('ok' !== $aWho['state'] || !\in_array($iFamily, \array_column($aWho['families'], 'id'), true)) {
			return $this->jsonResponse(__FUNCTION__, array('error' => 'ERR_NOT_LINKED'));
		}
		$aSettings = $this->settings();
		$aSettings['hubFamily'] = $iFamily;
		return $this->jsonResponse(__FUNCTION__, $this->saveUserSettings($aSettings));
	}

	/** {folder, uid, mimeIndex ('' = the whole email), fileName, title} → Pelican's import queue */
	public function JsonToPelican()
	{
		[$aWho, $aFamily, $aError] = $this->linked('pelican');
		if ($aError) {
			return $this->jsonResponse(__FUNCTION__, $aError);
		}
		$sFolder = (string) $this->jsonParam('folder', '');
		$iUid = (int) $this->jsonParam('uid', 0);
		$sMimeIndex = \preg_replace('/[^0-9.]/', '', (string) $this->jsonParam('mimeIndex', ''));
		$sFileName = \trim((string) $this->jsonParam('fileName', '')) ?: 'email.eml';
		if (!$sFolder || 1 > $iUid) {
			return $this->jsonResponse(__FUNCTION__, array('error' => 'ERR_MESSAGE_NOT_FOUND'));
		}

		$oActions = \RainLoop\Api::Actions();
		$oAccount = $oActions->getAccountFromToken();
		if (!$oActions->ImapClient()->IsLoggined()) {
			$oAccount->ImapConnectAndLogin($oActions->Plugins(), $oActions->ImapClient(), $oActions->Config());
		}
		$sData = '';
		$oActions->MailClient()->MessageMimeStream(function ($rResource) use (&$sData) {
			if (\is_resource($rResource)) {
				$sData = (string) \stream_get_contents($rResource, self::MAX_FILE + 1);
			}
		}, $sFolder, $iUid, $sMimeIndex);
		if ('' === $sData || self::MAX_FILE < \strlen($sData)) {
			return $this->jsonResponse(__FUNCTION__, array('error' => '' === $sData ? 'ERR_ATTACHMENT_NOT_FOUND' : 'ERR_FILE_TOO_BIG'));
		}

		[$iStatus, $aData] = \QuokkaHub::ask($aWho, $aFamily, 'pelican', 'POST', '/imports', array(), array(
			'file_name' => \mb_substr(\str_replace(array('"', "\r", "\n", '/', '\\'), '', $sFileName), 0, 200),
			'content' => \base64_encode($sData),
			'title' => \str_replace(array("\r", "\n"), ' ', \mb_substr((string) $this->jsonParam('title', ''), 0, 200)),
			'category' => 'home'
		), 60);
		unset($sData);
		return $this->jsonResponse(__FUNCTION__, self::appResult($iStatus, $aData, 'Pelican'));
	}

	/** {title, dueDate (YYYY-MM-DD), notes} → a deadline in Kooka, reminded three days before */
	public function JsonToKooka()
	{
		[$aWho, $aFamily, $aError] = $this->linked('kooka');
		if ($aError) {
			return $this->jsonResponse(__FUNCTION__, $aError);
		}
		$sDue = (string) $this->jsonParam('dueDate', '');
		if (!\preg_match('/^\d{4}-\d{2}-\d{2}$/D', $sDue)) {
			return $this->jsonResponse(__FUNCTION__, array('error' => 'ERR_NO_DUE_DATE'));
		}
		[$iStatus, $aData] = \QuokkaHub::ask($aWho, $aFamily, 'kooka', 'POST', '/reminders', array(), array(
			'category' => 'money',
			'title' => \mb_substr(\trim((string) $this->jsonParam('title', '')) ?: 'Deadline', 0, 200),
			'due_date' => $sDue,
			'remind_days' => 3,
			'notes' => \mb_substr((string) $this->jsonParam('notes', ''), 0, 2000)
		));
		return $this->jsonResponse(__FUNCTION__, self::appResult($iStatus, $aData, 'Kooka'));
	}

	/**
	 * Unsubscribe from the list that sent an email. The header is read here, from the mailbox, never taken from the
	 * page. One-click (RFC 8058: an https address and "List-Unsubscribe-Post: List-Unsubscribe=One-Click") is done
	 * from the server: {done: true}. Otherwise the page gets what people do themselves: {mailto} (an email to send)
	 * or {url} (a page to open).
	 */
	public function JsonUnsubscribe()
	{
		$sFolder = (string) $this->jsonParam('folder', '');
		$iUid = (int) $this->jsonParam('uid', 0);
		if (!$sFolder || 1 > $iUid) {
			return $this->jsonResponse(__FUNCTION__, array('error' => 'ERR_MESSAGE_NOT_FOUND'));
		}
		$oActions = \RainLoop\Api::Actions();
		$oAccount = $oActions->getAccountFromToken();
		if (!$oActions->ImapClient()->IsLoggined()) {
			$oAccount->ImapConnectAndLogin($oActions->Plugins(), $oActions->ImapClient(), $oActions->Config());
		}
		$oHeaders = $oActions->MailClient()->Message($sFolder, $iUid)?->Headers;
		$aLinks = self::unsubscribeLinks($oHeaders ? $oHeaders->ValueByName(\MailSo\Mime\Enumerations\Header::LIST_UNSUBSCRIBE) : '');
		if (!$aLinks['url'] && !$aLinks['mailto']) {
			return $this->jsonResponse(__FUNCTION__, array('error' => 'ERR_UNSUBSCRIBE_NO_WAY'));
		}
		$bOneClick = $oHeaders && \preg_match('/List-Unsubscribe\s*=\s*One-Click/i',
			$oHeaders->ValueByName(\MailSo\Mime\Enumerations\Header::LIST_UNSUBSCRIBE_POST));
		if ($bOneClick && \str_starts_with(\strtolower($aLinks['url']), 'https://')) {
			try {
				$oRequest = \SnappyMail\HTTP\Request::factory();
				$oRequest->timeout = 20;
				$oRequest->block_private_ips = true;   // an address written by whoever sent the email
				$oRequest->verify_peer = true;         // SnappyMail's client does not check certificates by default
				$oResponse = $oRequest->doRequest('POST', $aLinks['url'], 'List-Unsubscribe=One-Click',
					array('Content-Type: application/x-www-form-urlencoded'));
				$iStatus = $oResponse ? (int) $oResponse->status : 0;
				if (200 <= $iStatus && 300 > $iStatus) {
					return $this->jsonResponse(__FUNCTION__, array('done' => true));
				}
			} catch (\Throwable $oException) {
				\error_log('Quokka: ' . $oException);
			}
			// the sender's server said no: fall back to what people can do themselves
		}
		return $this->jsonResponse(__FUNCTION__, $aLinks['mailto'] ? array('mailto' => $aLinks['mailto']) : array('url' => $aLinks['url']));
	}

	/** "<https://x/u?id=1>, <mailto:u@x?subject=unsub>" → {url, mailto}: the first of each, http(s) and mailto only */
	public static function unsubscribeLinks(string $sHeader) : array
	{
		$aLinks = array('url' => '', 'mailto' => '');
		\preg_match_all('/<\s*([^>\s]+)\s*>/', $sHeader, $aMatches);
		foreach ($aMatches[1] as $sLink) {
			if (!$aLinks['url'] && \preg_match('#^https?://[^\s"\'<>]+$#iD', $sLink)) {
				$aLinks['url'] = $sLink;
			} else if (!$aLinks['mailto'] && \preg_match('/^mailto:[^\s"\'<>]+$/iD', $sLink)) {
				$aLinks['mailto'] = $sLink;
			}
		}
		return $aLinks;
	}

	// ---------- invitations in emails: Kooka is the calendar ----------

	/** A call to Kooka's calendar through Wombat, as this person: [status, data] (0: not linked or not reachable) */
	private function kooka(string $sMethod, string $sPath, array $aQuery = array(), ?array $aData = null) : array
	{
		[$aWho, $aFamily, $aError] = $this->linked('kooka');
		return $aError ? array(0, array()) : \QuokkaHub::ask($aWho, $aFamily, 'kooka', $sMethod, $sPath, $aQuery, $aData, 15);
	}

	/** The event of the invitation in an email ({folder, uid}), read from the mailbox: [event, account] or [null, …] */
	private function invitation() : array
	{
		require_once __DIR__ . '/Ics.php';
		$sFolder = (string) $this->jsonParam('folder', '');
		$iUid = (int) $this->jsonParam('uid', 0);
		$oActions = \RainLoop\Api::Actions();
		$oAccount = $oActions->getAccountFromToken();
		if (!$sFolder || 1 > $iUid) {
			return array(null, $oAccount);
		}
		if (!$oActions->ImapClient()->IsLoggined()) {
			$oAccount->ImapConnectAndLogin($oActions->Plugins(), $oActions->ImapClient(), $oActions->Config());
		}
		$oMessage = $oActions->MailClient()->Message($sFolder, $iUid);
		$sPart = $sEncoding = '';
		$iBest = 0;
		foreach ($oMessage?->Attachments ?: array() as $oAttachment) {
			$sType = \strtolower($oAttachment->ContentType());
			$sName = \strtolower($oAttachment->FileName());
			// the text/calendar part says what the email is (an invitation, a reply, a cancellation): it wins
			$iScore = 'text/calendar' === $sType ? 2 : ('application/ics' === $sType || \str_ends_with($sName, '.ics') ? 1 : 0);
			if ($iScore > $iBest) {
				[$iBest, $sPart, $sEncoding] = array($iScore, $oAttachment->PartID(), \strtolower($oAttachment->ContentTransferEncoding()));
			}
		}
		if (!$sPart) {
			return array(null, $oAccount);
		}
		$sData = '';
		$oActions->MailClient()->MessageMimeStream(function ($rResource) use (&$sData) {
			if (\is_resource($rResource)) {
				$sData = (string) \stream_get_contents($rResource, 512 * 1024);
			}
		}, $sFolder, $iUid, $sPart);
		// decoded by the mail server or by SnappyMail, depending on the server: when it still is not, here
		if (!\str_contains($sData, 'BEGIN:VCALENDAR')) {
			$sDecoded = \base64_decode(\preg_replace('/\s+/', '', $sData), true);
			if ($sDecoded && \str_contains($sDecoded, 'BEGIN:VCALENDAR')) {
				$sData = $sDecoded;
			}
		}
		if ('quoted-printable' === $sEncoding && \preg_match('/=\r?\n|=3D/', $sData)) {
			$sData = \quoted_printable_decode($sData);
		}
		if (!\mb_check_encoding($sData, 'UTF-8')) {
			$sData = \mb_convert_encoding($sData, 'UTF-8', 'ISO-8859-1');
		}
		$sZone = \trim((string) \getenv('TZ')) ?: \date_default_timezone_get();
		return array(\QuokkaIcs::parse($sData, $sZone), $oAccount);
	}

	/** This person among the attendees (any of their mailboxes, or an identity of this one): the attendee or null */
	private static function myAttendee(array $aEvent, $oAccount) : ?array
	{
		$aMine = \array_map('strtolower', self::mailboxes());
		$aMine[] = \strtolower($oAccount->Email());
		try {
			foreach (\RainLoop\Api::Actions()->GetIdentities($oAccount) as $oIdentity) {
				$aMine[] = \strtolower($oIdentity->Email());
			}
		} catch (\Throwable $oException) {
		}
		foreach ($aEvent['attendees'] as $aAttendee) {
			if (\in_array($aAttendee['email'], $aMine, true)) {
				return $aAttendee;
			}
		}
		return null;
	}

	/**
	 * {folder, uid} → {event, canReply, kooka: linked, saved {id, url}|null, conflicts [...], sameDay [...]}
	 * conflicts: the person's timed things in Kooka that overlap the event; sameDay: whole-day ones on its days.
	 */
	public function JsonInvite()
	{
		[$aEvent, $oAccount] = $this->invitation();
		if (!$aEvent) {
			return $this->jsonResponse(__FUNCTION__, array('event' => null));
		}
		$aMe = self::myAttendee($aEvent, $oAccount);
		$aOut = array(
			'event' => \array_diff_key($aEvent, array('lines' => 1)),
			'canReply' => 'REQUEST' === $aEvent['method'] && $aEvent['organizer'] && $aMe
				&& !\in_array($aEvent['organizer']['email'], \array_map('strtolower', self::mailboxes()), true),
			'kooka' => false, 'saved' => null, 'conflicts' => array(), 'sameDay' => array()
		);
		$sFrom = $aEvent['start']['date'];
		$sTo = \max($sFrom, \min($aEvent['end']['date'], \date('Y-m-d', \strtotime($sFrom . ' +31 days'))));
		[$iStatus, $aBusy] = $this->kooka('GET', '/calendar/busy', array('start' => $sFrom, 'end' => $sTo));
		if (200 === $iStatus) {
			$aOut['kooka'] = true;
			$sStart = $sFrom . ' ' . ($aEvent['start']['time'] ?? '00:00');
			$sEnd = $aEvent['end']['date'] . ' ' . ($aEvent['end']['time'] ?? '24:00');
			foreach ($aBusy as $aItem) {
				if ($aItem['all_day'] || $aEvent['allDay']) {
					$aOut['sameDay'][] = $aItem;
					continue;
				}
				$sItemEnd = $aItem['date'] . ' ' . ($aItem['end_time'] ?: \date('H:i', \strtotime($aItem['time'] . ' +1 hour')));
				if ($aItem['end_time'] && $aItem['end_time'] <= $aItem['time']) {
					$sItemEnd = $aItem['date'] . ' 24:00';
				}
				if ($aItem['date'] . ' ' . $aItem['time'] < $sEnd && $sItemEnd > $sStart) {
					$aOut['conflicts'][] = $aItem;
				}
			}
			if ($aEvent['uid']) {
				[$iSaved, $aSaved] = $this->kooka('GET', '/calendar/invite', array('uid' => $aEvent['uid']));
				if (200 === $iSaved && !empty($aSaved['saved'])) {
					$aOut['saved'] = array('id' => $aSaved['id'], 'url' => $aSaved['url']);
					// already in the calendar: it is no conflict with itself
					$fOther = fn($aItem) => $aItem['id'] !== $aSaved['id'];
					$aOut['conflicts'] = \array_values(\array_filter($aOut['conflicts'], $fOther));
					$aOut['sameDay'] = \array_values(\array_filter($aOut['sameDay'], $fOther));
				}
			}
		}
		return $this->jsonResponse(__FUNCTION__, $aOut);
	}

	/**
	 * {folder, uid, answer: accept | tentative | decline | save | remove, lang}
	 * accept, tentative, save: into Kooka (once per event: again, it updates it); decline, remove: out of it.
	 * accept, tentative, decline on an invitation also answer the organiser by email (iTIP REPLY).
	 * → {saved {id, url}|null, replied, error?}
	 */
	public function JsonInviteAnswer()
	{
		$sAnswer = (string) $this->jsonParam('answer', '');
		if (!\in_array($sAnswer, array('accept', 'tentative', 'decline', 'save', 'remove'), true)) {
			return $this->jsonResponse(__FUNCTION__, array('error' => 'invalid'));
		}
		[$aEvent, $oAccount] = $this->invitation();
		if (!$aEvent || !$aEvent['uid']) {
			return $this->jsonResponse(__FUNCTION__, array('error' => 'ERR_INVITE_UNREADABLE'));
		}
		$bEn = \str_starts_with((string) $this->jsonParam('lang', 'it'), 'en');
		$aOut = array('saved' => null, 'replied' => false);

		// Kooka
		if ('decline' === $sAnswer || 'remove' === $sAnswer) {
			$this->kooka('POST', '/calendar/invite', array(), array('uid' => $aEvent['uid'], 'status' => 'cancelled'));
		} else {
			$aNotes = array();
			if ($aEvent['organizer']) {
				$aNotes[] = ($bEn ? 'Organiser: ' : 'Organizzatore: ') . \trim($aEvent['organizer']['name'] . ' <' . $aEvent['organizer']['email'] . '>');
			}
			$bSameDay = $aEvent['start']['date'] === $aEvent['end']['date'];
			if (!$bSameDay) {
				$aNotes[] = ($bEn ? 'Until ' : 'Fino al ') . $aEvent['end']['date'] . ($aEvent['end']['time'] ? ' ' . $aEvent['end']['time'] : '');
			}
			if ('tentative' === $sAnswer) {
				$aNotes[] = $bEn ? 'Answered: maybe' : 'Risposta: forse';
			}
			if ($aEvent['description']) {
				$aNotes[] = "\n" . \mb_substr($aEvent['description'], 0, 1500);
			}
			[$iStatus, $aSaved] = $this->kooka('POST', '/calendar/invite', array(), array(
				'uid' => $aEvent['uid'],
				'status' => 'tentative' === $sAnswer ? 'tentative' : 'confirmed',
				'title' => $aEvent['summary'] ?: ($bEn ? 'Event' : 'Evento'),
				'date' => $aEvent['start']['date'],
				'time' => $aEvent['start']['time'],
				'end_time' => $bSameDay ? $aEvent['end']['time'] : null,
				'location' => \mb_substr($aEvent['location'], 0, 200),
				'notes' => \implode("\n", $aNotes)
			));
			if (200 === $iStatus || 201 === $iStatus) {
				$aOut['saved'] = array('id' => $aSaved['id'] ?? null, 'url' => $aSaved['url'] ?? '');
			} else {
				$aOut['error'] = 0 === $iStatus ? 'ERR_NOT_LINKED' : 'ERR_KOOKA_SAVE';
				$aOut['app'] = 'Kooka';
			}
		}

		// the organiser
		$aMe = self::myAttendee($aEvent, $oAccount);
		$sPartstat = array('accept' => 'ACCEPTED', 'tentative' => 'TENTATIVE', 'decline' => 'DECLINED')[$sAnswer] ?? '';
		if ($sPartstat && $aMe && 'REQUEST' === $aEvent['method'] && $aEvent['organizer']) {
			try {
				$this->sendReply($oAccount, $aEvent, $aMe, $sPartstat, $bEn);
				$aOut['replied'] = true;
			} catch (\Throwable $oException) {
				\error_log('Quokka: invitation reply not sent: ' . $oException->getMessage());
				$aOut['error'] = 'ERR_INVITE_REPLY';
			}
		}
		return $this->jsonResponse(__FUNCTION__, $aOut);
	}

	private function sendReply($oAccount, array $aEvent, array $aMe, string $sPartstat, bool $bEn) : void
	{
		$oActions = \RainLoop\Api::Actions();
		$oIdentity = $oActions->GetIdentityByID($oAccount, '', true);
		$sName = $oIdentity ? $oIdentity->Name() : '';
		$aWords = $bEn
			? array('ACCEPTED' => array('Accepted', 'has accepted'), 'TENTATIVE' => array('Tentative', 'might come to'), 'DECLINED' => array('Declined', 'has declined'))
			: array('ACCEPTED' => array('Accettato', 'ha accettato'), 'TENTATIVE' => array('Forse', 'forse parteciperà a'), 'DECLINED' => array('Rifiutato', 'ha rifiutato'));
		[$sPrefix, $sVerb] = $aWords[$sPartstat];

		$oMessage = new \MailSo\Mime\Message();
		$oMessage->DoesNotAddDefaultXMailer();
		$oMessage->SetFrom(new \MailSo\Mime\Email($oIdentity ? $oIdentity->Email() : $oAccount->Email(), $sName));
		$oFrom = $oMessage->GetFrom();
		$oMessage->RegenerateMessageId($oFrom ? $oFrom->GetDomain() : '');
		$oMessage->SetTo(new \MailSo\Mime\EmailCollection(
			$aEvent['organizer']['name'] ? "\"{$aEvent['organizer']['name']}\" <{$aEvent['organizer']['email']}>" : $aEvent['organizer']['email']));
		$oMessage->SetSubject("{$sPrefix}: {$aEvent['summary']}");

		$oAlternative = new \MailSo\Mime\Part;
		$oAlternative->Headers->AddByName(\MailSo\Mime\Enumerations\Header::CONTENT_TYPE, 'multipart/alternative');
		$oAlternative->addPlain(\trim(($sName ?: $aMe['email']) . " {$sVerb}: {$aEvent['summary']}"));
		$oCalendar = new \MailSo\Mime\Part;
		$oCalendar->Headers->AddByName(\MailSo\Mime\Enumerations\Header::CONTENT_TYPE, 'text/calendar; charset=utf-8; method=REPLY');
		$oCalendar->Headers->AddByName(\MailSo\Mime\Enumerations\Header::CONTENT_TRANSFER_ENCODING, 'quoted-printable');
		$oCalendar->Body = \MailSo\Base\StreamWrappers\Binary::CreateStream(
			\MailSo\Base\ResourceRegistry::CreateMemoryResourceFromString(\QuokkaIcs::reply($aEvent, $aMe['email'], $sName, $sPartstat)),
			'convert.quoted-printable-encode'
		);
		$oAlternative->SubParts->append($oCalendar);
		$oMessage->SubParts->append($oAlternative);
		$oActions->SendBuiltMessage($oAccount, $oMessage);
	}

	// ---------- notifications with Quokka closed: the worker sends them (worker/push.py) ----------

	/** A signed call to the worker's notifications service, on the internal network. [status, data] */
	private static function worker(string $sPath, array $aData = array(), int $iTimeout = 15) : array
	{
		$sSecret = \trim((string) \getenv('QUOKKA_SECRET'));
		// QUOKKA_SORTER_URL: the name before (the service was called "sorter")
		$sBase = \rtrim(\trim((string) \getenv('QUOKKA_WORKER_URL')) ?: \trim((string) \getenv('QUOKKA_SORTER_URL'))
			?: 'http://quokka-worker:8025', '/');
		if (32 > \strlen($sSecret)) {
			return array(0, array());
		}
		$sBody = $aData ? \json_encode($aData) : '';
		$sTime = (string) \time();
		$sSign = \hash_hmac('sha256', "{$sTime}\n{$sPath}\n{$sBody}", \hash('sha256', 'quokka-push|' . $sSecret, true));
		try {
			$oRequest = \SnappyMail\HTTP\Request::factory();
			$oRequest->timeout = $iTimeout;
			$oRequest->block_private_ips = false;   // the worker is on the stack's own network
			$oResponse = $oRequest->doRequest($aData ? 'POST' : 'GET', $sBase . $sPath, $sBody, array(
				'Content-Type: application/json', 'X-Quokka-Time: ' . $sTime, 'X-Quokka-Sign: ' . $sSign
			));
		} catch (\Throwable $oException) {
			\error_log('Quokka notifications: the worker does not answer: ' . $oException->getMessage());
			return array(0, array());
		}
		$aOut = \json_decode((string) ($oResponse->body ?? ''), true);
		return array($oResponse ? (int) $oResponse->status : 0, \is_array($aOut) ? $aOut : array());
	}

	/** The person's mailboxes: the main one, then the added ones */
	private static function mailboxes() : array
	{
		$oActions = \RainLoop\Api::Actions();
		$oMain = $oActions->getMainAccountFromToken(false);
		if (!$oMain) {
			return array();
		}
		return \array_values(\array_unique(\array_merge(array($oMain->Email()), \array_keys($oActions->GetAccounts($oMain)))));
	}

	/** The mailbox the person is in now: notifications are set per mailbox */
	private static function mailbox() : string
	{
		$oAccount = \RainLoop\Api::Actions()->getAccountFromToken(false);
		return $oAccount ? $oAccount->Email() : '';
	}

	/**
	 * The person's mailboxes (the main one and the added ones, with their passwords) to the worker, which keeps them
	 * sealed with QUOKKA_SECRET and reads them from then on: categories and notifications with nothing to set up.
	 * At every sign-in and after an account is added or changed; a worker that does not answer never stops a sign-in.
	 */
	public function RegisterMailboxes() : void
	{
		if (32 > \strlen(\trim((string) \getenv('QUOKKA_SECRET')))) {
			return;
		}
		try {
			$oActions = \RainLoop\Api::Actions();
			$oMain = $oActions->getMainAccountFromToken(false);
			if (!$oMain) {
				return;
			}
			$aBoxes = array($oMain->Email() => $oMain->ImapPass());
			foreach ($oActions->GetAccounts($oMain) as $aAccount) {
				$oAccount = \RainLoop\Model\AdditionalAccount::NewInstanceFromTokenArray($oActions, $aAccount);
				if ($oAccount && \strlen($oAccount->ImapPass())) {
					$aBoxes[$oAccount->Email()] = $oAccount->ImapPass();
				}
			}
			foreach ($aBoxes as $sEmail => $sPassword) {
				[$iStatus] = self::worker('/register', array('account' => $sEmail, 'password' => $sPassword), 3);
				if (0 === $iStatus) {
					break;   // not there: no point waiting for each mailbox
				}
			}
		} catch (\Throwable $oException) {
			\error_log('Quokka: mailboxes not passed on to the worker: ' . $oException->getMessage());
		}
	}

	/**
	 * The notifications Dovecot triggers (plugins/push-notifications) as the worker's were: the sender's picture, the
	 * quokka badge, a tap that opens that email in that mailbox (Quokka switches to it)
	 */
	public function PushPayload(array &$aPayload, string $sEmail, array $aEvent) : void
	{
		$sBase = (string) \preg_replace('/[?#].*$/', '', (string) \strstr($aPayload['url'] . '#', '#', true));
		if ('messagenew' !== \strtolower((string) ($aEvent['event'] ?? ''))) {
			$aPayload['badge'] = $sBase . 'quokka-badge.png';           // another message (the worker's reminders): as it is
			return;
		}
		$sAddress = '';
		try {
			$sAddress = \MailSo\Mime\Email::Parse(\MailSo\Base\Utils::DecodeHeaderValue((string) ($aEvent['from'] ?? '')))->GetEmail();
		} catch (\Throwable $oException) {
		}
		$aPayload['icon'] = \str_contains($sAddress, '@')
			? $sBase . '?Avatar/0/' . \rtrim(\strtr(\base64_encode(\strtolower($sAddress)), '+/', '-_'), '=') . '/q'
			: $sBase . 'quokka-icon.png';
		$aPayload['badge'] = $sBase . 'quokka-badge.png';
		$iUid = (int) ($aEvent['imap-uid'] ?? 0);
		$aPayload['url'] = $sBase . '?quokka-account=' . \rawurlencode($sEmail) . '#/mailbox/INBOX' . ($iUid ? '/m' . $iUid : '');
	}

	/** {endpoint} → {available, watched, every, subscribed, key, mailbox} */
	public function JsonPushStatus()
	{
		[$iKey, $aKey] = self::worker('/key');
		if (200 !== $iKey || empty($aKey['key'])) {
			return $this->jsonResponse(__FUNCTION__, array('available' => false));
		}
		$aParams = array('account' => self::mailbox(), 'endpoint' => (string) $this->jsonParam('endpoint', ''));
		[, $aStatus] = self::worker('/status', $aParams);
		if (empty($aStatus['watched'])) {
			// signed in before Quokka passed mailboxes on (kept signed in): pass them on now
			$this->RegisterMailboxes();
			[, $aStatus] = self::worker('/status', $aParams);
		}
		return $this->jsonResponse(__FUNCTION__, array('available' => true, 'key' => $aKey['key'], 'mailbox' => self::mailbox()) + $aStatus);
	}

	/** {subscription, lang}: this device gets the notifications of this mailbox */
	public function JsonPushSubscribe()
	{
		$aSub = $this->jsonParam('subscription', array());
		$sUrl = \rtrim(\trim((string) \getenv('QUOKKA_PUBLIC_URL')), '/');
		if (!$sUrl) {
			$sUrl = (($_SERVER['HTTPS'] ?? '') === 'on' || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https' ? 'https' : 'http')
				. '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost');
		}
		// every mailbox of the person (main and added) on this device, one test notification at the end naming them
		$this->RegisterMailboxes();
		$aBoxes = self::mailboxes();
		$sCurrent = self::mailbox();
		$aBase = array('subscription' => \is_array($aSub) ? $aSub : array(), 'url' => $sUrl . '/', 'lang' => (string) $this->jsonParam('lang', 'it'));
		foreach ($aBoxes as $sEmail) {
			if ($sEmail !== $sCurrent) {
				self::worker('/subscribe', array('account' => $sEmail, 'test' => false) + $aBase);
			}
		}
		[$iStatus, $aOut] = self::worker('/subscribe', array('account' => $sCurrent, 'label' => \implode(', ', $aBoxes)) + $aBase);
		return $this->jsonResponse(__FUNCTION__, 200 === $iStatus ? $aOut : array('error' => $aOut['error'] ?? 'unavailable'));
	}

	public function JsonPushUnsubscribe()
	{
		// every mailbox on this device, as they were turned on together
		[$iStatus] = self::worker('/unsubscribe', array('endpoint' => (string) $this->jsonParam('endpoint', '')));
		return $this->jsonResponse(__FUNCTION__, 200 === $iStatus);
	}

	/** {every}: minutes between two notifications of this mailbox (0 = as soon as an email arrives) */
	public function JsonPushEvery()
	{
		[$iStatus, $aOut] = self::worker('/every', array('account' => self::mailbox(), 'every' => (int) $this->jsonParam('every', 5)));
		return $this->jsonResponse(__FUNCTION__, 200 === $iStatus ? $aOut : array('error' => $aOut['error'] ?? 'unavailable'));
	}

	/** {email}: a tap on a notification of another of the person's mailboxes: switch to it ({switched}) */
	public function JsonOpenAccount()
	{
		$sEmail = \SnappyMail\IDN::emailToAscii(\trim((string) $this->jsonParam('email', '')));
		$oCurrent = \RainLoop\Api::Actions()->getAccountFromToken(false);
		if (!$sEmail || !$oCurrent || \strtolower($oCurrent->Email()) === \strtolower($sEmail)) {
			return $this->jsonResponse(__FUNCTION__, array('switched' => false));
		}
		try {
			$bOk = \RainLoop\Api::Actions()->switchAccount(new \MailSo\Mime\Email($sEmail));
		} catch (\Throwable $oException) {
			$bOk = false;   // not one of this person's mailboxes, or it does not open: stay where we are
		}
		return $this->jsonResponse(__FUNCTION__, array('switched' => $bOk));
	}

	// ---------- Settings → Accounts: each mailbox with its own things, without switching to it ----------
	// The mailbox is the one named in QuokkaAccount (see Actions/UserAuth.php getAccountFromToken), else the open one.

	/** The folders this mailbox uses as Sent, Drafts, Spam, Trash and Archive ('' when not chosen) */
	public function JsonBoxInfo()
	{
		$oAccount = \RainLoop\Api::Actions()->getAccountFromToken();
		$oSettings = \RainLoop\Api::Actions()->SettingsProvider(true)->Load($oAccount);
		$aOut = array('email' => $oAccount->Email());
		foreach (array('sent' => 'SentFolder', 'drafts' => 'DraftsFolder', 'junk' => 'JunkFolder',
			'trash' => 'TrashFolder', 'archive' => 'ArchiveFolder') as $sKey => $sConf) {
			$aOut[$sKey] = (string) $oSettings->GetConf($sConf, '');
		}
		// detect: 1, for sending from it: where the sent email goes when none was chosen (as the server or the name says)
		$aOut['sentFolder'] = '__UNUSE__' === $aOut['sent'] ? '' : $aOut['sent'];
		if ('' === $aOut['sent'] && $this->jsonParam('detect', 0)) {
			try {
				$oActions = \RainLoop\Api::Actions();
				if (!$oActions->ImapClient()->IsLoggined()) {
					$oAccount->ImapConnectAndLogin($oActions->Plugins(), $oActions->ImapClient(), $oActions->Config());
				}
				$aNames = array('sent', 'sent items', 'sent messages', 'sent mail', 'inviata', 'inviate', 'posta inviata',
					'elementi inviati', 'messaggi inviati', 'inbox.sent', 'inbox.inviata', 'inbox.posta inviata');
				$sByName = '';
				foreach ($oActions->ImapClient()->FolderList('', '*') as $oFolder) {
					if ('sent' === $oFolder->Role()) {
						$aOut['sentFolder'] = $oFolder->FullName;
						break;
					}
					if (!$sByName && \in_array(\mb_strtolower($oFolder->FullName), $aNames, true)) {
						$sByName = $oFolder->FullName;
					}
				}
				$aOut['sentFolder'] = $aOut['sentFolder'] ?: $sByName;
			} catch (\Throwable $oException) {
				\error_log('Quokka: the Sent folder of ' . $aOut['email'] . ': ' . $oException->getMessage());
			}
		}
		return $this->jsonResponse(__FUNCTION__, $aOut);
	}

	/** Its folders changed: the worker reads them again now, for the column (else at its next round) */
	public function JsonBoxRefresh()
	{
		$oAccount = \RainLoop\Api::Actions()->getAccountFromToken();
		[$iStatus, $aOut] = self::worker('/folders', array('account' => $oAccount->Email()), 30);
		return $this->jsonResponse(__FUNCTION__, array('ok' => 200 === $iStatus));
	}

	// ---------- the column: every mailbox of the person ----------

	/**
	 * → {available, unread: {mailbox: unread in INBOX}, folders: {mailbox: [folders]}}, for the column.
	 * Only the mailboxes of the person signed in (main and added) are ever asked for.
	 */
	public function JsonBoxes()
	{
		$aBoxes = self::mailboxes();
		if (!$aBoxes) {
			return $this->jsonResponse(__FUNCTION__, array('available' => false));
		}
		$aParams = array('accounts' => $aBoxes, 'limit' => 1, 'folders' => true);
		[$iStatus, $aOut] = self::worker('/inbox', $aParams, 10);
		if (200 === $iStatus && !empty($aOut['missing'])) {
			// mailboxes the worker does not read yet (added before Quokka passed them on): pass them on now
			$this->RegisterMailboxes();
			[$iStatus, $aOut] = self::worker('/inbox', $aParams, 10);
		}
		if (200 !== $iStatus) {
			return $this->jsonResponse(__FUNCTION__, array('available' => false));
		}
		return $this->jsonResponse(__FUNCTION__, array(
			'available' => true,
			'unread' => $aOut['unread'] ?? array(),
			'folders' => $aOut['folders'] ?? array()
		));
	}

	// ---------- rules, automatic reply, snooze, scheduled sending (the worker does them) ----------

	/** One of the person's mailboxes as written (the open one when none is named), '' when it is not theirs */
	private function ownMailbox(string $sParam = 'account') : string
	{
		$sAsked = \trim((string) $this->jsonParam($sParam, ''));
		if ('' === $sAsked) {
			return self::mailbox();
		}
		$aBoxes = self::mailboxes();
		$iKey = \array_search(\strtolower($sAsked), \array_map('strtolower', $aBoxes), true);
		return false === $iKey ? '' : $aBoxes[$iKey];
	}

	/** The worker's answer as the page's: its data on 200, {error} otherwise */
	private function workerJson(string $sFunction, string $sPath, array $aData, int $iTimeout = 20, array $aExtra = array())
	{
		if ('' === ($aData['account'] ?? '')) {
			return $this->jsonResponse($sFunction, array('error' => 'not_yours'));
		}
		[$iStatus, $aOut] = self::worker($sPath, $aData, $iTimeout);
		if (404 === $iStatus && 'not_watched' === ($aOut['error'] ?? '')) {
			// signed in before Quokka passed mailboxes on (kept signed in): pass them on, once more
			$this->RegisterMailboxes();
			[$iStatus, $aOut] = self::worker($sPath, $aData, $iTimeout);
		}
		return $this->jsonResponse($sFunction, 200 === $iStatus ? $aOut + $aExtra
			: array('error' => $aOut['error'] ?? 'unavailable') + (isset($aOut['field']) ? array('field' => $aOut['field']) : array()));
	}

	/**
	 * {account[, rules]} → {rules, folders, mailboxes, sieve}: the rules of one of the person's mailboxes (saved when
	 * given). The worker keeps them; on a mail server with Sieve they are also its script (sieve: true), see toSieve.
	 */
	public function JsonRules()
	{
		$aData = array('account' => $this->ownMailbox());
		$aRules = $this->jsonParam('rules', null);
		if (\is_array($aRules)) {
			$aData['rules'] = $aRules;
		}
		return $this->rulesJson(__FUNCTION__, '/rules', $aData, array('account' => $aData['account'], 'mailboxes' => self::mailboxes()));
	}

	/** The worker's answer (workerJson), then the rules and the automatic reply written as Sieve where there is Sieve */
	private function rulesJson(string $sFunction, string $sPath, array $aData, array $aExtra)
	{
		$oSieve = '' === $aData['account'] ? null : $this->sieveAccount($aData['account']);
		$oSieve || '' === $aData['account'] || $aData['sieve'] = 0;      // no Sieve (any more): the worker applies them
		$aResult = $this->workerJson($sFunction, $sPath, $aData, 20, $aExtra);
		if ($oSieve && \is_array($aResult['Result'] ?? null) && !isset($aResult['Result']['error'])) {
			$aResult['Result']['sieve'] = $this->toSieve($oSieve, $aData['account']);
		}
		return $aResult;
	}

	/** The account of one of the person's mailboxes when its domain has Sieve (ManageSieve), else null */
	private function sieveAccount(string $sEmail) : ?\RainLoop\Model\Account
	{
		try {
			$oActions = \RainLoop\Api::Actions();
			$oMain = $oActions->getMainAccountFromToken(false);
			$oAccount = null;
			if ($oMain && 0 === \strcasecmp($oMain->Email(), $sEmail)) {
				$oAccount = $oMain;
			} else if ($oMain) {
				foreach ($oActions->GetAccounts($oMain) as $sKey => $aAccount) {
					if (0 === \strcasecmp((string) $sKey, $sEmail)) {
						$oAccount = \RainLoop\Model\AdditionalAccount::NewInstanceFromTokenArray($oActions, $aAccount);
						break;
					}
				}
			}
			return $oAccount && $oAccount->Domain()->SieveSettings()->enabled ? $oAccount : null;
		} catch (\Throwable $oException) {
			return null;
		}
	}

	/**
	 * The mailbox's rules and automatic reply (as the worker keeps them, cleaned) written as its active Sieve script
	 * (Sieve.php): the server applies them as each email arrives, so before its notification. Then the worker only
	 * keeps them; if writing fails, it goes on applying them itself. True when the script is the server's now.
	 */
	private function toSieve(\RainLoop\Model\Account $oAccount, string $sEmail) : bool
	{
		$bDone = false;
		try {
			[$iRules, $aRules] = self::worker('/rules', array('account' => $sEmail), 20);
			[$iVacation, $aVacation] = self::worker('/vacation', array('account' => $sEmail), 20);
			if (200 === $iRules && 200 === $iVacation) {
				require_once __DIR__ . '/Sieve.php';
				$sScript = \QuokkaSieve::script($sEmail, (array) ($aRules['rules'] ?? array()), (array) ($aVacation['vacation'] ?? array()));
				$oActions = \RainLoop\Api::Actions();
				$oClient = new \MailSo\Sieve\SieveClient();
				$oClient->SetLogger(\RainLoop\Api::Logger());
				if ($oAccount->SieveConnectAndLogin($this->Manager(), $oClient, $oActions->Config())) {
					$aScripts = $oClient->ListScripts();
					if (($aScripts[\QuokkaSieve::NAME] ?? null) === null || $oClient->GetScript(\QuokkaSieve::NAME) !== $sScript) {
						$oClient->PutScript(\QuokkaSieve::NAME, $sScript);
					}
					empty($aScripts[\QuokkaSieve::NAME]) && $oClient->SetActiveScript(\QuokkaSieve::NAME);
					$oClient->Disconnect();
					$bDone = true;
				}
			}
		} catch (\Throwable $oException) {
			\error_log('Quokka: rules of ' . $sEmail . ' not written as Sieve (the worker applies them): ' . $oException->getMessage());
		}
		self::worker('/rules', array('account' => $sEmail, 'sieve' => $bDone ? 1 : 0), 5);
		return $bDone;
	}

	/**
	 * {account[, merge: 0|1, old: 0|1 | moveOld: 1]} → {into, old, old_left, moved, error, started, main}: an added
	 * mailbox kept apart or merged into the main one (the worker moves its emails there, merge.py)
	 */
	public function JsonMerge()
	{
		$sAccount = $this->ownMailbox();
		$sMain = self::mailboxes()[0] ?? '';
		if ('' === $sAccount || 0 === \strcasecmp($sAccount, $sMain)) {
			return $this->jsonResponse(__FUNCTION__, array('error' => 'not_yours'));
		}
		$aData = array('account' => $sAccount);
		$sPath = '/merge';
		$mMerge = $this->jsonParam('merge', null);
		if (null !== $mMerge) {
			$sPath = '/merge-set';
			$aData['into'] = $mMerge ? $sMain : '';
			$aData['old'] = (bool) $this->jsonParam('old', 0);
		} else if ($this->jsonParam('moveOld', 0)) {
			$sPath = '/merge-old';
		}
		return $this->workerJson(__FUNCTION__, $sPath, $aData, 20, array('main' => $sMain));
	}

	/** {account[, vacation {on, start, end, subject, text, name}]} → {vacation, active, sieve} (as JsonRules) */
	public function JsonVacation()
	{
		$aData = array('account' => $this->ownMailbox());
		$aVacation = $this->jsonParam('vacation', null);
		if (\is_array($aVacation)) {
			$aData['vacation'] = $aVacation;
		}
		return $this->rulesJson(__FUNCTION__, '/vacation', $aData, array('account' => $aData['account']));
	}

	/** {account?, folder, uids, until (ISO with its zone), lang} → {ok, folder, count} */
	public function JsonSnooze()
	{
		return $this->workerJson(__FUNCTION__, '/snooze', array(
			'account' => $this->ownMailbox(),
			'folder' => \mb_substr((string) $this->jsonParam('folder', 'INBOX'), 0, 300),
			'uids' => \array_slice(\array_values(\array_filter(\array_map('intval', (array) $this->jsonParam('uids', array())))), 0, 200),
			'until' => (string) $this->jsonParam('until', ''),
			'lang' => (string) $this->jsonParam('lang', 'it')
		), 60);
	}

	/** {account?} → {emails [{message_id, folder, until}]} */
	public function JsonSnoozed()
	{
		return $this->workerJson(__FUNCTION__, '/snoozed', array('account' => $this->ownMailbox()));
	}

	/** {account?, message_id}: back to the inbox now */
	public function JsonUnsnooze()
	{
		return $this->workerJson(__FUNCTION__, '/unsnooze', array('account' => $this->ownMailbox(),
			'message_id' => \mb_substr((string) $this->jsonParam('message_id', ''), 0, 500)), 60);
	}

	/** {lang} → {folder}: where the open mailbox keeps the emails to send later (made when missing) */
	public function JsonScheduleFolder()
	{
		return $this->workerJson(__FUNCTION__, '/schedule-folder', array('account' => self::mailbox(),
			'lang' => (string) $this->jsonParam('lang', 'it')), 30);
	}

	/** {folder, uid, at, from}: send the email saved there at that time, from that mailbox of the person's */
	public function JsonSchedule()
	{
		$sFrom = $this->ownMailbox('from');
		if ('' === $sFrom) {
			return $this->jsonResponse(__FUNCTION__, array('error' => 'not_yours'));
		}
		return $this->workerJson(__FUNCTION__, '/schedule', array('account' => self::mailbox(), 'from' => $sFrom,
			'folder' => \mb_substr((string) $this->jsonParam('folder', ''), 0, 300), 'uid' => (int) $this->jsonParam('uid', 0),
			'at' => (string) $this->jsonParam('at', '')), 30);
	}

	/** {account?} → {emails [{message_id, at, from, failed}]} */
	public function JsonScheduled()
	{
		return $this->workerJson(__FUNCTION__, '/scheduled', array('account' => $this->ownMailbox()));
	}

	/** → {messages [{account, folder, uid, …, due}], failed}: the starred emails of all the person's mailboxes */
	public function JsonTasks()
	{
		[$iStatus, $aOut] = self::worker('/tasks', array('accounts' => self::mailboxes()), 90);
		return $this->jsonResponse(__FUNCTION__, 200 === $iStatus
			? array('messages' => $aOut['messages'] ?? array(), 'failed' => $aOut['failed'] ?? array())
			: array('error' => $aOut['error'] ?? 'unavailable'));
	}

	/** {account?, folder, uid, due (YYYY-MM-DD or ''), subject}: starred, with that due date */
	public function JsonTaskSet()
	{
		return $this->workerJson(__FUNCTION__, '/task', array('account' => $this->ownMailbox(),
			'folder' => \mb_substr((string) $this->jsonParam('folder', 'INBOX'), 0, 300), 'uid' => (int) $this->jsonParam('uid', 0),
			'due' => (string) $this->jsonParam('due', ''), 'subject' => \mb_substr((string) $this->jsonParam('subject', ''), 0, 300)), 30);
	}

	/** {account?, folder, uid}: done */
	public function JsonTaskDone()
	{
		return $this->workerJson(__FUNCTION__, '/task-done', array('account' => $this->ownMailbox(),
			'folder' => \mb_substr((string) $this->jsonParam('folder', 'INBOX'), 0, 300), 'uid' => (int) $this->jsonParam('uid', 0)), 30);
	}

	/** → {due: how many are due today or before, dues {message_id: day}} */
	public function JsonTaskDue()
	{
		[$iStatus, $aOut] = self::worker('/task-due', array('accounts' => self::mailboxes()), 10);
		return $this->jsonResponse(__FUNCTION__, 200 === $iStatus ? $aOut : array('error' => 'unavailable'));
	}

	public function JsonPushTest()
	{
		[$iStatus, $aOut] = self::worker('/test', array('account' => self::mailbox(), 'endpoint' => (string) $this->jsonParam('endpoint', '')));
		return $this->jsonResponse(__FUNCTION__, 200 === $iStatus ? $aOut : array('error' => $aOut['error'] ?? 'unavailable'));
	}
}
