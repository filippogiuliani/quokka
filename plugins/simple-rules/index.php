<?php
/**
 * Simple rules: "if the sender (the recipients, the subject) contains…, then move to…, label, mark read, star", and
 * the automatic reply for holidays, in a page anyone understands (Settings → Rules). Saved as the mailbox's Sieve
 * script (Sieve.php), so the mail server applies them the moment each email arrives, also with the webmail closed.
 *
 *   - Needs ManageSieve for the domain (Admin → Domains → the domain → Sieve). Mailboxes without it don't get the page.
 *   - The script is the only place the rules are kept (a comment line carries what the page shows): nothing on the
 *     webmail's server, the same rules from any device.
 *   - SnappyMail's own Filters page writes another script and activating it would switch these off: by default it is
 *     hidden while this plugin is on ("Hide the Filters page").
 *
 * Hooks it runs (for other plugins; nothing needs them):
 *   simple-rules.labels (array &$aLabels)   the labels a rule can put on an email: {keys: [IMAP keywords], noReply:
 *                                           [keywords never answered automatically], title, none: lang keys for the
 *                                           page}; none given: the rules have no label to choose
 */
class SimpleRulesPlugin extends \RainLoop\Plugins\AbstractPlugin
{
	const
		NAME     = 'Simple rules',
		AUTHOR   = 'Filippo Giuliani',
		VERSION  = '1.0',
		RELEASE  = '2026-12-05',
		REQUIRED = '2.38.0',
		CATEGORY = 'Filters',
		LICENSE  = 'MIT',
		DESCRIPTION = 'Simple rules and the automatic reply, written as the mailbox\'s Sieve script.';

	public function Init() : void
	{
		require_once __DIR__ . '/Sieve.php';
		$this->UseLangs(true);
		$this->addJs('js/SimpleRules.js');
		$this->addCss('style.css');
		$this->addTemplate('templates/SimpleRulesSettingsTab.html');
		$this->addJsonHook('SimpleRules', 'JsonRules');
		$this->addJsonHook('SimpleRulesVacation', 'JsonVacation');
		$this->addHook('filter.app-data', 'FilterAppData');
	}

	protected function configMapping() : array
	{
		return array(
			\RainLoop\Plugins\Property::NewInstance('hide_filters')->SetLabel('Hide the Filters page')
				->SetType(\RainLoop\Enumerations\PluginPropertyType::BOOL)->SetDefaultValue(true)
				->SetDescription('SnappyMail\'s own Filters page writes another Sieve script: activating it switches these rules off.')
		);
	}

	public function FilterAppData($bAdmin, &$aResult) : void
	{
		if ($bAdmin || !\is_array($aResult) || empty($aResult['Auth'])) {
			return;
		}
		$aLabels = $this->labels();
		$aResult['SimpleRules'] = array(
			'enabled' => (bool) $this->mailboxes(),
			'labels' => $aLabels['keys'],
			'title' => $aLabels['title'],
			'none' => $aLabels['none']
		);
		if ($this->Config()->Get('plugin', 'hide_filters', true) && isset($aResult['Capa']) && \is_array($aResult['Capa'])) {
			$aResult['Capa']['Sieve'] = false;
		}
	}

	/** {account[, rules]} → {account, mailboxes, rules, folders}: the rules of one of the person's mailboxes, saved when given */
	public function JsonRules()
	{
		[$sEmail, $oAccount] = $this->chosen();
		if (!$oAccount) {
			return $this->jsonResponse(__FUNCTION__, array('error' => 'no_sieve'));
		}
		try {
			$aData = $this->read($oAccount);
			$mRules = $this->jsonParam('rules', null);
			if (\is_array($mRules)) {
				try {
					$aData['rules'] = \SimpleRulesSieve::cleanRules($mRules, $this->labels()['keys']);
				} catch (\InvalidArgumentException $oException) {
					return $this->jsonResponse(__FUNCTION__, array('error' => 'invalid'));
				}
				$this->write($oAccount, $sEmail, $aData);
			}
			return $this->jsonResponse(__FUNCTION__, array(
				'account' => $sEmail,
				'mailboxes' => \array_keys($this->mailboxes()),
				'rules' => $aData['rules'],
				'folders' => $this->folders($oAccount)
			));
		} catch (\Throwable $oException) {
			\error_log('Simple rules of ' . $sEmail . ': ' . $oException->getMessage());
			return $this->jsonResponse(__FUNCTION__, array('error' => 'sieve'));
		}
	}

	/** {account[, vacation {on, start, end, subject, text, name}]} → {vacation, active} */
	public function JsonVacation()
	{
		[$sEmail, $oAccount] = $this->chosen();
		if (!$oAccount) {
			return $this->jsonResponse(__FUNCTION__, array('error' => 'no_sieve'));
		}
		try {
			$aData = $this->read($oAccount);
			$mVacation = $this->jsonParam('vacation', null);
			if (\is_array($mVacation)) {
				try {
					$aData['vacation'] = \SimpleRulesSieve::cleanVacation($mVacation);
				} catch (\InvalidArgumentException $oException) {
					return $this->jsonResponse(__FUNCTION__, array('error' => 'invalid', 'field' => $oException->getMessage()));
				}
				$this->write($oAccount, $sEmail, $aData);
			}
			return $this->jsonResponse(__FUNCTION__, array(
				'vacation' => $aData['vacation'],
				'active' => \SimpleRulesSieve::active($aData['vacation'])
			));
		} catch (\Throwable $oException) {
			\error_log('Simple rules (automatic reply) of ' . $sEmail . ': ' . $oException->getMessage());
			return $this->jsonResponse(__FUNCTION__, array('error' => 'sieve'));
		}
	}

	// ---------- the mailboxes ----------

	/** {address: account} of the person's mailboxes whose domain has Sieve: the main one, then the added ones */
	private function mailboxes() : array
	{
		$aOut = array();
		try {
			$oActions = \RainLoop\Api::Actions();
			$oMain = $oActions->getMainAccountFromToken(false);
			if (!$oMain) {
				return array();
			}
			$aAll = array($oMain->Email() => $oMain);
			foreach ($oActions->GetAccounts($oMain) as $sKey => $aAccount) {
				if (!isset($aAll[$sKey])) {
					$oAccount = \RainLoop\Model\AdditionalAccount::NewInstanceFromTokenArray($oActions, $aAccount);
					$oAccount && $aAll[$oAccount->Email()] = $oAccount;
				}
			}
			foreach ($aAll as $sEmail => $oAccount) {
				$oAccount->Domain()->SieveSettings()->enabled && $aOut[$sEmail] = $oAccount;
			}
		} catch (\Throwable $oException) {
		}
		return $aOut;
	}

	/** [address, account] asked for (the open one when none is named), account null when it is not theirs or has no Sieve */
	private function chosen() : array
	{
		$aBoxes = $this->mailboxes();
		$sAsked = \trim((string) $this->jsonParam('account', ''));
		if ('' === $sAsked) {
			$oOpen = \RainLoop\Api::Actions()->getAccountFromToken(false);
			$sAsked = $oOpen && isset($aBoxes[$oOpen->Email()]) ? $oOpen->Email() : (string) \array_key_first($aBoxes);
		}
		foreach ($aBoxes as $sEmail => $oAccount) {
			if (0 === \strcasecmp($sEmail, $sAsked)) {
				return array($sEmail, $oAccount);
			}
		}
		return array($sAsked, null);
	}

	/** The folders a rule can move to (not INBOX) */
	private function folders(\RainLoop\Model\Account $oAccount) : array
	{
		$oActions = \RainLoop\Api::Actions();
		$oOpen = $oActions->getAccountFromToken(false);
		$oClient = $oActions->ImapClient();
		$bOwn = !$oOpen || $oOpen->Email() !== $oAccount->Email();
		if ($bOwn) {
			$oClient = new \MailSo\Imap\ImapClient();
			$oClient->SetLogger(\RainLoop\Api::Logger());
		}
		if ($bOwn || !$oClient->IsLoggined()) {
			$oAccount->ImapConnectAndLogin($this->Manager(), $oClient, $oActions->Config());
		}
		$aOut = array();
		foreach ($oClient->FolderList('', '*') as $oFolder) {
			if ($oFolder->Selectable() && !$oFolder->IsInbox()) {
				$aOut[] = $oFolder->FullName;
			}
		}
		$bOwn && $oClient->Disconnect();
		\natcasesort($aOut);
		return \array_values($aOut);
	}

	// ---------- the script ----------

	private function labels() : array
	{
		$aLabels = array('keys' => array(), 'noReply' => array(), 'title' => '', 'none' => '');
		$this->Manager()->RunHook('simple-rules.labels', array(&$aLabels));
		$aLabels['keys'] = \array_values(\array_filter(\array_map('strval', (array) ($aLabels['keys'] ?? array())),
			fn($s) => (bool) \preg_match('/^[^\s(){%*"\\\\\]]{1,100}$/', $s)));    // an IMAP keyword
		return $aLabels;
	}

	private function sieve(\RainLoop\Model\Account $oAccount) : \MailSo\Sieve\SieveClient
	{
		$oClient = new \MailSo\Sieve\SieveClient();
		$oClient->SetLogger(\RainLoop\Api::Logger());
		if (!$oAccount->SieveConnectAndLogin($this->Manager(), $oClient, \RainLoop\Api::Actions()->Config())) {
			throw new \RuntimeException('ManageSieve sign-in refused');
		}
		return $oClient;
	}

	private function read(\RainLoop\Model\Account $oAccount) : array
	{
		$oClient = $this->sieve($oAccount);
		try {
			$aScripts = $oClient->ListScripts();
			return \SimpleRulesSieve::data(isset($aScripts[\SimpleRulesSieve::NAME]) ? $oClient->GetScript(\SimpleRulesSieve::NAME) : '');
		} finally {
			$oClient->Disconnect();
		}
	}

	/** The script saved and made the active one */
	private function write(\RainLoop\Model\Account $oAccount, string $sEmail, array $aData) : void
	{
		$sScript = \SimpleRulesSieve::script($sEmail, $aData['rules'], $aData['vacation'], (array) ($this->labels()['noReply'] ?? array()));
		$oClient = $this->sieve($oAccount);
		try {
			$oClient->PutScript(\SimpleRulesSieve::NAME, $sScript);
			$aScripts = $oClient->ListScripts();
			empty($aScripts[\SimpleRulesSieve::NAME]) && $oClient->SetActiveScript(\SimpleRulesSieve::NAME);
		} finally {
			$oClient->Disconnect();
		}
	}
}
