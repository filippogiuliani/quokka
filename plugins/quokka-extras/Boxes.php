<?php
/**
 * Every mailbox of a person, read from their mail servers in the session (no index anywhere):
 *   - the column: each mailbox's folders, as a tree with the system ones first, and their unread counts;
 *   - merge: a mailbox folded into the main one (Settings → Accounts): its new emails copied into the main INBOX with
 *     the keyword "mailbox:<address>", checked there, and only then removed from it; on request the old ones too.
 *     Done while the main mailbox is open (each message list loaded, at most every MERGE_EVERY seconds): the emails
 *     wait in their own INBOX until then.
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
	const MERGE = 'quokka-merge';       // in the main mailbox's storage: {added address: {into, uidvalidity, since, old, …}}
	const MERGE_EVERY = 30;
	const MERGE_BATCH = 50;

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

	/** {unread: {address: n}, folders: {address: [...]}} of every mailbox of the person (one that fails is left out) */
	public static function column() : array
	{
		$aUnread = $aFolders = array();
		foreach (self::accounts() as $sEmail => $oAccount) {
			$oClient = null;
			$bOwn = false;
			try {
				[$oClient, $bOwn] = self::imap($oAccount);
				$aList = self::folders($oClient, self::chosen($oAccount));
				$aFolders[$sEmail] = $aList;
				foreach ($aList as $aFolder) {
					'inbox' === $aFolder['role'] && null !== $aFolder['unseen'] && $aUnread[$sEmail] = $aFolder['unseen'];
				}
			} catch (\Throwable $oException) {
				\error_log('Quokka: the folders of ' . $sEmail . ': ' . $oException->getMessage());
			} finally {
				$bOwn && $oClient && $oClient->Disconnect();
			}
		}
		return array('unread' => $aUnread, 'folders' => $aFolders);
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

	// ---------- merge ----------

	/** The keyword of the mailbox an email came from: an IMAP atom (no spaces, brackets, quotes…) */
	public static function keyword(string $sAccount) : string
	{
		return 'mailbox:' . \preg_replace('/[^a-z0-9@._+-]/', '-', \strtolower(\trim($sAccount)));
	}

	public static function mergeLoad(\RainLoop\Model\Account $oMain) : array
	{
		$sData = \RainLoop\Api::Actions()->StorageProvider()->Get($oMain, \RainLoop\Providers\Storage\Enumerations\StorageType::CONFIG, self::MERGE);
		$aData = $sData ? \json_decode($sData, true) : null;
		return \is_array($aData) ? $aData : array();
	}

	public static function mergeSave(\RainLoop\Model\Account $oMain, array $aData) : void
	{
		\RainLoop\Api::Actions()->StorageProvider()->Put($oMain, \RainLoop\Providers\Storage\Enumerations\StorageType::CONFIG,
			self::MERGE, \json_encode($aData));
	}

	/** {into, old, old_left, moved, error, started} as the page shows it */
	public static function mergeStatus(?array $aRow) : array
	{
		return $aRow ? array('into' => $aRow['into'], 'old' => !empty($aRow['old']), 'old_left' => (int) ($aRow['old_left'] ?? 0),
				'moved' => (int) ($aRow['moved'] ?? 0), 'error' => (string) ($aRow['error'] ?? ''), 'started' => isset($aRow['since']))
			: array('into' => '', 'old' => false, 'old_left' => 0, 'moved' => 0, 'error' => '', 'started' => false);
	}

	/** Each merged mailbox's round, from the main mailbox's session (at most every MERGE_EVERY seconds) */
	public static function mergeAll(bool $bNow = false) : void
	{
		$oActions = \RainLoop\Api::Actions();
		$oMain = $oActions->getMainAccountFromToken(false);
		if (!$oMain) {
			return;
		}
		$aData = self::mergeLoad($oMain);
		if (!$aData || (!$bNow && \time() - (int) ($aData['_at'] ?? 0) < self::MERGE_EVERY)) {
			return;
		}
		$aData['_at'] = \time();
		self::mergeSave($oMain, $aData);
		$aAccounts = self::accounts();
		foreach ($aData as $sAccount => &$aRow) {
			if ('_at' === $sAccount || !\is_array($aRow)) {
				continue;
			}
			if (!isset($aAccounts[$sAccount]) || \strcasecmp($aRow['into'], $oMain->Email())) {
				unset($aData[$sAccount]);           // not one of the person's mailboxes any more
				continue;
			}
			try {
				self::mergeOne($aAccounts[$sAccount], $oMain, $aRow);
				$aRow['error'] = '';
			} catch (\Throwable $oException) {
				$aRow['error'] = \mb_substr($oException->getMessage(), 0, 300);
				\error_log('Quokka: merging ' . $sAccount . ': ' . $oException->getMessage());
			}
		}
		unset($aRow);
		self::mergeSave($oMain, $aData);
	}

	/** One round: up to MERGE_BATCH emails of $oFrom's INBOX into $oInto's, only what is certainly there removed */
	private static function mergeOne(\RainLoop\Model\Account $oFrom, \RainLoop\Model\Account $oInto, array &$aRow) : void
	{
		[$oSrc, $bOwnSrc] = self::imap($oFrom);
		$oDst = null;
		$bOwnDst = false;
		try {
			$oInfo = $oSrc->FolderSelect('INBOX');
			$aPresent = \array_map('intval', $oSrc->MessageSearch('ALL', true));
			\sort($aPresent);
			if (!isset($aRow['since']) || (int) ($aRow['uidvalidity'] ?? 0) !== (int) $oInfo->UIDVALIDITY) {
				// just turned on (or the mailbox was rebuilt): what is there now is "old"
				$aRow['since'] = $aPresent ? \max($aPresent) : 0;
				$aRow['uidvalidity'] = (int) $oInfo->UIDVALIDITY;
			}
			$iSince = (int) $aRow['since'];
			$aNew = \array_values(\array_filter($aPresent, fn($u) => $u > $iSince));
			$aOld = \array_values(\array_filter($aPresent, fn($u) => $u <= $iSince));
			$aTodo = \array_slice($aNew, 0, self::MERGE_BATCH);
			if (!empty($aRow['old'])) {
				$aTodo = \array_merge($aTodo, \array_slice($aOld, 0, \max(0, self::MERGE_BATCH - \count($aTodo))));
			}
			$aDone = array();
			if ($aTodo) {
				[$oDst, $bOwnDst] = self::imap($oInto);
				$oDst->FolderSelect('INBOX');
				$sMark = self::keyword($oFrom->Email());
				foreach ($aTodo as $iUid) {
					if (self::copyOne($oSrc, $oDst, $iUid, $sMark)) {
						$aDone[] = $iUid;
					}
				}
				if ($aDone) {
					$oSrc->FolderSelect('INBOX');
					$oUids = new \MailSo\Imap\SequenceSet($aDone);
					$oSrc->MessageStoreFlag($oUids, array('\\Deleted'), \MailSo\Imap\Enumerations\StoreAction::ADD_FLAGS_SILENT);
					$oSrc->FolderExpunge($oUids);
				}
			}
			$iLeft = \count(\array_diff($aOld, $aDone));
			$aRow['old'] = $iLeft ? !empty($aRow['old']) : false;
			$aRow['old_left'] = $iLeft;
			$aRow['moved'] = (int) ($aRow['moved'] ?? 0) + \count($aDone);
		} finally {
			$bOwnSrc && $oSrc->Disconnect();
			$bOwnDst && $oDst && $oDst->Disconnect();
		}
	}

	/** One email of $oSrc's INBOX (selected) into $oDst's INBOX: true when it is there (so it can go from $oSrc) */
	private static function copyOne(\MailSo\Imap\ImapClient $oSrc, \MailSo\Imap\ImapClient $oDst, int $iUid, string $sMark) : bool
	{
		$oSrc->FolderSelect('INBOX');
		$aResponses = $oSrc->Fetch(array('UID', 'FLAGS', 'INTERNALDATE', 'BODY.PEEK[]'), (string) $iUid, true);
		if (!$aResponses) {
			return false;
		}
		$oResponse = $aResponses[0];
		$sRaw = (string) $oResponse->GetFetchValue('BODY[]');
		$aFlags = (array) ($oResponse->GetFetchValue('FLAGS') ?: array());
		$sDate = (string) $oResponse->GetFetchValue('INTERNALDATE');
		$sId = \preg_match('/^Message-ID:\s*(<[^<>\s"\\\\]{1,500}>)/im', (string) \strstr($sRaw . "\r\n\r\n", "\r\n\r\n", true), $m) ? $m[1] : '';
		$oDst->FolderSelect('INBOX');
		if ('' !== $sId && $oDst->MessageSearch('HEADER Message-ID ' . $oDst->EscapeString($sId), true)) {
			return true;                                // already there (sent to both, or a round cut short)
		}
		$aKeep = \array_values(\array_filter($aFlags, fn($f) => \in_array(\strtolower($f), array('\\seen', '\\answered', '\\flagged', '\\draft'), true)
			|| '\\' !== $f[0]));
		foreach (array(\array_merge($aKeep, array($sMark)), \array_values(\array_filter($aKeep, fn($f) => '\\' === $f[0]))) as $aTry) {
			// a server that keeps no keywords of its own refuses them: then only the usual flags
			try {
				$rStream = \fopen('php://memory', 'r+');
				\fwrite($rStream, $sRaw);
				\rewind($rStream);
				$oDst->MessageAppendStream('INBOX', $rStream, \strlen($sRaw), $aTry, $sDate ? \strtotime($sDate) : 0);
				\fclose($rStream);
				return '' === $sId || (bool) $oDst->MessageSearch('HEADER Message-ID ' . $oDst->EscapeString($sId), true);
			} catch (\Throwable $oException) {
				\error_log('Quokka: append refused (' . $oException->getMessage() . '), trying with fewer flags');
			}
		}
		return false;
	}
}
