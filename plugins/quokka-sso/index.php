<?php
/**
 * Quokka – the sign-in with Pocket ID through the generic login-oidc plugin (plugins/login-oidc, also proposed to
 * SnappyMail), and what only Quokka needs around it:
 *
 *   - its settings from the environment (QUOKKA_OIDC_ISSUER / _CLIENT_ID / _CLIENT_SECRET, QUOKKA_PUBLIC_URL,
 *     QUOKKA_SECRET), and the redirect URI Pocket ID already knows (<QUOKKA_PUBLIC_URL>/?QuokkaSsoCallback);
 *   - the old addresses ?QuokkaSso and ?QuokkaSsoCallback (Wombat and the other apps link to the first);
 *   - the links made before (this plugin kept them under _data_/_default_/quokka-sso/, opened with QUOKKA_SECRET alone):
 *     the first sign-in after the update makes each one the device it comes from, and deletes the old copy;
 *   - who signed in with Pocket ID is what opens the family apps (Kooka, Pelican) through Wombat: Hub.php;
 *   - another account made the main one (Settings → Accounts): the link moves with it.
 * A new device asking to be let in is told to the linked ones by the worker (quokka-extras, DeviceApproval).
 */
require_once __DIR__ . '/Hub.php';

class QuokkaSsoPlugin extends \RainLoop\Plugins\AbstractPlugin
{
	const
		NAME     = 'Quokka Pocket ID',
		AUTHOR   = 'Quokka',
		VERSION  = '3.0',
		RELEASE  = '2026-12-03',
		REQUIRED = '2.36.0',
		CATEGORY = 'Login',
		LICENSE  = 'AGPL-3.0',
		DESCRIPTION = 'Quokka around login-oidc: settings from the environment, old addresses and links, Wombat.';

	public function Init() : void
	{
		$this->addHook('login-oidc.settings', 'OidcSettings');
		$this->addHook('login-oidc.signed-in', 'SignedIn');
		$this->addHook('login-oidc.legacy', 'Legacy');
		$this->addHook('filter.http-paths', 'HttpPaths');
		$this->addHook('quokka.main-account', 'MainAccountChanged');
		$this->addHook('json.before-Logout', 'Logout');
	}

	private static function env(string $sName) : string
	{
		return \trim((string) \getenv($sName));
	}

	/** login-oidc's settings from the environment (the admin panel stays off in Quokka) */
	public function OidcSettings(array &$aSettings) : void
	{
		if ('' === self::env('QUOKKA_OIDC_ISSUER')) {
			return;
		}
		$sPublic = \rtrim(self::env('QUOKKA_PUBLIC_URL'), '/') . '/';
		$aSettings = \array_replace($aSettings, array(
			'issuer' => self::env('QUOKKA_OIDC_ISSUER'),
			'client_id' => self::env('QUOKKA_OIDC_CLIENT_ID'),
			'client_secret' => self::env('QUOKKA_OIDC_CLIENT_SECRET'),
			'provider' => self::env('QUOKKA_OIDC_NAME') ?: 'Pocket ID',
			'public_url' => $sPublic,
			'secret' => self::env('QUOKKA_SECRET'),
			// the redirect URI registered in Pocket ID before login-oidc: it keeps working (HttpPaths)
			'redirect_uri' => $sPublic . '?QuokkaSsoCallback'
		));
	}

	/** ?QuokkaSso and ?QuokkaSsoCallback(=) are login-oidc's ?LoginOidc and ?LoginOidcCallback, let through as page loads */
	public function HttpPaths(array &$aPaths) : void
	{
		$aAlias = array('QuokkaSso' => 'LoginOidc', 'QuokkaSsoCallback' => 'LoginOidcCallback');
		$sName = \rtrim((string) ($aPaths[0] ?? ''), '=');
		if (isset($aAlias[$sName])) {
			$aPaths[0] = $aAlias[$sName];
			$oConfig = \RainLoop\Api::Config();
			$oConfig->Set('security', 'secfetch_allow',
				\trim($oConfig->Get('security', 'secfetch_allow', '') . ';mode=navigate,dest=document', ';'));
		}
	}

	/** Someone came in with Pocket ID: that identity opens the family apps (Hub.php) */
	public function SignedIn(string $sEmail, array $aIdentity) : void
	{
		\QuokkaHub::remember($sEmail, $aIdentity);
	}

	/** A link this plugin kept before login-oidc (v1, QUOKKA_SECRET alone): read once, then deleted */
	public function Legacy(string $sSub, ?array &$aLinked) : void
	{
		$sFile = APP_PRIVATE_DATA . 'quokka-sso/' . \hash('sha256', 'quokka-sso|' . $sSub) . '.json';
		$aStored = \is_readable($sFile) ? \json_decode((string) \file_get_contents($sFile), true) : null;
		if (!\is_array($aStored) || 1 !== ($aStored['v'] ?? 0) || 32 > \strlen(self::env('QUOKKA_SECRET'))) {
			return;
		}
		$sKey = \hash_hkdf('sha256', self::env('QUOKKA_SECRET'), SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_KEYBYTES, 'quokka-sso-v1');
		$sPlain = \sodium_crypto_aead_xchacha20poly1305_ietf_decrypt(\base64_decode((string) $aStored['data']),
			'quokka-sso|' . $sSub, \base64_decode((string) $aStored['nonce']), $sKey);
		$aData = false === $sPlain ? null : \json_decode($sPlain, true);
		if (\is_array($aData) && !empty($aData['email']) && isset($aData['password'])) {
			$aLinked = $aData;
			\unlink($sFile);
		}
	}

	/** Signed out: this browser no longer stands for the Pocket ID identity (the family apps go off) */
	public function Logout() : void
	{
		\QuokkaHub::forget();
	}

	/** Another account became the main one (Settings → Accounts): Pocket ID opens that one now */
	public function MainAccountChanged(string $sOldEmail, \RainLoop\Model\MainAccount $oNewMain, \SnappyMail\SensitiveString $oPassword) : void
	{
		if ($aIdentity = \QuokkaHub::identity($sOldEmail)) {
			\QuokkaHub::remember($oNewMain->Email(), $aIdentity);   // the family apps stay on with the new main mailbox
		}
		$this->Manager()->RunHook('login-oidc.move-link', array($sOldEmail, $oNewMain->Email(), $oPassword));
	}
}
