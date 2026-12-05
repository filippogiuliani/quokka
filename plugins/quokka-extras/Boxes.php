<?php
/**
 * The person's mailbox, read from the mail server (no index anywhere): its folders as a tree with the system ones
 * first (Later.php's «Da fare»), and, without a session, through the mail server's master user (the timer, Wombat).
 */
class QuokkaBoxes
{
	const ROLE_ORDER = array('inbox', 'sent', 'drafts', 'junk', 'trash', 'archive');
	const ROLE_NAMES = array(
		'sent' => array('sent', 'sent items', 'sent messages', 'sent mail', 'inviata', 'inviate', 'posta inviata', 'inviati',
			'elementi inviati', 'messaggi inviati', 'inbox.sent', 'inbox.inviata', 'inbox.posta inviata'),
		'drafts' => array('drafts', 'draft', 'bozze', 'bozza', 'inbox.drafts', 'inbox.bozze'),
		'junk' => array('junk', 'spam', 'posta indesiderata', 'indesiderata', 'junk e-mail', 'junk email', 'bulk mail',
			'inbox.spam', 'inbox.junk'),
		'trash' => array('trash', 'cestino', 'deleted', 'deleted items', 'deleted messages', 'bin', 'posta eliminata',
			'elementi eliminati', 'inbox.trash', 'inbox.cestino'),
		'archive' => array('archive', 'archives', 'archivio', 'inbox.archive', 'inbox.archivio')
	);
	const FOLDERS_MAX = 300;

	// ---------- the person's mailboxes ----------

	/** {address: account}: the main one, then the added ones */
	public static function accounts() : array
	{
		$oActions = \RainLoop\Api::Actions();
		$oMain = $oActions->getMainAccountFromToken(false);
		if (!$oMain) {
			return array();
		}
		$aOut = array($oMain->Email() => $oMain);
		foreach ($oActions->GetAccounts($oMain) as $sKey => $aAccount) {
			if (!isset($aOut[$sKey])) {
				$oAccount = \RainLoop\Model\AdditionalAccount::NewInstanceFromTokenArray($oActions, $aAccount);
				$oAccount && $aOut[$oAccount->Email()] = $oAccount;
			}
		}
		return $aOut;
	}

	/** A signed-in IMAP client of that mailbox: the session's own when it is the open one, else a new one (close it) */
	public static function imap(\RainLoop\Model\Account $oAccount) : array
	{
		$oActions = \RainLoop\Api::Actions();
		$oOpen = $oActions->getAccountFromToken(false);
		if ($oOpen && $oOpen->Email() === $oAccount->Email()) {
			$oClient = $oActions->ImapClient();
			$oClient->IsLoggined() || $oAccount->ImapConnectAndLogin($oActions->Plugins(), $oClient, $oActions->Config());
			return array($oClient, false);
		}
		$oClient = new \MailSo\Imap\ImapClient();
		$oClient->SetLogger($oActions->Logger());
		$oAccount->ImapConnectAndLogin($oActions->Plugins(), $oClient, $oActions->Config());
		return array($oClient, true);
	}

	// ---------- the column ----------

	/**
	 * [{name (as people read it), delim, role, unseen (null: not known), selectable}] of a mailbox: INBOX and the
	 * system folders first, then the others as a tree. Only the subscribed ones (all, if the server keeps no
	 * subscriptions), and the parents they need. $aChosen: {role: folder} the person chose for that mailbox.
	 */
	public static function folders(\MailSo\Imap\ImapClient $oClient, array $aChosen = array()) : array
	{
		$aAll = array();
		$bSubscriptions = false;
		foreach ($oClient->FolderList('', '*', false, true) as $oFolder) {
			$aAll[$oFolder->FullName] = $oFolder;
			$bSubscriptions = $bSubscriptions || $oFolder->IsSubscribed();
		}
		// the roles: as chosen, else as the server says (RFC 6154), else by the usual names
		$aRoleOf = array();
		foreach (self::ROLE_NAMES as $sRole => $aNames) {
			$sName = (string) ($aChosen[$sRole] ?? '');
			if ('' === $sName || !isset($aAll[$sName])) {
				$sName = '';
				foreach ($aAll as $sFull => $oFolder) {
					if ($oFolder->Selectable() && $sRole === $oFolder->Role()) {
						$sName = $sFull;
						break;
					}
				}
			}
			if ('' === $sName) {
				foreach ($aAll as $sFull => $oFolder) {
					if ($oFolder->Selectable() && \in_array(\mb_strtolower($sFull), $aNames, true)) {
						$sName = $sFull;
						break;
					}
				}
			}
			'' === $sName || isset($aRoleOf[$sName]) || $aRoleOf[$sName] = $sRole;
		}
		$aBy = array();
		$aKeep = array('INBOX' => true);
		foreach ($aAll as $sFull => $oFolder) {
			$sName = 'INBOX' === \strtoupper($sFull) ? 'INBOX' : $sFull;
			$sRole = 'INBOX' === $sName ? 'inbox' : ($aRoleOf[$sFull] ?? '');
			$aBy[$sName] = array('name' => $sName, 'delim' => (string) $oFolder->Delimiter(), 'role' => $sRole,
				'unseen' => $oFolder->Selectable() && null !== $oFolder->UNSEEN ? (int) $oFolder->UNSEEN : null,
				'selectable' => $oFolder->Selectable());
			if ($sRole || ($oFolder->Selectable() && (!$bSubscriptions || $oFolder->IsSubscribed()))) {
				$aKeep[$sName] = true;
			}
		}
		foreach (\array_keys($aKeep) as $sName) {          // the parents a kept folder needs, even if not subscribed
			$sDelim = $aBy[$sName]['delim'] ?? '';
			$aParts = '' !== $sDelim ? \explode($sDelim, $sName) : array($sName);
			for ($i = 1; $i < \count($aParts); $i++) {
				$sParent = \implode($sDelim, \array_slice($aParts, 0, $i));
				$aBy[$sParent] = $aBy[$sParent] ?? array('name' => $sParent, 'delim' => $sDelim, 'role' => '', 'unseen' => null, 'selectable' => false);
				$aKeep[$sParent] = true;
			}
		}
		$aBy['INBOX'] = ($aBy['INBOX'] ?? array('name' => 'INBOX', 'delim' => '', 'unseen' => null, 'selectable' => true)) + array('role' => 'inbox');
		$aBy['INBOX']['role'] = 'inbox';
		$aOut = \array_values(\array_intersect_key($aBy, $aKeep));
		$fKey = function (array $a) : array {
			$i = \array_search($a['role'], self::ROLE_ORDER, true);
			return false !== $i ? array(0, $i, '') : array(1, 0, \mb_strtolower('' !== $a['delim'] ? \str_replace($a['delim'], "\x01", $a['name']) : $a['name']));
		};
		\usort($aOut, fn($a, $b) => $fKey($a) <=> $fKey($b));
		$aOut = \array_slice($aOut, 0, self::FOLDERS_MAX);
		// a server without LIST-STATUS: INBOX's count at least
		foreach ($aOut as &$aFolder) {
			if ('inbox' === $aFolder['role'] && null === $aFolder['unseen']) {
				try {
					$aFolder['unseen'] = (int) $oClient->FolderStatus('INBOX')->UNSEEN;
				} catch (\Throwable $oException) {
				}
			}
		}
		return $aOut;
	}

	/** The system folders the person chose for that mailbox: {role: folder} */
	public static function chosen(\RainLoop\Model\Account $oAccount) : array
	{
		$oSettings = \RainLoop\Api::Actions()->SettingsProvider(true)->Load($oAccount);
		$aOut = array();
		foreach (array('sent' => 'SentFolder', 'drafts' => 'DraftsFolder', 'junk' => 'JunkFolder',
			'trash' => 'TrashFolder', 'archive' => 'ArchiveFolder') as $sRole => $sConf) {
			$sName = (string) $oSettings->GetConf($sConf, '');
			'' === $sName || '__UNUSE__' === $sName || $aOut[$sRole] = $sName;
		}
		return $aOut;
	}

	// ---------- without a session: the mail server's master user ----------

	/** IMAP_MASTER_USER and IMAP_MASTER_PASSWORD: Dovecot's master user ("address*master"), for what runs with nobody signed in */
	public static function master() : ?array
	{
		$sUser = \trim((string) \getenv('IMAP_MASTER_USER'));
		$sPass = (string) \getenv('IMAP_MASTER_PASSWORD');
		return '' !== $sUser && '' !== $sPass ? array($sUser, $sPass) : null;
	}

	/** A signed-in IMAP client of a mailbox through the master user (its domain's IMAP server); close it */
	public static function masterImap(string $sEmail) : \MailSo\Imap\ImapClient
	{
		[$sUser, $sPass] = self::master() ?? array('', '');
		if ('' === $sUser) {
			throw new \RuntimeException('IMAP_MASTER_USER and IMAP_MASTER_PASSWORD are not set');
		}
		$oActions = \RainLoop\Api::Actions();
		$oDomain = $oActions->DomainProvider()->Load(\MailSo\Base\Utils::getEmailAddressDomain($sEmail), true);
		if (!$oDomain) {
			throw new \RuntimeException('no domain for ' . $sEmail);
		}
		$oSettings = $oDomain->ImapSettings();
		$oSettings->username = $sEmail . '*' . $sUser;
		$oSettings->passphrase = new \SnappyMail\SensitiveString($sPass);
		$oClient = new \MailSo\Imap\ImapClient();
		$oClient->SetLogger($oActions->Logger());
		$oClient->Settings = $oSettings;
		$oClient->Connect($oSettings);
		$oClient->Login($oSettings);
		return $oClient;
	}

	/** {address: unread in INBOX} of these mailboxes (one that fails is left out) */
	public static function unread(array $aEmails) : array
	{
		$aOut = array();
		foreach ($aEmails as $sEmail) {
			try {
				$oClient = self::masterImap($sEmail);
				try {
					$aOut[$sEmail] = (int) $oClient->FolderStatus('INBOX')->UNSEEN;
				} finally {
					$oClient->Disconnect();
				}
			} catch (\Throwable $oException) {
				\error_log('Quokka: the unread of ' . $sEmail . ': ' . $oException->getMessage());
			}
		}
		return $aOut;
	}
}
