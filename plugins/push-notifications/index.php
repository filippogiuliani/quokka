<?php
/**
 * Notifications of new emails on the person's devices (Web Push), also with the webmail closed, sent the moment Dovecot
 * delivers them: Dovecot's push_notification plugin (OX driver) posts each new email of INBOX here, the plugin sends a
 * Web Push to the devices that asked for it (Settings → Notifications). No polling, no extra service.
 *
 *   - Web Push as RFC 8030/8291/8292: the payload encrypted for each device (aes128gcm), the server signed with its own
 *     VAPID key (made at the first use, kept in the data folder). PHP's openssl and hash only: nothing to install.
 *   - Dovecot sends only for the users who registered (IMAP METADATA /private/vendor/vendor.dovecot/http-notify):
 *     the plugin registers the mailbox when someone turns notifications on, and takes it back when the last device of
 *     that mailbox turns them off.
 *   - Dovecot's request carries Basic auth (user "dovecot", the plugin's secret): anything else is refused.
 *   - The service worker is served by the plugin (?PushNotificationsWorker): at the root of the webmail, so it covers
 *     every page.
 *
 * Dovecot 2.4 (where it delivers: LMTP):
 *   mail_attribute { dict file { path = %{home}/dovecot-attributes } }
 *   imap_metadata = yes
 *   protocol lmtp { mail_plugins { notify = yes  push_notification = yes } }
 *   push_notification ox { ox_url = https://dovecot:SECRET@mail.example.com/index.php?PushNotificationsNotify }
 *
 * Other services (a reminder) send their own message the same way, with the same secret: {user, event: "notify",
 * title, body, url, tag, icon}, url and icon relative to the webmail.
 *
 * Hooks it runs (for other plugins; nothing needs them):
 *   push-notifications.settings (array &$aSettings)                     fill the settings (e.g. from the environment)
 *   push-notifications.payload  (array &$aPayload, string $sEmail, array $aEvent)   change a notification before it goes
 *                               ({title, body, tag, url, icon}; $aEvent as Dovecot sent it)
 */
class PushNotificationsPlugin extends \RainLoop\Plugins\AbstractPlugin
{
	const
		NAME     = 'Push notifications',
		AUTHOR   = 'Filippo Giuliani',
		VERSION  = '1.0',
		RELEASE  = '2026-12-05',
		REQUIRED = '2.38.0',
		CATEGORY = 'General',
		LICENSE  = 'MIT',
		DESCRIPTION = 'Notifications of new emails on your devices (Web Push), sent the moment Dovecot delivers them.';

	const METADATA_KEY = '/private/vendor/vendor.dovecot/http-notify';
	const TTL = 86400;                      // a device offline longer than a day misses it (the email is still there)

	private static ?array $aSettings = null;

	public function Init() : void
	{
		$this->UseLangs(true);
		$this->addJs('js/PushNotifications.js');
		$this->addTemplate('templates/PushNotificationsSettingsTab.html');
		$this->addHook('filter.app-data', 'FilterAppData');
		$this->addPartHook('PushNotificationsNotify', 'Notify');
		$this->addPartHook('PushNotificationsWorker', 'Worker');
		$this->addJsonHook('PushNotificationsStatus', 'JsonStatus');
		$this->addJsonHook('PushNotificationsSubscribe', 'JsonSubscribe');
		$this->addJsonHook('PushNotificationsUnsubscribe', 'JsonUnsubscribe');
	}

	protected function configMapping() : array
	{
		$P = fn($n) => \RainLoop\Plugins\Property::NewInstance($n);
		$T = \RainLoop\Enumerations\PluginPropertyType::class;
		return array(
			$P('secret')->SetLabel('Dovecot\'s password')->SetType($T::PASSWORD)
				->SetDescription('At least 24 random characters (openssl rand -hex 24), the same as in Dovecot\'s ox_url: https://dovecot:<this>@<webmail>/index.php?PushNotificationsNotify. Better: leave empty and set the environment variable PUSH_NOTIFICATIONS_SECRET.'),
			$P('subject')->SetLabel('Contact for the push services')->SetType($T::STRING)->SetPlaceholder('mailto:admin@example.com')
				->SetDescription('Sent to the browsers\' push services with each notification (VAPID), so they can reach whoever runs the server')
		);
	}

	private function settings() : array
	{
		if (null === self::$aSettings) {
			$oConfig = $this->Config();
			$aSettings = array(
				'secret' => \trim((string) \getenv('PUSH_NOTIFICATIONS_SECRET')) ?: \trim((string) $oConfig->Get('plugin', 'secret', '')),
				'subject' => \trim((string) $oConfig->Get('plugin', 'subject', '')) ?: 'mailto:postmaster@localhost'
			);
			$this->Manager()->RunHook('push-notifications.settings', array(&$aSettings));
			self::$aSettings = $aSettings;
		}
		return self::$aSettings;
	}

	private function configured() : bool
	{
		return 24 <= \strlen($this->settings()['secret']);
	}

	public function FilterAppData($bAdmin, &$aResult) : void
	{
		if (!$bAdmin && \is_array($aResult)) {
			$aResult['PushNotifications'] = $this->configured();
		}
	}

	// ---------- storage: the server's VAPID key, the devices of each mailbox ----------

	private static function dir() : string
	{
		$sDir = APP_PRIVATE_DATA . 'push-notifications/';
		\is_dir($sDir) || \mkdir($sDir, 0700, true);
		return $sDir;
	}

	private static function file(string $sEmail) : string
	{
		return self::dir() . \hash('sha256', 'push|' . \strtolower(\trim($sEmail))) . '.json';
	}

	private static function devicesOf(string $sEmail) : array
	{
		$aList = \is_readable(self::file($sEmail)) ? \json_decode((string) \file_get_contents(self::file($sEmail)), true) : null;
		return \is_array($aList) ? $aList : array();
	}

	private static function writeDevices(string $sEmail, array $aList) : void
	{
		$sFile = self::file($sEmail);
		if (!$aList) {
			\is_file($sFile) && \unlink($sFile);
			return;
		}
		\file_put_contents($sFile . '.tmp', \json_encode(\array_values($aList)), LOCK_EX);
		\chmod($sFile . '.tmp', 0600);
		\rename($sFile . '.tmp', $sFile);
	}

	/** The server's VAPID key (P-256), made once */
	private static function vapid()
	{
		$sFile = self::dir() . 'vapid.pem';
		if (!\is_readable($sFile)) {
			$oKey = \openssl_pkey_new(array('private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1'));
			\openssl_pkey_export($oKey, $sPem);
			\file_put_contents($sFile . '.tmp', $sPem, LOCK_EX);
			\chmod($sFile . '.tmp', 0600);
			\rename($sFile . '.tmp', $sFile);
		}
		return \openssl_pkey_get_private((string) \file_get_contents($sFile));
	}

	// ---------- Web Push (RFC 8291 aes128gcm, RFC 8292 VAPID) ----------

	private static function b64url(string $s) : string
	{
		return \rtrim(\strtr(\base64_encode($s), '+/', '-_'), '=');
	}

	private static function unb64url(string $s) : string
	{
		return (string) \base64_decode(\strtr($s, '-_', '+/') . \str_repeat('=', (4 - \strlen($s) % 4) % 4));
	}

	/** An EC key's public point, uncompressed (65 bytes) */
	private static function point($oKey) : string
	{
		$a = \openssl_pkey_get_details($oKey)['ec'];
		return "\x04" . \str_pad($a['x'], 32, "\0", STR_PAD_LEFT) . \str_pad($a['y'], 32, "\0", STR_PAD_LEFT);
	}

	/** A raw P-256 public point as a key openssl takes */
	private static function publicKey(string $sPoint)
	{
		$sDer = \hex2bin('3059301306072a8648ce3d020106082a8648ce3d030107034200') . $sPoint;
		return \openssl_pkey_get_public("-----BEGIN PUBLIC KEY-----\n" . \chunk_split(\base64_encode($sDer), 64, "\n") . "-----END PUBLIC KEY-----\n");
	}

	/** The payload as only that device can read it */
	private static function encrypt(string $sPlain, string $sUaPublic, string $sAuth) : ?string
	{
		$oUa = self::publicKey($sUaPublic);
		$oMine = \openssl_pkey_new(array('private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1'));
		if (!$oUa || !$oMine) {
			return null;
		}
		$sAsPublic = self::point($oMine);
		$sShared = \openssl_pkey_derive($oUa, $oMine);
		if (false === $sShared) {
			return null;
		}
		$sIkm = \hash_hkdf('sha256', $sShared, 32, "WebPush: info\0" . $sUaPublic . $sAsPublic, $sAuth);
		$sSalt = \random_bytes(16);
		$sCek = \hash_hkdf('sha256', $sIkm, 16, "Content-Encoding: aes128gcm\0", $sSalt);
		$sNonce = \hash_hkdf('sha256', $sIkm, 12, "Content-Encoding: nonce\0", $sSalt);
		$sTag = '';
		$sCipher = \openssl_encrypt($sPlain . "\x02", 'aes-128-gcm', $sCek, OPENSSL_RAW_DATA, $sNonce, $sTag, '', 16);
		return false === $sCipher ? null : $sSalt . \pack('N', 4096) . \chr(65) . $sAsPublic . $sCipher . $sTag;
	}

	/** "vapid t=<JWT>, k=<public key>" for one push service */
	private function vapidHeader(string $sEndpoint) : string
	{
		$oKey = self::vapid();
		$aUrl = \parse_url($sEndpoint);
		$sData = self::b64url('{"typ":"JWT","alg":"ES256"}') . '.' . self::b64url(\json_encode(array(
			'aud' => $aUrl['scheme'] . '://' . $aUrl['host'] . (isset($aUrl['port']) ? ':' . $aUrl['port'] : ''),
			'exp' => \time() + 12 * 3600,
			'sub' => $this->settings()['subject']
		), JSON_UNESCAPED_SLASHES));
		\openssl_sign($sData, $sDer, $oKey, OPENSSL_ALGO_SHA256);
		// DER (SEQUENCE of two INTEGERs) to the raw r||s JWS wants
		$iOffset = 3 + (\ord($sDer[1]) & 0x80 ? 1 : 0);
		$iLen = \ord($sDer[$iOffset]);
		$sR = \substr($sDer, $iOffset + 1, $iLen);
		$sS = \substr($sDer, $iOffset + 1 + $iLen + 2, \ord($sDer[$iOffset + 1 + $iLen + 1]));
		$sSig = \str_pad(\ltrim($sR, "\0"), 32, "\0", STR_PAD_LEFT) . \str_pad(\ltrim($sS, "\0"), 32, "\0", STR_PAD_LEFT);
		return 'vapid t=' . $sData . '.' . self::b64url($sSig) . ', k=' . self::b64url(self::point($oKey));
	}

	/** HTTP status of the push service (0: not reached); $sError why it failed */
	private function send(array $aDevice, array $aPayload, ?string &$sError = null) : int
	{
		$sBody = self::encrypt(\json_encode($aPayload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
			self::unb64url($aDevice['p256dh']), self::unb64url($aDevice['auth']));
		if (null === $sBody) {
			$sError = 'encryption failed';
			return 0;
		}
		try {
			$oRequest = \SnappyMail\HTTP\Request::factory();
			$oRequest->timeout = 10;
			$oResponse = $oRequest->doRequest('POST', $aDevice['endpoint'], $sBody, array(
				'Content-Type: application/octet-stream', 'Content-Encoding: aes128gcm', 'TTL: ' . self::TTL,
				'Urgency: high', 'Authorization: ' . $this->vapidHeader($aDevice['endpoint'])));
		} catch (\Throwable $oException) {
			$sError = $oException->getMessage();
			return 0;
		}
		$iStatus = $oResponse ? (int) $oResponse->status : 0;
		300 <= $iStatus && $sError = $iStatus . ' ' . \substr((string) $oResponse->body, 0, 200);
		return $iStatus;
	}

	// ---------- Dovecot: a new email ----------

	/** PUT (or POST) index.php?PushNotificationsNotify (Dovecot, OX driver): one new email of one user.
	 * Dovecot sends a PUT, which a web server refuses on "/" (405): so the URL names index.php */
	public function Notify() : bool
	{
		\header('Content-Type: text/plain');
		$sUser = (string) ($_SERVER['PHP_AUTH_USER'] ?? '');
		$sPass = (string) ($_SERVER['PHP_AUTH_PW'] ?? '');
		if (!$sUser && \preg_match('/^Basic\s+(.+)$/i', (string) ($_SERVER['HTTP_AUTHORIZATION'] ?? ''), $m)) {
			[$sUser, $sPass] = \array_pad(\explode(':', (string) \base64_decode($m[1]), 2), 2, '');
		}
		if (!$this->configured() || !\in_array($_SERVER['REQUEST_METHOD'] ?? '', array('PUT', 'POST'), true)
			|| !\hash_equals('dovecot', $sUser) || !\hash_equals($this->settings()['secret'], $sPass)) {
			\http_response_code(401);
			echo 'no';
			return true;
		}
		$aEvent = \json_decode((string) \file_get_contents('php://input'), true);
		$sEmail = \is_array($aEvent) ? \trim((string) ($aEvent['user'] ?? '')) : '';
		$aDevices = $sEmail ? self::devicesOf($sEmail) : array();
		$sKind = \strtolower((string) ($aEvent['event'] ?? ''));
		// "notify": another service's message (a reminder). Dovecot's "unseen" is the mailbox's count, not this email's
		// state: an email a Sieve rule marks as read but leaves in INBOX still notifies
		if ($aDevices && ('messagenew' === $sKind || 'notify' === $sKind)) {
			$aKept = array();
			foreach ($aDevices as $aDevice) {
				$iStatus = $this->send($aDevice, 'notify' === $sKind
					? $this->message($sEmail, $aEvent, $aDevice) : $this->payload($sEmail, $aEvent, $aDevice));
				// 404/410: the browser dropped the subscription
				404 === $iStatus || 410 === $iStatus || $aKept[] = $aDevice;
			}
			\count($aKept) !== \count($aDevices) && self::writeDevices($sEmail, $aKept);
		}
		echo 'ok';
		return true;
	}

	private function payload(string $sEmail, array $aEvent, array $aDevice) : array
	{
		try {
			$oFrom = \MailSo\Mime\Email::Parse(\MailSo\Base\Utils::DecodeHeaderValue((string) ($aEvent['from'] ?? '')));
		} catch (\Throwable $oException) {
			$oFrom = null;
		}
		$sSubject = \trim(\MailSo\Base\Utils::DecodeHeaderValue((string) ($aEvent['subject'] ?? '')));
		$iUid = (int) ($aEvent['imap-uid'] ?? 0);
		$aPayload = array(
			'title' => $oFrom ? ($oFrom->GetDisplayName() ?: $oFrom->GetEmail()) : $this->lang($aDevice, 'NEW_EMAIL'),
			'body' => '' !== $sSubject ? $sSubject : $this->lang($aDevice, 'NO_SUBJECT'),
			'tag' => 'mail:' . \strtolower($sEmail) . ':' . $iUid,
			'url' => $aDevice['url'] . '#/mailbox/' . \rawurlencode((string) ($aEvent['folder'] ?? 'INBOX')) . ($iUid ? '/m' . $iUid : '')
		);
		$this->Manager()->RunHook('push-notifications.payload', array(&$aPayload, $sEmail, $aEvent));
		return $aPayload;
	}

	/**
	 * Another service's message for this person's devices (same secret as Dovecot's): {user, event: "notify", title,
	 * body, url, tag, icon}; url and icon relative to the webmail ("?x=1#/mailbox/INBOX"), as each device opened it.
	 */
	private function message(string $sEmail, array $aEvent, array $aDevice) : array
	{
		$sBase = (string) \preg_replace('/[?#].*$/s', '', (string) $aDevice['url']);
		$fRelative = function (string $sKey) use ($aEvent, $sBase) : string {
			$sPath = \ltrim(\trim((string) ($aEvent[$sKey] ?? '')), '/');
			return \preg_match('#^[a-z][a-z0-9+.-]*:|^//#i', $sPath) ? $sBase : $sBase . $sPath;   // never elsewhere
		};
		$aPayload = array(
			'title' => \mb_substr(\trim((string) ($aEvent['title'] ?? '')), 0, 200) ?: $this->lang($aDevice, 'NEW_EMAIL'),
			'body' => \mb_substr(\trim((string) ($aEvent['body'] ?? '')), 0, 500),
			'tag' => \mb_substr(\trim((string) ($aEvent['tag'] ?? '')), 0, 100) ?: 'notify',
			'url' => $fRelative('url')
		);
		empty($aEvent['icon']) || $aPayload['icon'] = $fRelative('icon');
		$this->Manager()->RunHook('push-notifications.payload', array(&$aPayload, $sEmail, $aEvent));
		return $aPayload;
	}

	private function lang(array $aDevice, string $sKey) : string
	{
		$sLang = \preg_replace('/[^a-z]/', '', \strtolower(\substr((string) ($aDevice['lang'] ?? 'en'), 0, 2))) ?: 'en';
		foreach (array($sLang, 'en') as $sTry) {
			$aStrings = \is_readable(__DIR__ . "/langs/{$sTry}.json") ? \json_decode((string) \file_get_contents(__DIR__ . "/langs/{$sTry}.json"), true) : null;
			if (isset($aStrings['PUSH_NOTIFICATIONS'][$sKey])) {
				return $aStrings['PUSH_NOTIFICATIONS'][$sKey];
			}
		}
		return $sKey;
	}

	// ---------- the service worker ----------

	/** GET ?PushNotificationsWorker: at the root of the webmail, so its scope covers every page */
	public function Worker() : bool
	{
		\header('Content-Type: text/javascript; charset=utf-8');
		\header('Cache-Control: no-cache');
		\readfile(__DIR__ . '/js/serviceworker.js');
		return true;
	}

	// ---------- the person's devices (Settings → Notifications) ----------

	/** The open mailbox, registered at (or taken back from) Dovecot for its notifications */
	private function register(bool $bOn) : bool
	{
		$oActions = \RainLoop\Api::Actions();
		$oAccount = $oActions->getAccountFromToken();
		$oImap = $oActions->ImapClient();
		try {
			if (!$oImap->IsLoggined()) {
				$oAccount->ImapConnectAndLogin($oActions->Plugins(), $oImap, $oActions->Config());
			}
			if (!$oImap->hasCapability('METADATA')) {
				return false;
			}
			$oImap->FolderSetMetadata('', array(self::METADATA_KEY => $bOn ? 'user=' . $oAccount->Email() : null));
			return true;
		} catch (\Throwable $oException) {
			\SnappyMail\Log::warning('PushNotifications', 'METADATA of ' . $oAccount->Email() . ': ' . $oException->getMessage());
			return false;
		}
	}

	/** {endpoint} → {available, key, subscribed, mailbox} */
	public function JsonStatus()
	{
		$oAccount = \RainLoop\Api::Actions()->getAccountFromToken();
		$sEndpoint = (string) $this->jsonParam('endpoint', '');
		$bOn = false;
		foreach (self::devicesOf($oAccount->Email()) as $aDevice) {
			$bOn = $bOn || ($sEndpoint && $aDevice['endpoint'] === $sEndpoint);
		}
		return $this->jsonResponse(__FUNCTION__, array(
			'available' => $this->configured(),
			'key' => $this->configured() ? self::b64url(self::point(self::vapid())) : '',
			'subscribed' => $bOn,
			'mailbox' => $oAccount->Email()
		));
	}

	/** {subscription {endpoint, keys {p256dh, auth}}, url, lang} → {ok, test_sent, test_error} */
	public function JsonSubscribe()
	{
		$oAccount = \RainLoop\Api::Actions()->getAccountFromToken();
		$aSub = $this->jsonParam('subscription', array());
		$sEndpoint = (string) ($aSub['endpoint'] ?? '');
		$sUrl = (string) $this->jsonParam('url', '');
		if (!$this->configured() || !\str_starts_with($sEndpoint, 'https://') || empty($aSub['keys']['p256dh'])
			|| empty($aSub['keys']['auth']) || !\preg_match('#^https?://#', $sUrl)) {
			return $this->jsonResponse(__FUNCTION__, array('error' => 'invalid'));
		}
		if (!$this->register(true)) {
			return $this->jsonResponse(__FUNCTION__, array('error' => 'no_metadata'));
		}
		$aDevice = array('endpoint' => $sEndpoint, 'p256dh' => (string) $aSub['keys']['p256dh'], 'auth' => (string) $aSub['keys']['auth'],
			'url' => \preg_replace('/[?#].*$/', '', $sUrl), 'lang' => \substr((string) $this->jsonParam('lang', 'en'), 0, 10), 'at' => \time());
		$aList = \array_filter(self::devicesOf($oAccount->Email()), fn($a) => $a['endpoint'] !== $sEndpoint);
		$aList[] = $aDevice;
		self::writeDevices($oAccount->Email(), $aList);
		// one at once: proof it works on this device
		$sError = '';
		$iStatus = $this->send($aDevice, array('title' => $this->lang($aDevice, 'TEST_TITLE'),
			'body' => $this->lang($aDevice, 'TEST_BODY'), 'tag' => 'test', 'url' => $aDevice['url']), $sError);
		return $this->jsonResponse(__FUNCTION__, array('ok' => true, 'test_sent' => 200 <= $iStatus && 300 > $iStatus,
			'test_error' => (string) $sError));
	}

	/** {endpoint}: this device no longer, for the open mailbox (Dovecot stops when no device is left) */
	public function JsonUnsubscribe()
	{
		$oAccount = \RainLoop\Api::Actions()->getAccountFromToken();
		$sEndpoint = (string) $this->jsonParam('endpoint', '');
		$aList = \array_filter(self::devicesOf($oAccount->Email()), fn($a) => $a['endpoint'] !== $sEndpoint);
		self::writeDevices($oAccount->Email(), $aList);
		$aList || $this->register(false);
		return $this->jsonResponse(__FUNCTION__, array('ok' => true));
	}
}
