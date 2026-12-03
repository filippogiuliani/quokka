<?php
/**
 * Quokka – sign in with Pocket ID (OpenID Connect), next to the usual sign-in with address and password.
 *
 * The mail server only takes a password, so the first time someone comes from Pocket ID on a device they give their
 * mailbox's address and password once: Quokka checks them on the mail server and keeps them encrypted for THAT
 * device (XChaCha20-Poly1305, bound to the Pocket ID identity and the device). The key needs two halves: one derived
 * from QUOKKA_SECRET (the server's environment, not the data volume), one that only the device has, in a cookie
 * (random, 32 bytes, HttpOnly). The server alone, a backup or a stolen disk open nothing; a stolen cookie alone neither.
 * From then on Pocket ID is enough on that device: the plugin hands the credentials to SnappyMail's own one-time SSO
 * hash (10 seconds, one use). Settings → Sign-in lists the devices and forgets one.
 *
 * Settings (environment)
 *   QUOKKA_OIDC_ISSUER         e.g. https://id.example.it (Pocket ID)
 *   QUOKKA_OIDC_CLIENT_ID / QUOKKA_OIDC_CLIENT_SECRET
 *   QUOKKA_PUBLIC_URL          Quokka's address as people open it, e.g. https://mail.example.it
 *                             (Pocket ID's callback: <QUOKKA_PUBLIC_URL>/?QuokkaSsoCallback)
 *   QUOKKA_SECRET              at least 32 random characters (openssl rand -hex 32); changing it forgets every link
 *
 * Who signed in with Pocket ID is also what opens the family apps (Kooka, Pelican) through Wombat: see Hub.php.
 */
require_once __DIR__ . '/Hub.php';

class QuokkaSsoPlugin extends \RainLoop\Plugins\AbstractPlugin
{
	const
		NAME     = 'Quokka Pocket ID',
		AUTHOR   = 'Quokka',
		VERSION  = '2.0',
		RELEASE  = '2026-12-03',
		REQUIRED = '2.36.0',
		CATEGORY = 'Login',
		LICENSE  = 'AGPL-3.0',
		DESCRIPTION = 'Sign in with Pocket ID (OpenID Connect); mailbox credentials kept encrypted on the server.';

	const STATE_TTL = 600;
	const DEVICE_COOKIE = 'quokka_device';
	const DEVICE_DAYS = 400;         // the longest browsers keep a cookie; each sign-in starts it again
	const ASK_TTL = 300;             // a new device's request to the linked ones: 5 minutes
	const LINK_TRIES = 5;            // wrong passwords or codes on one link page: then Pocket ID again
	const LINK_DELAY = 3;            // seconds an answer to a wrong one waits (as the usual sign-in)

	public function Init() : void
	{
		$this->UseLangs(true);      // langs/*.json: QUOKKA_SSO/… for the page and for the server's own pages
		$this->addJs('js/QuokkaSso.js');
		$this->addTemplate('templates/QuokkaSsoSettingsTab.html');
		$this->addHook('filter.app-data', 'FilterAppData');
		$this->addHook('filter.http-paths', 'HttpPaths');
		$this->addPartHook('QuokkaSso', 'Start');
		$this->addPartHook('QuokkaSsoCallback', 'Callback');
		$this->addPartHook('QuokkaSsoLink', 'Link');
		$this->addPartHook('QuokkaSsoAsk', 'Ask');
		$this->addPartHook('QuokkaSsoWait', 'Wait');
		$this->addJsonHook('QuokkaSsoApprove', 'JsonApprove');
		$this->addJsonHook('QuokkaSsoStatus', 'JsonStatus');
		$this->addJsonHook('QuokkaSsoUnlink', 'JsonUnlink');
		$this->addJsonHook('QuokkaSsoForgetDevice', 'JsonForgetDevice');
		$this->addHook('quokka.main-account', 'MainAccountChanged');
		$this->addHook('json.before-Logout', 'Logout');
	}

	/**
	 * Before SnappyMail's Sec-Fetch check, as its login-gmail and login-o365 plugins do:
	 * - providers that rebuild the return address write "?QuokkaSsoCallback&code=…" as "?QuokkaSsoCallback=&code=…"
	 *   (Pocket ID does): the same name without the empty "=";
	 * - Pocket ID's way in (?QuokkaSso, which only sends people to Pocket ID: a link from its dashboard or from another
	 *   app) and way back (?QuokkaSsoCallback, with its own checks: the state cookie and PKCE) are page loads another
	 *   site starts: only those, and only as page loads, are let through. Everything after them starts from Quokka.
	 */
	public function HttpPaths(array &$aPaths) : void
	{
		if (empty($aPaths[0])) {
			return;
		}
		$sName = \rtrim($aPaths[0], '=');
		if (\in_array(\strtolower($sName), array('quokkasso', 'quokkassocallback'), true)) {
			$aPaths[0] = $sName;
			$oConfig = \RainLoop\Api::Config();
			$oConfig->Set('security', 'secfetch_allow',
				\trim($oConfig->Get('security', 'secfetch_allow', '') . ';mode=navigate,dest=document', ';'));
		}
	}

	/** Signed out: this browser no longer stands for the Pocket ID identity (the family apps go off) */
	public function Logout() : void
	{
		\QuokkaHub::forget();
	}

	// ---------- settings ----------

	private static function env(string $sName) : string
	{
		return \trim((string) \getenv($sName));
	}

	private static function configured() : bool
	{
		return self::env('QUOKKA_OIDC_ISSUER') && self::env('QUOKKA_OIDC_CLIENT_ID') && self::env('QUOKKA_OIDC_CLIENT_SECRET')
			&& self::env('QUOKKA_PUBLIC_URL') && 32 <= \strlen(self::env('QUOKKA_SECRET'));
	}

	private static function publicUrl() : string
	{
		return \rtrim(self::env('QUOKKA_PUBLIC_URL'), '/') . '/';
	}

	public function FilterAppData($bAdmin, &$aResult) : void
	{
		if (!$bAdmin && \is_array($aResult)) {
			$aResult['QuokkaSso'] = self::configured();
		}
	}

	// ---------- the encrypted links: one file per Pocket ID identity ----------

	private static function dir() : string
	{
		$sDir = APP_PRIVATE_DATA . 'quokka-sso/';
		\is_dir($sDir) || \mkdir($sDir, 0700, true);
		return $sDir;
	}

	private static function file(string $sSub) : string
	{
		return self::dir() . \hash('sha256', 'quokka-sso|' . $sSub) . '.json';
	}

	private static function key() : string
	{
		return \hash_hkdf('sha256', self::env('QUOKKA_SECRET'), SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_KEYBYTES, 'quokka-sso-v1');
	}

	// ---------- the devices: each one its own key (a cookie) and its own encrypted copy ----------

	/** This browser's device key from its cookie: ['id' => …, 'key' => 32 bytes], or null */
	private static function device() : ?array
	{
		$sCookie = (string) ($_COOKIE[self::DEVICE_COOKIE] ?? '');
		if (!\preg_match('/^([A-Za-z0-9_-]{22})\.([A-Za-z0-9_-]{43})$/D', $sCookie, $m)) {
			return null;
		}
		$sKey = \base64_decode(\strtr($m[2], '-_', '+/') . '=');
		return 32 === \strlen($sKey) ? array('id' => $m[1], 'key' => $sKey) : null;
	}

	/** A new device key, given to this browser */
	private static function newDevice() : array
	{
		$aDevice = array('id' => self::b64url(\random_bytes(16)), 'key' => \random_bytes(32));
		self::giveDevice($aDevice);
		return $aDevice;
	}

	/** The cookie (again: each sign-in starts its 400 days again) */
	private static function giveDevice(array $aDevice) : void
	{
		\setcookie(self::DEVICE_COOKIE, $aDevice['id'] . '.' . self::b64url($aDevice['key']), array(
			'expires' => \time() + self::DEVICE_DAYS * 86400, 'path' => '/', 'httponly' => true, 'samesite' => 'Lax',
			'secure' => \str_starts_with(self::publicUrl(), 'https:')));
	}

	/** The key of one device's copy: its cookie AND the server's secret (either alone opens nothing) */
	private static function deviceKey(array $aDevice) : string
	{
		return \hash_hkdf('sha256', $aDevice['key'], SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_KEYBYTES,
			'quokka-sso-device-v2|' . $aDevice['id'], self::key());
	}

	/** "Chrome · Android", "Safari · iPhone"…: to tell the devices apart in the settings */
	private static function deviceName() : string
	{
		$sUa = (string) ($_SERVER['HTTP_USER_AGENT'] ?? '');
		$sOs = \preg_match('/iPhone/', $sUa) ? 'iPhone' : (\preg_match('/iPad/', $sUa) ? 'iPad' : (\preg_match('/Android/', $sUa) ? 'Android'
			: (\preg_match('/Windows/', $sUa) ? 'Windows' : (\preg_match('/Mac OS X|Macintosh/', $sUa) ? 'Mac' : (\preg_match('/Linux/', $sUa) ? 'Linux' : '')))));
		$sBrowser = \preg_match('/Edg\//', $sUa) ? 'Edge' : (\preg_match('/Firefox\//', $sUa) ? 'Firefox'
			: (\preg_match('/Chrome\//', $sUa) ? 'Chrome' : (\preg_match('/Safari\//', $sUa) ? 'Safari' : '')));
		return \trim($sBrowser . ($sBrowser && $sOs ? ' · ' : '') . $sOs) ?: '?';
	}

	private static function readStored(string $sSub) : ?array
	{
		$aStored = \is_readable(self::file($sSub)) ? \json_decode((string) \file_get_contents(self::file($sSub)), true) : null;
		return \is_array($aStored) ? $aStored : null;
	}

	private static function writeStored(string $sSub, array $aStored) : bool
	{
		$sFile = self::file($sSub);
		if (empty($aStored['devices'])) {
			return !\is_file($sFile) || \unlink($sFile);
		}
		$bOk = false !== \file_put_contents($sFile . '.tmp', \json_encode($aStored), LOCK_EX);
		return $bOk && \chmod($sFile . '.tmp', 0600) && \rename($sFile . '.tmp', $sFile);
	}

	/** The link of this identity with one more device (or this device again), for this mailbox */
	private static function save(string $sSub, string $sEmail, string $sPassword, array $aDevice) : bool
	{
		$aStored = self::readStored($sSub);
		// another mailbox than the one the other devices open: a new link, the other devices go
		if (!$aStored || 2 !== ($aStored['v'] ?? 0) || !\hash_equals((string) ($aStored['owner'] ?? ''), self::owner($sEmail))) {
			// the identity itself, sealed with the server's key: to move the link when another account becomes the main one
			$sSubNonce = \random_bytes(SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES);
			$sSubCipher = \sodium_crypto_aead_xchacha20poly1305_ietf_encrypt($sSub, 'quokka-sso-sub', $sSubNonce, self::key());
			$aStored = array('v' => 2, 'sub' => \base64_encode($sSubNonce . $sSubCipher),
				// to find (and forget) the links of a mailbox from its settings, without opening any
				'owner' => self::owner($sEmail), 'devices' => array());
		}
		$aStored['email'] = $sEmail;       // the address (not a secret): to ask its devices for a new one
		$sNonce = \random_bytes(SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES);
		$sPlain = \json_encode(array('email' => $sEmail, 'password' => $sPassword));
		$sCipher = \sodium_crypto_aead_xchacha20poly1305_ietf_encrypt($sPlain, 'quokka-sso|' . $sSub . '|' . $aDevice['id'],
			$sNonce, self::deviceKey($aDevice));
		\sodium_memzero($sPlain);
		$aOld = $aStored['devices'][$aDevice['id']] ?? array();
		$aStored['devices'][$aDevice['id']] = array('nonce' => \base64_encode($sNonce), 'data' => \base64_encode($sCipher),
			'name' => self::deviceName(), 'at' => $aOld['at'] ?? \time(), 'last' => \time());
		$aStored['at'] = \time();
		return self::writeStored($sSub, $aStored);
	}

	/** What this device's copy opens: ['email' => …, 'password' => …], or null */
	private static function openDevice(string $sSub, array $aStored, ?array $aDevice) : ?array
	{
		$aEntry = $aDevice ? ($aStored['devices'][$aDevice['id']] ?? null) : null;
		if (!$aEntry) {
			return null;
		}
		$sPlain = \sodium_crypto_aead_xchacha20poly1305_ietf_decrypt(\base64_decode((string) $aEntry['data']),
			'quokka-sso|' . $sSub . '|' . $aDevice['id'], \base64_decode((string) $aEntry['nonce']), self::deviceKey($aDevice));
		$aData = false === $sPlain ? null : \json_decode($sPlain, true);
		return \is_array($aData) && !empty($aData['email']) && isset($aData['password']) ? $aData : null;
	}

	private static function owner(string $sEmail) : string
	{
		return \hash('sha256', 'owner|' . \strtolower(\trim($sEmail)));
	}

	/** The files of the links that open this mailbox */
	private static function linksOf(string $sEmail) : array
	{
		$aFiles = array();
		foreach (\glob(self::dir() . '*.json') ?: array() as $sFile) {
			$aStored = \json_decode((string) \file_get_contents($sFile), true);
			if (\is_array($aStored) && isset($aStored['owner']) && \hash_equals($aStored['owner'], self::owner($sEmail))) {
				$aFiles[] = $sFile;
			}
		}
		return $aFiles;
	}

	/** A link made before the devices (v1, the server's key alone): ['email' => …, 'password' => …] or null */
	private static function loadLegacy(string $sSub) : ?array
	{
		$aStored = self::readStored($sSub);
		if (!\is_array($aStored) || 1 !== ($aStored['v'] ?? 0)) {
			return null;
		}
		$sPlain = \sodium_crypto_aead_xchacha20poly1305_ietf_decrypt(\base64_decode($aStored['data']),
			'quokka-sso|' . $sSub, \base64_decode($aStored['nonce']), self::key());
		$aData = false === $sPlain ? null : \json_decode($sPlain, true);
		return \is_array($aData) && !empty($aData['email']) && isset($aData['password']) ? $aData : null;
	}

	// ---------- OpenID Connect ----------

	private function http(string $sMethod, string $sUrl, ?string $sBody = null, array $aHeaders = array()) : ?array
	{
		$oRequest = \SnappyMail\HTTP\Request::factory();
		$oRequest->timeout = 15;
		$oRequest->block_private_ips = false;           // Pocket ID may well be on the Docker network
		$oRequest->verify_peer = true;                  // SnappyMail's client does not check certificates by default
		$oResponse = $oRequest->doRequest($sMethod, $sUrl, $sBody, \array_merge(array('Accept: application/json'), $aHeaders));
		if (!$oResponse || 200 > $oResponse->status || 300 <= $oResponse->status) {
			\error_log("Quokka SSO: {$sMethod} {$sUrl} → " . ($oResponse ? $oResponse->status : 'no answer'));
			return null;
		}
		$aData = \json_decode((string) $oResponse->body, true);
		return \is_array($aData) ? $aData : null;
	}

	private function discovery() : ?array
	{
		$oCacher = \RainLoop\Api::Actions()->Cacher();
		$sKey = 'quokka-sso/discovery/' . \sha1(self::env('QUOKKA_OIDC_ISSUER'));
		$sCached = $oCacher->Get($sKey);
		if ($sCached && ($aData = \json_decode($sCached, true))) {
			return $aData;
		}
		$aData = $this->http('GET', \rtrim(self::env('QUOKKA_OIDC_ISSUER'), '/') . '/.well-known/openid-configuration');
		if ($aData && !empty($aData['authorization_endpoint']) && !empty($aData['token_endpoint']) && !empty($aData['userinfo_endpoint'])) {
			$oCacher->Set($sKey, \json_encode($aData));
			return $aData;
		}
		return null;
	}

	private static function b64url(string $s) : string
	{
		return \rtrim(\strtr(\base64_encode($s), '+/', '-_'), '=');
	}

	private static function cookieOptions() : array
	{
		return array('expires' => \time() + self::STATE_TTL, 'path' => '/', 'httponly' => true, 'samesite' => 'Lax',
			'secure' => \str_starts_with(self::publicUrl(), 'https:'));
	}

	/** ?QuokkaSso: off to Pocket ID */
	public function Start() : bool
	{
		if (!self::configured() || !($aDiscovery = $this->discovery())) {
			return $this->page($this->t('PAGE_UNAVAILABLE'), '<p>' . $this->t('PAGE_UNAVAILABLE_TEXT') . '</p>');
		}
		$sState = self::b64url(\random_bytes(24));
		$sVerifier = self::b64url(\random_bytes(48));
		\RainLoop\Api::Actions()->Cacher()->Set('quokka-sso/state/' . $sState, \json_encode(array('verifier' => $sVerifier, 'time' => \time())));
		\setcookie('quokka_sso', $sState, self::cookieOptions());
		\header('Location: ' . $aDiscovery['authorization_endpoint'] . '?' . \http_build_query(array(
			'response_type' => 'code',
			'client_id' => self::env('QUOKKA_OIDC_CLIENT_ID'),
			'redirect_uri' => self::publicUrl() . '?QuokkaSsoCallback',
			'scope' => 'openid email profile',
			'state' => $sState,
			'code_challenge' => self::b64url(\hash('sha256', $sVerifier, true)),
			'code_challenge_method' => 'S256'
		)));
		return true;
	}

	/** ?QuokkaSsoCallback&code=…&state=…: who it is; in at once if the mailbox is linked, else the form to link it */
	public function Callback() : bool
	{
		$sState = (string) ($_GET['state'] ?? '');
		$oCacher = \RainLoop\Api::Actions()->Cacher();
		$sSaved = $sState ? $oCacher->Get('quokka-sso/state/' . $sState, true) : null;
		$aSaved = $sSaved ? \json_decode($sSaved, true) : null;
		\setcookie('quokka_sso', '', array('expires' => 1) + self::cookieOptions());
		if (!$aSaved || !\hash_equals((string) ($_COOKIE['quokka_sso'] ?? ''), $sState) || \time() - $aSaved['time'] > self::STATE_TTL) {
			return $this->page($this->t('PAGE_EXPIRED'), '<p>' . $this->t('PAGE_EXPIRED_TEXT') . '</p><p><a class="btn" href="./?QuokkaSso">' . $this->t('TRY_AGAIN') . '</a></p>');
		}
		if (!empty($_GET['error']) || empty($_GET['code']) || !($aDiscovery = $this->discovery())) {
			return $this->page($this->t('PAGE_FAILED'), '<p>' . $this->t('PAGE_NOT_CONFIRMED') . '</p><p><a class="btn" href="./">' . $this->t('BACK_TO_SIGN_IN') . '</a></p>');
		}
		$aToken = $this->http('POST', $aDiscovery['token_endpoint'], \http_build_query(array(
			'grant_type' => 'authorization_code',
			'code' => (string) $_GET['code'],
			'redirect_uri' => self::publicUrl() . '?QuokkaSsoCallback',
			'client_id' => self::env('QUOKKA_OIDC_CLIENT_ID'),
			'client_secret' => self::env('QUOKKA_OIDC_CLIENT_SECRET'),
			'code_verifier' => $aSaved['verifier']
		)), array('Content-Type: application/x-www-form-urlencoded'));
		$aUser = !empty($aToken['access_token'])
			? $this->http('GET', $aDiscovery['userinfo_endpoint'], null, array('Authorization: Bearer ' . $aToken['access_token']))
			: null;
		$sSub = (string) ($aUser['sub'] ?? '');
		if ('' === $sSub) {
			return $this->page($this->t('PAGE_FAILED'), '<p>' . $this->t('PAGE_NO_IDENTITY') . '</p><p><a class="btn" href="./">' . $this->t('BACK_TO_SIGN_IN') . '</a></p>');
		}

		// who it is, for the family apps through Wombat (Hub.php): the issuer as it writes it in its tokens
		$aIdentity = array('iss' => (string) ($aDiscovery['issuer'] ?? \rtrim(self::env('QUOKKA_OIDC_ISSUER'), '/')), 'sub' => $sSub,
			'email' => (string) ($aUser['email'] ?? ''), 'email_verified' => !empty($aUser['email_verified']),
			'name' => (string) ($aUser['name'] ?? ''));

		$aDevice = self::device();
		$aStored = self::readStored($sSub);
		$aLinked = null;
		if ($aStored && 1 === ($aStored['v'] ?? 0)) {
			// a link made before the devices: it becomes this device's, and the copy the server alone opened goes
			if ($aLinked = self::loadLegacy($sSub)) {
				$aDevice = $aDevice ?: self::newDevice();
				@\unlink(self::file($sSub));
				self::save($sSub, $aLinked['email'], $aLinked['password'], $aDevice) || \error_log('Quokka SSO: cannot write the link');
			}
		} else if ($aStored && ($aLinked = self::openDevice($sSub, $aStored, $aDevice))) {
			$aStored['devices'][$aDevice['id']]['last'] = \time();
			self::writeStored($sSub, $aStored);
		}
		if ($aLinked) {
			self::giveDevice($aDevice);
			\QuokkaHub::remember($aLinked['email'], $aIdentity);
			return $this->enter($aLinked['email'], $aLinked['password']);
		}
		// Not linked, or not on this device yet: the form, with a one-time ticket that stands for this identity for 10 minutes
		$sTicket = self::b64url(\random_bytes(24));
		$oCacher->Set('quokka-sso/ticket/' . $sTicket, \json_encode(array('sub' => $sSub, 'identity' => $aIdentity, 'time' => \time(),
			'name' => (string) ($aUser['name'] ?? ''))));
		return $this->linkForm($sTicket, (string) ($aUser['email'] ?? ''), (string) ($aUser['name'] ?? ''), '', false,
			$aStored && !empty($aStored['devices']));
	}

	/** POST ?QuokkaSsoLink: check the mailbox on the mail server, keep it encrypted, sign in */
	public function Link() : bool
	{
		$oCacher = \RainLoop\Api::Actions()->Cacher();
		$sTicket = (string) ($_POST['ticket'] ?? '');
		$sSaved = $sTicket ? $oCacher->Get('quokka-sso/ticket/' . $sTicket) : null;
		$aSaved = $sSaved ? \json_decode($sSaved, true) : null;
		if (!$aSaved || \time() - $aSaved['time'] > self::STATE_TTL) {
			return $this->page($this->t('PAGE_TIMEOUT'), '<p>' . $this->t('PAGE_TIMEOUT_TEXT') . '</p><p><a class="btn" href="./?QuokkaSso">' . $this->t('SIGN_IN_WITH') . '</a></p>');
		}
		$sEmail = \trim((string) ($_POST['email'] ?? ''));
		$sPassword = (string) ($_POST['password'] ?? '');
		$bCode = '' !== \trim((string) ($_POST['quokka_code'] ?? ''));
		try {
			// the same check as the usual sign-in: the mail server says whether they are right
			$oAccount = \RainLoop\Api::Actions()->LoginProcess($sEmail, new \SnappyMail\SensitiveString($sPassword));
			\RainLoop\Api::Actions()->SetSignMeToken($oAccount);   // remembered for 30 days, as after every Pocket ID sign-in
		} catch (\Throwable $oException) {
			// the log says what really went wrong; the page says it in plain words
			$oPrevious = $oException->getPrevious();
			\error_log('Quokka SSO: linking ' . $sEmail . ' failed: ' . \get_class($oException)
				. ' ' . $oException->getCode() . ' ' . $oException->getMessage()
				. ($oPrevious ? ' <- ' . \get_class($oPrevious) . ': ' . $oPrevious->getMessage() : ''));
			// a wrong password or code: wait, as the usual sign-in does, and only a few tries on this page
			$sWhy = $oException instanceof \RainLoop\Exceptions\ClientException ? (string) $oException->getAdditionalMessage() : '';
			if ('QUOKKA_2FA_REQUIRED' !== $sWhy) {
				$fWait = self::LINK_DELAY - (\microtime(true) - $_SERVER['REQUEST_TIME_FLOAT']);
				0 < $fWait && \usleep((int) ($fWait * 1000000));
				$aSaved['tries'] = (int) ($aSaved['tries'] ?? 0) + 1;
				if (self::LINK_TRIES <= $aSaved['tries']) {
					$oCacher->Delete('quokka-sso/ticket/' . $sTicket);
					return $this->page($this->t('LINK_TOO_MANY'), '<p>' . $this->t('LINK_TOO_MANY_TEXT') . '</p><p><a class="btn" href="./?QuokkaSso">'
						. $this->t('SIGN_IN_WITH') . '</a></p>');
				}
				$oCacher->Set('quokka-sso/ticket/' . $sTicket, \json_encode($aSaved));
			}
			// the mailbox has two-step verification: the same page again, with the code
			if (\in_array($sWhy, array('QUOKKA_2FA_REQUIRED', 'QUOKKA_2FA_WRONG', 'QUOKKA_2FA_LOCKED'), true)) {
				return $this->linkForm($sTicket, $sEmail, '', $this->t(array('QUOKKA_2FA_REQUIRED' => 'LINK_CODE_NEEDED',
					'QUOKKA_2FA_WRONG' => 'LINK_CODE_WRONG', 'QUOKKA_2FA_LOCKED' => 'LINK_CODE_LOCKED')[$sWhy]), true);
			}
			switch ($oException instanceof \RainLoop\Exceptions\ClientException ? $oException->getCode() : 0) {
				case \RainLoop\Notifications::ConnectionError:
				case \RainLoop\Notifications::MailServerError:
					$sError = 'LINK_NO_SERVER'; break;
				case \RainLoop\Notifications::DomainNotAllowed:
				case \RainLoop\Notifications::AccountNotAllowed:
					$sError = 'LINK_DOMAIN'; break;
				case \RainLoop\Notifications::AuthError:
					// a refused password comes as LoginBadCredentialsException, anything else is a server problem
					$sError = $oPrevious && !($oPrevious instanceof \MailSo\Imap\Exceptions\LoginBadCredentialsException)
						? 'LINK_NO_SERVER' : 'LINK_WRONG'; break;
				default:
					$sError = 'LINK_FAILED';
			}
			return $this->linkForm($sTicket, $sEmail, '', $this->t($sError), $bCode);
		}
		$oCacher->Delete('quokka-sso/ticket/' . $sTicket);
		$aDevice = self::device() ?: self::newDevice();
		self::giveDevice($aDevice);
		if (!self::save($aSaved['sub'], $sEmail, $sPassword, $aDevice)) {
			\error_log('Quokka SSO: cannot write the link');
		}
		\QuokkaHub::remember($sEmail, $aSaved['identity'] ?? array('sub' => $aSaved['sub']));
		\header('Location: ./');
		return true;
	}

	// ---------- a new device let in by a linked one ----------

	private static function askKey(string $sId) : string
	{
		return 'quokka-sso/ask/' . $sId;
	}

	/** The requests waiting for this mailbox's devices: [id => request] */
	private static function asksOf(string $sEmail) : array
	{
		$oCacher = \RainLoop\Api::Actions()->Cacher();
		$aIds = \json_decode((string) $oCacher->Get('quokka-sso/asks/' . self::owner($sEmail)), true) ?: array();
		$aOut = array();
		foreach ($aIds as $sId) {
			$aAsk = \json_decode((string) $oCacher->Get(self::askKey($sId)), true);
			if (\is_array($aAsk) && \time() - $aAsk['time'] <= self::ASK_TTL) {
				$aOut[$sId] = $aAsk;
			}
		}
		$oCacher->Set('quokka-sso/asks/' . self::owner($sEmail), \json_encode(\array_keys($aOut)));
		return $aOut;
	}

	/** POST ?QuokkaSsoAsk (the new device's page): ask the linked devices, then wait for an answer */
	public function Ask() : bool
	{
		$oCacher = \RainLoop\Api::Actions()->Cacher();
		$sTicket = (string) ($_POST['ticket'] ?? '');
		$aSaved = $sTicket ? \json_decode((string) $oCacher->Get('quokka-sso/ticket/' . $sTicket), true) : null;
		$aStored = $aSaved ? self::readStored($aSaved['sub']) : null;
		if (!$aSaved || \time() - $aSaved['time'] > self::STATE_TTL || !$aStored || empty($aStored['devices']) || empty($aStored['email'])) {
			return $this->page($this->t('PAGE_TIMEOUT'), '<p>' . $this->t('PAGE_TIMEOUT_TEXT') . '</p><p><a class="btn" href="./?QuokkaSso">' . $this->t('SIGN_IN_WITH') . '</a></p>');
		}
		$aDevice = self::device() ?: self::newDevice();
		$sId = self::b64url(\random_bytes(18));
		$sCode = (string) \random_int(10, 99);
		$oCacher->Set(self::askKey($sId), \json_encode(array('sub' => $aSaved['sub'], 'identity' => $aSaved['identity'] ?? array(),
			'device' => $aDevice['id'], 'name' => self::deviceName(), 'code' => $sCode, 'time' => \time(), 'state' => 'waiting')));
		$aIds = \array_keys(self::asksOf($aStored['email']));
		$aIds[] = $sId;
		$oCacher->Set('quokka-sso/asks/' . self::owner($aStored['email']), \json_encode($aIds));
		// Quokka's worker tells the linked devices (a notification); without it, they see it in Settings → Sign-in
		\RainLoop\Api::Actions()->Plugins()->RunHook('quokka.device-approval', array($aStored['email'], self::deviceName(), $sCode));
		return $this->waitPage($sId, $sCode);
	}

	private function waitPage(string $sId, string $sCode) : bool
	{
		$h = fn($s) => \htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
		\header('Refresh: 3; url=./?QuokkaSsoWait&r=' . \rawurlencode($sId));
		return $this->page($this->t('ASK_TITLE'), '<p>' . $this->t('ASK_TEXT') . '</p><p class="code">' . $h($sCode) . '</p>'
			. '<p class="small">' . $this->t('ASK_WAIT') . '</p>'
			. '<p class="small"><a href="./?QuokkaSso">' . $this->t('ASK_USE_PASSWORD') . '</a></p>');
	}

	/** GET ?QuokkaSsoWait&r=…: the asking device (only it: its cookie) looks whether a linked device answered */
	public function Wait() : bool
	{
		$oCacher = \RainLoop\Api::Actions()->Cacher();
		$sId = (string) ($_GET['r'] ?? '');
		$aAsk = $sId ? \json_decode((string) $oCacher->Get(self::askKey($sId)), true) : null;
		$aDevice = self::device();
		$sAgain = '<p><a class="btn" href="./?QuokkaSso">' . $this->t('SIGN_IN_WITH') . '</a></p>';
		if (!\is_array($aAsk) || !$aDevice || !\hash_equals($aAsk['device'], $aDevice['id']) || \time() - $aAsk['time'] > self::ASK_TTL) {
			$sId && $oCacher->Delete(self::askKey($sId));
			return $this->page($this->t('PAGE_TIMEOUT'), '<p>' . $this->t('ASK_EXPIRED') . '</p>' . $sAgain);
		}
		if ('refused' === $aAsk['state']) {
			$oCacher->Delete(self::askKey($sId));
			return $this->page($this->t('ASK_REFUSED_TITLE'), '<p>' . $this->t('ASK_REFUSED') . '</p>' . $sAgain);
		}
		if ('approved' !== $aAsk['state']) {
			return $this->waitPage($sId, (string) $aAsk['code']);
		}
		// the copy a linked device opened, sealed with the server's key for these few minutes: now this device's own
		$oCacher->Delete(self::askKey($sId));
		$sRaw = \base64_decode((string) $aAsk['sealed']);
		$n = SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES;
		$sPlain = \sodium_crypto_aead_xchacha20poly1305_ietf_decrypt(\substr($sRaw, $n), 'quokka-sso-ask|' . $sId, \substr($sRaw, 0, $n), self::key());
		$aLinked = false === $sPlain ? null : \json_decode($sPlain, true);
		if (!\is_array($aLinked) || empty($aLinked['email'])) {
			return $this->page($this->t('PAGE_FAILED'), '<p>' . $this->t('ASK_EXPIRED') . '</p>' . $sAgain);
		}
		self::giveDevice($aDevice);
		self::save($aAsk['sub'], $aLinked['email'], $aLinked['password'], $aDevice) || \error_log('Quokka SSO: cannot write the link');
		\QuokkaHub::remember($aLinked['email'], $aAsk['identity'] ?: array('sub' => $aAsk['sub']));
		return $this->enter($aLinked['email'], $aLinked['password']);
	}

	/** {id, yes}: a linked device (its own copy must open) lets the new one in, or refuses */
	public function JsonApprove()
	{
		$oAccount = \RainLoop\Api::Actions()->getMainAccountFromToken(false);
		$sId = (string) $this->jsonParam('id', '');
		$aAsks = $oAccount && self::configured() ? self::asksOf($oAccount->Email()) : array();
		if (!isset($aAsks[$sId])) {
			return $this->jsonResponse(__FUNCTION__, array('error' => 'gone'));
		}
		$aAsk = $aAsks[$sId];
		$oCacher = \RainLoop\Api::Actions()->Cacher();
		if (!$this->jsonParam('yes', false)) {
			$aAsk['state'] = 'refused';
			$oCacher->Set(self::askKey($sId), \json_encode($aAsk));
			return $this->jsonResponse(__FUNCTION__, array('ok' => true));
		}
		$aStored = self::readStored($aAsk['sub']);
		$aLinked = $aStored ? self::openDevice($aAsk['sub'], $aStored, self::device()) : null;
		if (!$aLinked || \strtolower($aLinked['email']) !== \strtolower($oAccount->Email())) {
			return $this->jsonResponse(__FUNCTION__, array('error' => 'not_this_device'));
		}
		$sNonce = \random_bytes(SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES);
		$sPlain = \json_encode($aLinked);
		$aAsk['sealed'] = \base64_encode($sNonce . \sodium_crypto_aead_xchacha20poly1305_ietf_encrypt($sPlain, 'quokka-sso-ask|' . $sId, $sNonce, self::key()));
		\sodium_memzero($sPlain);
		$aAsk['state'] = 'approved';
		$oCacher->Set(self::askKey($sId), \json_encode($aAsk));
		return $this->jsonResponse(__FUNCTION__, array('ok' => true));
	}

	private function enter(string $sEmail, string $sPassword) : bool
	{
		// signMe: remembered for 30 days, like the other family apps (see ServiceActions::ServiceSso)
		$sHash = \RainLoop\Api::CreateUserSsoHash($sEmail, $sPassword, array('signMe' => true));
		// Not a redirect: a redirect would still belong to the page load Pocket ID started, and SnappyMail rightly refuses
		// ?Sso from other sites. This page moves on by itself, so ?Sso is a load started by Quokka.
		$sUrl = \htmlspecialchars('./?Sso&hash=' . \rawurlencode((string) $sHash), ENT_QUOTES, 'UTF-8');
		\header('Content-Type: text/html; charset=utf-8');
		\header('Cache-Control: no-store');
		\header("Content-Security-Policy: default-src 'none'; base-uri 'none'; frame-ancestors 'none'");
		\header('Referrer-Policy: no-referrer');
		echo "<!doctype html><meta charset=\"utf-8\"><meta http-equiv=\"refresh\" content=\"0;url={$sUrl}\"><title>Quokka</title>"
			. "<p style=\"font:15px system-ui;text-align:center;margin-top:30vh\"><a href=\"{$sUrl}\">Quokka</a></p>";
		return true;
	}

	// ---------- the pages of the flow ----------

	private function linkForm(string $sTicket, string $sEmail, string $sName, string $sError, bool $bCode = false, bool $bNewDevice = false) : bool
	{
		$h = fn($s) => \htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
		return $this->page($this->t($bNewDevice ? 'DEVICE_TITLE' : 'LINK_TITLE'),
			($sName ? '<p>' . $this->t('LINK_HELLO', array('NAME' => $h($sName))) . '</p>' : '')
			. '<p>' . $this->t($bNewDevice ? 'DEVICE_TEXT' : 'LINK_TEXT') . '</p>'
			. ($sError ? '<p class="err">' . $h($sError) . '</p>' : '')
			. '<form method="post" action="./?QuokkaSsoLink">'
			. '<input type="hidden" name="ticket" value="' . $h($sTicket) . '">'
			. '<label>' . $this->t('EMAIL') . '<input name="email" type="email" required autocomplete="username" value="' . $h($sEmail) . '"></label>'
			. '<label>' . $this->t('MAILBOX_PASSWORD') . '<input name="password" type="password" required autocomplete="current-password" autofocus></label>'
			// the mailbox has two-step verification (Quokka's): its code too, once, to link it
			. ($bCode ? '<label>' . $this->t('LINK_CODE') . '<input name="quokka_code" required autocomplete="one-time-code" inputmode="numeric"></label>' : '')
			. '<button type="submit">' . $this->t('LINK_AND_ENTER') . '</button>'
			. '</form>'
			// already linked from another device: that device can let this one in, without the password
			. ($bNewDevice ? '<form method="post" action="./?QuokkaSsoAsk"><input type="hidden" name="ticket" value="' . $h($sTicket) . '">'
				. '<button type="submit" class="secondary">' . $this->t('ASK_BUTTON') . '</button></form>' : '')
			. '<p class="small"><a href="./">' . $this->t('CANCEL_USUAL') . '</a></p>');
	}

	/** The interface's language (the person's choice or the server's default) */
	private static function lang() : string
	{
		try {
			return \RainLoop\Api::Actions()->GetLanguage() ?: 'en';
		} catch (\Throwable $oException) {
			return 'en';
		}
	}

	/** A text of the server's own pages, from langs/<language>.json over langs/en.json; %KEY% filled from $aVars */
	private function t(string $sKey, array $aVars = array()) : string
	{
		static $aTexts = null;
		if (null === $aTexts) {
			$fRead = fn($sLang) => (\json_decode((string) @\file_get_contents(__DIR__ . "/langs/{$sLang}.json"), true) ?: array())['QUOKKA_SSO'] ?? array();
			$sLang = \preg_replace('/[^a-zA-Z-]/', '', self::lang());
			$aTexts = \array_replace($fRead('en'), $fRead(\explode('-', $sLang)[0]), $fRead($sLang));
		}
		$sText = $aTexts[$sKey] ?? $sKey;
		foreach ($aVars as $sName => $sValue) {
			$sText = \str_replace('%' . $sName . '%', $sValue, $sText);
		}
		return $sText;
	}

	private function page(string $sTitle, string $sBody) : bool
	{
		\header('Content-Type: text/html; charset=utf-8');
		\header('Cache-Control: no-store');
		\header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'");
		$sTitle = \htmlspecialchars($sTitle, ENT_QUOTES, 'UTF-8');
		$sLang = \htmlspecialchars(self::lang(), ENT_QUOTES, 'UTF-8');
		echo <<<HTML
<!doctype html><html lang="{$sLang}"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>{$sTitle} – Quokka</title><style>
:root{color-scheme:light dark;--bg:light-dark(#f7f8fa,#111317);--surface:light-dark(#fff,#1a1d23);--ink:light-dark(#111827,#e8eaed);
--muted:light-dark(#6b7280,#9aa0a9);--line:light-dark(#e5e7eb,#2c313a);--primary:light-dark(#1e3a5f,#8fb3d9);--primary-ink:light-dark(#fff,#0f1a26);--danger:light-dark(#c2410c,#f08a5d)}
body{margin:0;min-height:100dvh;display:grid;place-items:center;background:var(--bg);color:var(--ink);font:15px/1.5 system-ui,-apple-system,"Segoe UI",sans-serif;padding:16px;box-sizing:border-box}
main{width:min(420px,100%);background:var(--surface);border:1px solid var(--line);border-radius:12px;padding:28px}
h1{margin:0 0 12px;font-size:22px;letter-spacing:-.02em;color:var(--primary)}p{margin:0 0 12px}.small{font-size:13px;color:var(--muted)}
.err{color:var(--danger);font-weight:600}label{display:flex;flex-direction:column;gap:4px;font-size:13px;font-weight:600;margin:0 0 12px}
input{font:inherit;height:42px;padding:0 12px;border:1px solid var(--line);border-radius:8px;background:var(--surface);color:var(--ink)}
button,.btn{display:inline-flex;align-items:center;justify-content:center;width:100%;height:44px;border:0;border-radius:10px;
background:var(--primary);color:var(--primary-ink);font:inherit;font-weight:600;text-decoration:none;cursor:pointer;margin:4px 0 12px}
button.secondary{background:transparent;color:var(--primary);border:1px solid var(--line)}
.code{font-size:40px;font-weight:700;letter-spacing:.1em;text-align:center;color:var(--primary);margin:8px 0 16px}
a{color:var(--primary)}</style></head><body><main><h1>{$sTitle}</h1>{$sBody}</main></body></html>
HTML;
		return true;
	}

	// ---------- Settings → Sign-in ----------

	/** This mailbox's links: [file => [sub, stored]] (the identity opened with the server's key, kept in each link) */
	private static function linksWithSub(string $sEmail) : array
	{
		$n = \SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES;
		$aOut = array();
		foreach (self::linksOf($sEmail) as $sFile) {
			$aStored = \json_decode((string) \file_get_contents($sFile), true) ?: array();
			$sRaw = \base64_decode((string) ($aStored['sub'] ?? ''));
			$sSub = \strlen($sRaw) > $n
				? \sodium_crypto_aead_xchacha20poly1305_ietf_decrypt(\substr($sRaw, $n), 'quokka-sso-sub', \substr($sRaw, 0, $n), self::key())
				: false;
			$aOut[$sFile] = array(false !== $sSub && self::file($sSub) === $sFile ? $sSub : null, $aStored);
		}
		return $aOut;
	}

	public function JsonStatus()
	{
		$oAccount = \RainLoop\Api::Actions()->getMainAccountFromToken(false);
		$aDevices = array();
		$aMine = self::device();
		if ($oAccount && self::configured()) {
			foreach (self::linksOf($oAccount->Email()) as $sFile) {
				$aStored = \json_decode((string) \file_get_contents($sFile), true) ?: array();
				foreach ((array) ($aStored['devices'] ?? array()) as $sId => $aEntry) {
					$aDevices[] = array('id' => (string) $sId, 'name' => (string) ($aEntry['name'] ?? '?'),
						'at' => (int) ($aEntry['at'] ?? 0), 'last' => (int) ($aEntry['last'] ?? 0),
						'current' => $aMine && \hash_equals($aMine['id'], (string) $sId));
				}
				1 === ($aStored['v'] ?? 0) && $aDevices[] = array('id' => '', 'name' => '', 'at' => (int) ($aStored['at'] ?? 0), 'last' => 0, 'current' => false);
			}
		}
		\usort($aDevices, fn($a, $b) => $b['last'] <=> $a['last']);
		return $this->jsonResponse(__FUNCTION__, array(
			'configured' => self::configured(),
			'email' => $oAccount ? $oAccount->Email() : '',
			'linked' => \count($aDevices),
			'devices' => $aDevices,
			// new devices waiting to be let in (this device can, if its own copy opens)
			'asks' => $oAccount && self::configured() ? \array_values(\array_map(fn($sId, $a) => array('id' => $sId,
				'name' => (string) $a['name'], 'code' => (string) $a['code'], 'time' => (int) $a['time']),
				\array_keys($a2 = \array_filter(self::asksOf($oAccount->Email()), fn($a) => 'waiting' === $a['state'])), $a2)) : array()
		));
	}

	/** Another account became the main one (Settings → Accounts): Pocket ID opens that one now. Only this device can be
	 * kept (the others' keys are on them): the others link again, once. */
	public function MainAccountChanged(string $sOldEmail, \RainLoop\Model\MainAccount $oNewMain, \SnappyMail\SensitiveString $oPassword) : void
	{
		if ($aIdentity = \QuokkaHub::identity($sOldEmail)) {
			\QuokkaHub::remember($oNewMain->Email(), $aIdentity);   // the family apps stay on with the new main mailbox
		}
		if (!self::configured()) {
			return;
		}
		$aDevice = self::device();
		foreach (self::linksWithSub($sOldEmail) as $sFile => [$sSub, $aStored]) {
			\unlink($sFile);
			if ($sSub && $aDevice) {
				self::save($sSub, $oNewMain->Email(), $oPassword->getValue(), $aDevice) || \error_log('Quokka SSO: cannot move a link');
			}
		}
	}

	/** Forget every encrypted copy of this mailbox's password (Pocket ID will ask again, on every device) */
	public function JsonUnlink()
	{
		$oAccount = \RainLoop\Api::Actions()->getMainAccountFromToken(false);
		if (!$oAccount || !self::configured()) {
			return $this->jsonResponse(__FUNCTION__, false);
		}
		$iRemoved = 0;
		foreach (self::linksOf($oAccount->Email()) as $sFile) {
			\unlink($sFile) && $iRemoved++;
		}
		return $this->jsonResponse(__FUNCTION__, array('removed' => $iRemoved));
	}

	/** {id}: forget one device's copy (a lost phone): its cookie opens nothing any more */
	public function JsonForgetDevice()
	{
		$oAccount = \RainLoop\Api::Actions()->getMainAccountFromToken(false);
		$sId = (string) $this->jsonParam('id', '');
		if (!$oAccount || !self::configured() || '' === $sId) {
			return $this->jsonResponse(__FUNCTION__, false);
		}
		$bDone = false;
		foreach (self::linksWithSub($oAccount->Email()) as $sFile => [$sSub, $aStored]) {
			if ($sSub && isset($aStored['devices'][$sId])) {
				unset($aStored['devices'][$sId]);
				$bDone = self::writeStored($sSub, $aStored);
			}
		}
		return $this->jsonResponse(__FUNCTION__, $bDone);
	}
}
