<?php
/**
 * Quokka – the sign-in with Pocket ID through the generic login-oidc plugin (plugins/login-oidc, also proposed to
 * SnappyMail), and what only Quokka needs around it:
 *
 *   - its settings from the environment (QUOKKA_OIDC_ISSUER / _CLIENT_ID / _CLIENT_SECRET, QUOKKA_PUBLIC_URL,
 *     QUOKKA_SECRET), and the redirect URI Pocket ID already knows (<QUOKKA_PUBLIC_URL>/?QuokkaSsoCallback);
 *   - the old addresses ?QuokkaSso and ?QuokkaSsoCallback (Wombat and the other apps link to the first);
 *   - the links made before login-oidc (_data_/_default_/quokka-sso/, opened with QUOKKA_SECRET alone) are deleted at
 *     the container's start (setup.sh): each person gives the mailbox password once per device, as for a new device;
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
			'token_domains' => \strtolower(self::env('QUOKKA_OIDC_TOKEN_DOMAINS')),
			'mailbox_claim' => self::env('QUOKKA_OIDC_MAILBOX_CLAIM'),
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
		$this->Manager()->RunHook('login-oidc.mailbox-changed', array($sOldEmail, $oNewMain->Email(), $oPassword));
	}
}
