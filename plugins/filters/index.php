<?php
/**
 * Filters: Settings → Filters as in the proposal for SnappyMail's own page, in three ways to write the same thing:
 *
 *   - Simple: rules anyone understands ("if the sender contains… → move to…, star, tag…") and the automatic reply;
 *   - Advanced: the person's own script as blocks (to come: SnappyMail's sieve-gui);
 *   - Sieve: that script as text.
 *
 * All of it is the mailbox's Sieve script (Sieve.php), so the mail server applies it the moment each email arrives,
 * with the webmail closed too. Two scripts: "filters" (the active one, written from the Simple rules) includes
 * "my-filters" (the person's own) at the end. A script that was active before (SnappyMail's own Filters page,
 * another program's) becomes "my-filters" the first time something is saved here, so nothing is lost.
 *
 * Needs ManageSieve for the domain (Admin → Domains → the domain → Sieve). SnappyMail's own Filters page is hidden
 * while this plugin is on (it would activate another script).
 *
 * Tags (plugins/tags): a rule can put any of the person's tags, shown by their names and colours.
 */
class FiltersPlugin extends \RainLoop\Plugins\AbstractPlugin
{
	const
		NAME     = 'Filters',
		AUTHOR   = 'Filippo Giuliani',
		VERSION  = '0.1',
		RELEASE  = '2026-12-07',
		REQUIRED = '2.38.0',
		CATEGORY = 'Filters',
		LICENSE  = 'MIT',
		DESCRIPTION = 'Filters in three ways (simple rules, blocks, Sieve text) and the automatic reply, as the mailbox\'s Sieve script.';

	public function Init() : void
	{
		require_once __DIR__ . '/Sieve.php';
		$this->UseLangs(true);
		$this->addJs('js/Filters.js');
		$this->addCss('css/Filters.css');
		$this->addTemplate('templates/FiltersSettingsTab.html');
		$this->addJsonHook('FiltersLoad', 'JsonLoad');
		$this->addJsonHook('FiltersSave', 'JsonSave');
		$this->addJsonHook('FiltersCheck', 'JsonCheck');
		$this->addHook('filter.app-data', 'FilterAppData');
	}

	public function FilterAppData($bAdmin, &$aResult) : void
	{
		if ($bAdmin || !\is_array($aResult) || empty($aResult['Auth'])) {
			return;
		}
		$aResult['Filters'] = array('enabled' => (bool) $this->account());
		// SnappyMail's own Filters page off: it activates its own script, these would stop
		if (isset($aResult['Capa']) && \is_array($aResult['Capa'])) {
			$aResult['Capa']['Sieve'] = false;
		}
	}

	/** → {rules, vacation, active, own, ownFrom, extensions} */
	public function JsonLoad()
	{
		$oAccount = $this->account();
		if (!$oAccount) {
			return $this->jsonResponse(__FUNCTION__, array('error' => 'no_sieve'));
		}
		try {
			$oClient = $this->sieve($oAccount);
			try {
				$aState = $this->state($oClient);
				$aData = \FiltersSieve::data($aState['main']);
				return $this->jsonResponse(__FUNCTION__, array(
					'rules' => $aData['rules'],
					'vacation' => $aData['vacation'],
					'active' => \FiltersSieve::active($aData['vacation']),
					'own' => $aState['own'],
					'ownFrom' => $aState['ownFrom'],
					'off' => $this->off($aData, $aState),
					// the script active before goes on running (as "my-filters" from the first save)
					'running' => !empty($aState['list'][\FiltersSieve::NAME]) || '' !== $aState['ownFrom'],
					'extensions' => \array_values(\array_filter($oClient->Modules()))
				));
			} finally {
				$oClient->Disconnect();
			}
		} catch (\Throwable $oException) {
			\error_log('Filters of ' . $oAccount->Email() . ': ' . $oException->getMessage());
			return $this->jsonResponse(__FUNCTION__, array('error' => 'sieve'));
		}
	}

	/** {rules?, vacation?, own?} → the same as JsonLoad, or {error, field|message} */
	public function JsonSave()
	{
		$oAccount = $this->account();
		if (!$oAccount) {
			return $this->jsonResponse(__FUNCTION__, array('error' => 'no_sieve'));
		}
		try {
			$oClient = $this->sieve($oAccount);
			try {
				$aState = $this->state($oClient);
				$aData = \FiltersSieve::data($aState['main']);
				$sOwn = $aState['own'];
				try {
					$mRules = $this->jsonParam('rules', null);
					\is_array($mRules) && $aData['rules'] = \FiltersSieve::cleanRules($mRules);
					$mVacation = $this->jsonParam('vacation', null);
					\is_array($mVacation) && $aData['vacation'] = \FiltersSieve::cleanVacation($mVacation);
				} catch (\InvalidArgumentException $oException) {
					return $this->jsonResponse(__FUNCTION__, array('error' => 'invalid', 'field' => $oException->getMessage()));
				}
				$mOn = $this->jsonParam('enabled', null);
				$bOff = null === $mOn ? $this->off($aData, $aState) : !$mOn;
				$mOwn = $this->jsonParam('own', null);
				\is_string($mOwn) && $sOwn = \str_replace(array("\r\n", "\r"), "\n", $mOwn);

				// the person's own script first (the main one includes it): the server checks it
				try {
					if ('' !== \trim($sOwn)) {
						$oClient->PutScript(\FiltersSieve::OWN, \str_replace("\n", "\r\n", $sOwn));
					} else if (isset($aState['list'][\FiltersSieve::OWN])) {
						$oClient->DeleteScript(\FiltersSieve::OWN);
					}
					$oClient->PutScript(\FiltersSieve::NAME,
						\FiltersSieve::script($oAccount->Email(), $aData['rules'], $aData['vacation'], '' !== \trim($sOwn), $bOff));
				} catch (\MailSo\Sieve\Exceptions\NegativeResponseException $oException) {
					return $this->jsonResponse(__FUNCTION__, array('error' => 'server', 'message' => $this->serverMessage($oException)));
				}
				// active only when switched on and with something to do: no script at all runs otherwise
				$bRun = !$bOff && \FiltersSieve::hasWork($aData['rules'], $aData['vacation'], $sOwn);
				if ($bRun) {
					empty($aState['list'][\FiltersSieve::NAME]) && $oClient->SetActiveScript(\FiltersSieve::NAME);
				} else if (\in_array(true, $aState['list'], true)) {
					$oClient->SetActiveScript('');
				}

				return $this->jsonResponse(__FUNCTION__, array(
					'rules' => $aData['rules'],
					'vacation' => $aData['vacation'],
					'active' => \FiltersSieve::active($aData['vacation']),
					'own' => '' !== \trim($sOwn) ? $sOwn : '',
					'ownFrom' => '',
					'off' => $bOff,
					'running' => $bRun
				));
			} finally {
				$oClient->Disconnect();
			}
		} catch (\Throwable $oException) {
			\error_log('Filters of ' . $oAccount->Email() . ': ' . $oException->getMessage());
			return $this->jsonResponse(__FUNCTION__, array('error' => 'sieve'));
		}
	}

	/** {own} → {ok} or {ok: false, message}: the server's own check of a script, nothing saved */
	public function JsonCheck()
	{
		$oAccount = $this->account();
		if (!$oAccount) {
			return $this->jsonResponse(__FUNCTION__, array('error' => 'no_sieve'));
		}
		try {
			$oClient = $this->sieve($oAccount);
			try {
				$sOwn = \str_replace(array("\r\n", "\r"), "\n", (string) $this->jsonParam('own', ''));
				'' === \trim($sOwn) || $oClient->CheckScript(\str_replace("\n", "\r\n", $sOwn));
				return $this->jsonResponse(__FUNCTION__, array('ok' => true));
			} catch (\MailSo\Sieve\Exceptions\NegativeResponseException $oException) {
				return $this->jsonResponse(__FUNCTION__, array('ok' => false, 'message' => $this->serverMessage($oException)));
			} finally {
				$oClient->Disconnect();
			}
		} catch (\Throwable $oException) {
			return $this->jsonResponse(__FUNCTION__, array('error' => 'sieve'));
		}
	}

	// ----------

	/** The open mailbox, when its domain has Sieve */
	private function account() : ?\RainLoop\Model\Account
	{
		try {
			$oAccount = \RainLoop\Api::Actions()->getAccountFromToken(false);
			return $oAccount && $oAccount->Domain()->SieveSettings()->enabled ? $oAccount : null;
		} catch (\Throwable $oException) {
			return null;
		}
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

	/**
	 * {list, main, own, ownFrom}: the scripts, the main one's text, the person's own script; when there is none yet,
	 * the one active before (another program's, SnappyMail's Filters page) is offered as theirs (ownFrom: its name)
	 */
	private function state(\MailSo\Sieve\SieveClient $oClient) : array
	{
		$aList = $oClient->ListScripts();
		$sMain = isset($aList[\FiltersSieve::NAME]) ? $oClient->GetScript(\FiltersSieve::NAME) : '';
		$sOwn = '';
		$sFrom = '';
		if (isset($aList[\FiltersSieve::OWN])) {
			$sOwn = $oClient->GetScript(\FiltersSieve::OWN);
		} else if ('' === $sMain || empty($aList[\FiltersSieve::NAME])) {
			foreach ($aList as $sName => $bActive) {
				if ($bActive && \FiltersSieve::NAME !== (string) $sName) {
					$sOwn = $oClient->GetScript((string) $sName);
					$sFrom = (string) $sName;
				}
			}
		}
		return array('list' => $aList, 'main' => $sMain, 'own' => \str_replace("\r\n", "\n", $sOwn), 'ownFrom' => $sFrom);
	}

	/**
	 * Switched off? As saved; before anything was saved here: off, unless another script was running (it goes on
	 * running, as "my-filters", rather than stopping on the first save)
	 */
	private function off(array $aData, array $aState) : bool
	{
		return null !== $aData['off'] ? $aData['off'] : ('' !== $aState['main'] ? false : '' === $aState['ownFrom']);
	}

	private function serverMessage(\Throwable $oException) : string
	{
		$sMessage = \method_exists($oException, 'getResponses') ? \implode("\n", (array) $oException->getResponses()) : '';
		return \trim($sMessage ?: $oException->getMessage());
	}
}
