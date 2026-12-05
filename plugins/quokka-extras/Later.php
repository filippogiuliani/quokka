<?php
/**
 * Snooze, scheduled sending and the due dates of "Da fare", without a service of their own.
 *
 * Snooze is plugins/snooze's (upstream): the email gets Snoozed_<time> and goes to its folder ("Posticipate" here,
 * see SnoozeFolder in index.php); it comes back when a message list loads. Here: also with Quokka closed (the timer).
 *
 * Scheduled sending: Quokka saves the email (as a draft: Bcc and attachments included) in "Programmate" ("Scheduled")
 * and says when, and from which of the person's mailboxes. At that time it is sent through that mailbox's SMTP server,
 * a copy goes to its Sent folder and it leaves "Programmate". Deleting it from "Programmate" before then is cancelling
 * it. After MAX_TRIES failed sends it is left there, starred. Once it went out it is never sent again.
 *
 * To do: a starred email is something to do; IMAP has no due date, so they are kept here; on the due day at
 * REMIND_HOUR the devices of that mailbox get a notification (plugins/push-notifications).
 *
 * Who does it when: the session of the mailbox (each message list, at most every RUN_EVERY seconds), and the timer
 * (.docker/quokka/timer.sh, every minute, ?QuokkaTimer) for every mailbox through the mail server's master user
 * (IMAP_MASTER_USER, Boxes.php): without it, only while the mailbox is open in Quokka.
 *
 * Kept per mailbox in APP_PRIVATE_DATA/quokka-later/<sha1 of the address>.json; emails are found again by their
 * Message-ID (uids change when an email moves).
 */
class QuokkaLater
{
	const FOLDERS = array('snooze' => array('Posticipate', 'Snoozed'), 'schedule' => array('Programmate', 'Scheduled'));
	const MAX_TRIES = 5;
	const MAX_UIDS = 200;
	const GIVE_UP_DAYS = 7;         // a snoozed email that cannot come back for this long is forgotten
	const RUN_EVERY = 30;
	const REMIND_HOUR = 9;
	const PER_FOLDER = 200;         // "Da fare": the newest starred emails of each folder
	const TEXT_BYTES = 4000;
	const TEXTS = array('it' => array('title' => 'Da fare oggi', 'more' => 'e altre %d cose da fare'),
		'en' => array('title' => 'To do today', 'more' => 'and %d more things to do'));

	// ---------- what is kept, per mailbox ----------

	private static function dir() : string
	{
		$sDir = APP_PRIVATE_DATA . 'quokka-later/';
		\is_dir($sDir) || \mkdir($sDir, 0700, true);
		return $sDir;
	}

	private static function file(string $sEmail) : string
	{
		return self::dir() . \sha1(\strtolower(\trim($sEmail))) . '.json';
	}

	/** $fChange(array &$aData) on the mailbox's data, under a lock; returns what it returned */
	public static function change(string $sEmail, callable $fChange)
	{
		$rFile = \fopen(self::file($sEmail), 'c+');
		\flock($rFile, LOCK_EX);
		try {
			$aData = \json_decode((string) \stream_get_contents($rFile), true);
			$aData = (\is_array($aData) ? $aData : array()) + array('email' => $sEmail, 'snoozed' => array(), 'snooze' => array(),
				'scheduled' => array(), 'tasks' => array(), 'at' => 0);
			$mResult = $fChange($aData);
			\ftruncate($rFile, 0);
			\rewind($rFile);
			\fwrite($rFile, \json_encode($aData));
			\fflush($rFile);
			return $mResult;
		} finally {
			\flock($rFile, LOCK_UN);
			\fclose($rFile);
		}
	}

	public static function read(string $sEmail) : array
	{
		$sData = \is_file(self::file($sEmail)) ? (string) \file_get_contents(self::file($sEmail)) : '';
		$aData = $sData ? \json_decode($sData, true) : null;
		return (\is_array($aData) ? $aData : array()) + array('email' => $sEmail, 'snoozed' => array(), 'snooze' => array(),
			'scheduled' => array(), 'tasks' => array(), 'at' => 0);
	}

	/** An ISO time with its zone → unix time, 0 when it is not one */
	public static function when(string $sValue) : int
	{
		$sValue = \trim($sValue);
		if (!\preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d(:\d\d(\.\d+)?)?(Z|[+-]\d\d:?\d\d)$/', $sValue)) {
			return 0;
		}
		$iTime = \strtotime($sValue);
		return false === $iTime ? 0 : $iTime;
	}

	/** Now in the container's time zone (TZ, as people read the day and the hour), else the server's */
	public static function now() : \DateTimeImmutable
	{
		try {
			$oZone = new \DateTimeZone((string) \getenv('TZ') ?: \date_default_timezone_get());
		} catch (\Throwable $oException) {
			$oZone = new \DateTimeZone(\date_default_timezone_get());
		}
		return new \DateTimeImmutable('now', $oZone);
	}

	private static function iso(int $iTime) : string
	{
		return \gmdate('Y-m-d\TH:i:s\Z', $iTime);
	}

	// ---------- IMAP ----------

	/** The mailbox's snooze or schedule folder (its full name), made and subscribed when missing ('' when not and !$bCreate) */
	public static function folder(\MailSo\Imap\ImapClient $oImap, string $sKind, string $sLang = 'it', bool $bCreate = true) : string
	{
		$aNames = \array_map('mb_strtolower', self::FOLDERS[$sKind]);
		foreach ($oImap->FolderList('', '*') as $oFolder) {
			$aParts = \preg_split('/[.\/]/', $oFolder->FullName);
			if ($oFolder->Selectable() && \in_array(\mb_strtolower((string) \end($aParts)), $aNames, true)) {
				return $oFolder->FullName;
			}
		}
		if (!$bCreate) {
			return '';
		}
		$sName = self::FOLDERS[$sKind]['en' === $sLang ? 1 : 0];
		try {
			$oNamespaces = $oImap->GetNamespaces();
			$sName = ($oNamespaces ? $oNamespaces->GetPersonalPrefix() : '') . $sName;
		} catch (\Throwable $oException) {
		}
		try {
			$oImap->FolderCreate($sName);
		} catch (\Throwable $oException) {
			// already there (made meanwhile): fine
		}
		try {
			$oImap->FolderSubscribe($sName);
		} catch (\Throwable $oException) {
		}
		return $sName;
	}

	/** {uid: Message-ID} of these emails of the selected folder */
	public static function messageIds(\MailSo\Imap\ImapClient $oImap, array $aUids) : array
	{
		$aOut = array();
		if (!$aUids) {
			return $aOut;
		}
		foreach ($oImap->Fetch(array('UID', 'BODY.PEEK[HEADER.FIELDS (MESSAGE-ID)]'), \implode(',', $aUids), true) as $oResponse) {
			$sHead = (string) $oResponse->GetFetchValue('BODY[HEADER.FIELDS (MESSAGE-ID)]');
			if (\preg_match('/^message-id:\s*(<[^>\r\n]+>)/im', $sHead, $m)) {
				$aOut[(int) $oResponse->GetFetchValue('UID')] = $m[1];
			}
		}
		return $aOut;
	}

	/** The uid of the email with this Message-ID in the selected folder, 0 when it is not there */
	public static function find(\MailSo\Imap\ImapClient $oImap, string $sId) : int
	{
		$aUids = $oImap->MessageSearch('HEADER Message-ID ' . $oImap->EscapeString(\str_replace(array('\\', '"'), '', $sId)), true);
		return $aUids ? (int) \max($aUids) : 0;
	}

	// ---------- snooze ----------
	// plugins/snooze (upstream) puts Snoozed_<unix time> on an email and moves it to its folder; it brings it back when a
	// message list loads. Here it comes back with Quokka closed too: the timer, through the master user, does the same.

	/** plugins/snooze put something in $sFolder until $iUntil: that folder is looked at then */
	public static function noteSnooze(string $sEmail, string $sFolder, int $iUntil) : void
	{
		'' === $sFolder || self::change($sEmail, function (array &$aData) use ($sFolder, $iUntil) {
			$iNext = (int) ($aData['snooze'][$sFolder] ?? 0);
			$aData['snooze'][$sFolder] = $iNext ? \min($iNext, $iUntil) : $iUntil;
		});
	}

	/** Something to bring back now (or a snooze from before plugins/snooze, to turn into one) */
	public static function snoozeDue(array $aData) : bool
	{
		return !empty($aData['snoozed']) || (bool) \array_filter((array) ($aData['snooze'] ?? array()), fn($i) => (int) $i <= \time());
	}

	/** As plugins/snooze does: the due emails back to INBOX, unread, with "Snoozed" (came back). Returns how many */
	public static function wake(\MailSo\Imap\ImapClient $oImap, string $sEmail) : int
	{
		self::fromBefore($oImap, $sEmail);
		$aRead = (array) (self::read($sEmail)['snooze'] ?? array());
		$aNext = array();
		$iBack = 0;
		foreach ($aRead as $sFolder => $iNext) {
			$sFolder = (string) $sFolder;
			if ((int) $iNext > \time()) {
				continue;
			}
			$aNext[$sFolder] = 0;
			try {
				$oInfo = $oImap->FolderSelect($sFolder);
				$aDue = array();
				if ($oInfo->MESSAGES) {
					foreach ($oImap->Fetch(array('UID', 'FLAGS'), '1:*', false) as $oResponse) {
						foreach ((array) ($oResponse->GetFetchValue('FLAGS') ?: array()) as $sFlag) {
							if (\preg_match('/^snoozed_(\d+)$/i', $sFlag, $m)) {
								if ((int) $m[1] <= \time()) {
									$aDue[$sFlag][] = (int) $oResponse->GetFetchValue('UID');
								} else {
									$aNext[$sFolder] = $aNext[$sFolder] ? \min($aNext[$sFolder], (int) $m[1]) : (int) $m[1];
								}
							}
						}
					}
				}
				foreach ($aDue as $sFlag => $aUids) {
					$oUids = new \MailSo\Imap\SequenceSet($aUids);
					$oImap->MessageStoreFlag($oUids, array($sFlag, '\\Seen'), \MailSo\Imap\Enumerations\StoreAction::REMOVE_FLAGS_SILENT);
					$oImap->MessageStoreFlag($oUids, array('Snoozed'), \MailSo\Imap\Enumerations\StoreAction::ADD_FLAGS_SILENT);
					$oImap->MessageMove($sFolder, 'INBOX', $oUids);
					$iBack += \count($aUids);
				}
			} catch (\Throwable $oException) {
				\error_log("Quokka: snoozed emails of {$sEmail} in {$sFolder} could not come back (tried again): " . $oException->getMessage());
				$aNext[$sFolder] = \time() + 300;
			}
		}
		$aNext && self::change($sEmail, function (array &$aData) use ($aRead, $aNext) {
			foreach ($aNext as $sFolder => $iNext) {
				$iNow = (int) ($aData['snooze'][$sFolder] ?? 0);
				if ($iNow && $iNow !== (int) $aRead[$sFolder]) {
					$iNext = $iNext ? \min($iNext, $iNow) : $iNow;          // snoozed again meanwhile
				}
				if ($iNext) {
					$aData['snooze'][$sFolder] = $iNext;
				} else {
					unset($aData['snooze'][$sFolder]);
				}
			}
		});
		return $iBack;
	}

	/** Emails snoozed before plugins/snooze (kept by Message-ID): given its keyword, so from now on they are its */
	private static function fromBefore(\MailSo\Imap\ImapClient $oImap, string $sEmail) : void
	{
		$aOld = self::read($sEmail)['snoozed'];
		if (!$aOld) {
			return;
		}
		$aDone = array();
		foreach ($aOld as $sId => $aRow) {
			$sId = (string) $sId;
			$iUntil = \max(\time(), (int) $aRow['until']);
			try {
				$oImap->FolderSelect($aRow['folder']);
				$iUid = self::find($oImap, $sId);
				$iUid && $oImap->MessageStoreFlag(new \MailSo\Imap\SequenceSet(array($iUid)), array('Snoozed_' . $iUntil),
					\MailSo\Imap\Enumerations\StoreAction::ADD_FLAGS_SILENT);
				$iUid && self::noteSnooze($sEmail, $aRow['folder'], $iUntil);
				$aDone[] = $sId;                    // or taken out of the folder by hand: nothing to do
			} catch (\Throwable $oException) {
				\error_log("Quokka: a snoozed email of {$sEmail} could not be handed to plugins/snooze: " . $oException->getMessage());
				(int) $aRow['until'] < \time() - self::GIVE_UP_DAYS * 86400 && $aDone[] = $sId;
			}
		}
		$aDone && self::change($sEmail, function (array &$aData) use ($aDone) {
			foreach ($aDone as $sId) {
				unset($aData['snoozed'][$sId]);
			}
		});
	}

	// ---------- scheduled sending ----------

	/** {folder}: where this mailbox keeps the emails to send later (made when missing) */
	public static function scheduleFolder(\MailSo\Imap\ImapClient $oImap, string $sLang) : array
	{
		return array('folder' => self::folder($oImap, 'schedule', $sLang));
	}

	/** The email saved in $sFolder ($iUid) of $sEmail's mailbox goes at $iAt from $sFrom */
	public static function schedule(\MailSo\Imap\ImapClient $oImap, string $sEmail, string $sFrom, string $sFolder, int $iUid, int $iAt) : array
	{
		if (!$iAt || '' === $sFolder || $iUid < 1) {
			return array('error' => 'invalid');
		}
		$oImap->FolderSelect($sFolder);
		$sId = self::messageIds($oImap, array($iUid))[$iUid] ?? '';
		if ('' === $sId) {
			return array('error' => 'no_message_id');
		}
		self::change($sEmail, function (array &$aData) use ($sId, $sFolder, $sFrom, $iAt) {
			$aData['scheduled'][$sId] = array('folder' => $sFolder, 'from' => $sFrom, 'at' => $iAt, 'tries' => 0,
				'failed' => false, 'sent' => false);
		});
		return array('ok' => true);
	}

	/** {emails [{message_id, at, from, failed}]} */
	public static function scheduled(string $sEmail) : array
	{
		$aOut = array();
		foreach (self::read($sEmail)['scheduled'] as $sId => $aRow) {
			empty($aRow['sent']) && $aOut[] = array('message_id' => (string) $sId, 'at' => self::iso((int) $aRow['at']),
				'from' => $aRow['from'], 'failed' => !empty($aRow['failed']));
		}
		\usort($aOut, fn($a, $b) => \strcmp($a['at'], $b['at']));
		return array('emails' => $aOut);
	}

	/**
	 * The scheduled emails saved in this mailbox whose time came: sent. $fSmtp(string $sFrom): a signed-in SMTP client
	 * of that mailbox; $fImapOf(string $sFrom): an IMAP client of it for the copy in Sent ([client, close it?]).
	 * Once the server took an email it is marked sent at once: it never goes out twice.
	 */
	public static function sendDue(\MailSo\Imap\ImapClient $oImap, string $sEmail, callable $fSmtp, callable $fImapOf) : int
	{
		$aRows = self::read($sEmail)['scheduled'];
		$iSent = 0;
		foreach ($aRows as $sId => $aRow) {
			$sId = (string) $sId;
			if (!empty($aRow['sent'])) {
				self::takeOut($oImap, $sEmail, $sId, $aRow['folder']);
				continue;
			}
			if (!empty($aRow['failed']) || (int) $aRow['at'] > \time()) {
				continue;
			}
			try {
				$oImap->FolderSelect($aRow['folder']);
				$iUid = self::find($oImap, $sId);
				if (!$iUid) {                       // deleted (cancelled) or moved away: nothing to send
					self::change($sEmail, function (array &$aData) use ($sId) { unset($aData['scheduled'][$sId]); });
					continue;
				}
				$aFetch = $oImap->Fetch(array('UID', 'BODY.PEEK[]'), (string) $iUid, true);
				$sRaw = $aFetch ? (string) $aFetch[0]->GetFetchValue('BODY[]') : '';
				if ('' === $sRaw) {
					throw new \RuntimeException('fetch');
				}
				[$sMessage, $aRcpt, $sMailFrom] = self::outgoing($sRaw);
				if (!$aRcpt) {
					throw new \RuntimeException('no recipients');
				}
				$oSmtp = $fSmtp($aRow['from']);
				try {
					$oSmtp->MailFrom($sMailFrom ?: $aRow['from'], \strlen($sMessage));
					foreach ($aRcpt as $sTo) {
						$oSmtp->Rcpt($sTo);
					}
					$oSmtp->Data($sMessage);
				} finally {
					try {
						$oSmtp->Disconnect();           // QUIT, then the connection closed
					} catch (\Throwable $oException) {
					}
				}
			} catch (\Throwable $oException) {
				\error_log("Quokka: a scheduled email of {$sEmail}: " . $oException->getMessage());
				$bFailed = (int) ($aRow['tries'] ?? 0) + 1 >= self::MAX_TRIES;
				self::change($sEmail, function (array &$aData) use ($sId, $bFailed) {
					if (isset($aData['scheduled'][$sId])) {
						$aData['scheduled'][$sId]['tries'] = (int) ($aData['scheduled'][$sId]['tries'] ?? 0) + 1;
						$aData['scheduled'][$sId]['failed'] = $bFailed;
					}
				});
				if ($bFailed && !empty($iUid)) {    // left in the folder, starred: it was not sent
					try {
						$oImap->MessageStoreFlag(new \MailSo\Imap\SequenceSet(array($iUid)), array('\\Flagged'),
							\MailSo\Imap\Enumerations\StoreAction::ADD_FLAGS_SILENT);
					} catch (\Throwable $oException) {
					}
				}
				continue;
			}
			// it went out: from here on nothing sends it again
			self::change($sEmail, function (array &$aData) use ($sId) {
				isset($aData['scheduled'][$sId]) && $aData['scheduled'][$sId]['sent'] = true;
			});
			$iSent++;
			self::toSent($sMessage, $aRow['from'], $sEmail, $oImap, $fImapOf);
			self::takeOut($oImap, $sEmail, $sId, $aRow['folder']);
		}
		return $iSent;
	}

	/** A sent email out of the schedule folder; when it fails it stays marked sent and the next round tries again */
	private static function takeOut(\MailSo\Imap\ImapClient $oImap, string $sEmail, string $sId, string $sFolder) : void
	{
		try {
			$oImap->FolderSelect($sFolder);
			$iUid = self::find($oImap, $sId);
			if ($iUid) {
				$oUids = new \MailSo\Imap\SequenceSet(array($iUid));
				$oImap->MessageStoreFlag($oUids, array('\\Deleted'), \MailSo\Imap\Enumerations\StoreAction::ADD_FLAGS_SILENT);
				$oImap->FolderExpunge($oUids);
			}
			self::change($sEmail, function (array &$aData) use ($sId) { unset($aData['scheduled'][$sId]); });
		} catch (\Throwable $oException) {
			\error_log("Quokka: a sent scheduled email of {$sEmail} could not leave the folder (tried again): " . $oException->getMessage());
		}
	}

	/** A copy of what was sent in the Sent folder of the mailbox it left from (failing here never resends it) */
	private static function toSent(string $sMessage, string $sFrom, string $sEmail, \MailSo\Imap\ImapClient $oImap, callable $fImapOf) : void
	{
		$bOwn = false;
		$oClient = null;
		try {
			[$oClient, $bOwn] = 0 === \strcasecmp($sFrom, $sEmail) ? array($oImap, false) : $fImapOf($sFrom);
			$sSent = '';
			foreach ($oClient->FolderList('', '*') as $oFolder) {
				if ('sent' === $oFolder->Role()) {
					$sSent = $oFolder->FullName;
					break;
				}
				if (!$sSent && $oFolder->Selectable() && \in_array(\mb_strtolower($oFolder->FullName), \QuokkaBoxes::ROLE_NAMES['sent'], true)) {
					$sSent = $oFolder->FullName;
				}
			}
			if ($sSent) {
				$rStream = \fopen('php://memory', 'r+');
				\fwrite($rStream, $sMessage);
				\rewind($rStream);
				$oClient->MessageAppendStream($sSent, $rStream, \strlen($sMessage), array('\\Seen'));
				\fclose($rStream);
			}
		} catch (\Throwable $oException) {
			\error_log("Quokka: copy in Sent of {$sFrom}: " . $oException->getMessage());
		} finally {
			$bOwn && $oClient && $oClient->Disconnect();
		}
	}

	/** A saved draft → [the message to send, its recipients, the From address]: no Bcc, no draft headers, today's date */
	public static function outgoing(string $sRaw) : array
	{
		$sRaw = \preg_replace('/\r?\n/', "\r\n", $sRaw);
		$iCut = \strpos($sRaw, "\r\n\r\n");
		$sHead = false === $iCut ? $sRaw : \substr($sRaw, 0, $iCut);
		$sBody = false === $iCut ? '' : \substr($sRaw, $iCut + 4);
		$aLines = \preg_split('/\r\n(?![ \t])/', $sHead);
		$aKeep = $aRcpt = array();
		$sFrom = '';
		foreach ($aLines as $sLine) {
			$sName = \strtolower(\trim((string) \strstr($sLine, ':', true)));
			$sValue = \trim((string) \substr((string) \strstr($sLine, ':'), 1));
			if (\in_array($sName, array('to', 'cc', 'bcc'), true)) {
				foreach (new \MailSo\Mime\EmailCollection(\MailSo\Base\Utils::DecodeHeaderValue($sValue)) as $oAddress) {
					$sAddress = $oAddress->GetEmail(true);
					\str_contains($sAddress, '@') && !\in_array(\strtolower($sAddress), \array_map('strtolower', $aRcpt), true) && $aRcpt[] = $sAddress;
				}
			}
			if ('from' === $sName) {
				try {
					$sFrom = \MailSo\Mime\Email::Parse(\MailSo\Base\Utils::DecodeHeaderValue($sValue))->GetEmail(true);
				} catch (\Throwable $oException) {
				}
			}
			\in_array($sName, array('bcc', 'x-draft-info', 'date'), true) || $aKeep[] = $sLine;
		}
		$aKeep[] = 'Date: ' . \date('r');
		return array(\implode("\r\n", $aKeep) . "\r\n\r\n" . $sBody, $aRcpt, $sFrom);
	}

	// ---------- to do ----------

	/** How a due date finds its email: the Message-ID, else (an email without one) its folder and uid */
	public static function taskKey(string $sId, string $sFolder, int $iUid) : string
	{
		return '' !== $sId ? $sId : "uid:{$sFolder}:{$iUid}";
	}

	/** [rows] of the starred emails of every folder of this mailbox (not trash and junk) */
	public static function starred(\MailSo\Imap\ImapClient $oImap, array $aChosen) : array
	{
		$aRows = array();
		$aSkip = $aRoles = array();
		foreach (\QuokkaBoxes::folders($oImap, $aChosen) as $aFolder) {
			\in_array($aFolder['role'], array('trash', 'junk'), true) && $aSkip[$aFolder['name']] = true;
			$aRoles[$aFolder['name']] = $aFolder['role'];
		}
		foreach ($oImap->FolderList('', '*') as $oFolder) {
			$sName = 'INBOX' === \strtoupper($oFolder->FullName) ? 'INBOX' : $oFolder->FullName;
			$sRole = $aRoles[$sName] ?? ('INBOX' === $sName ? 'inbox' : '');
			if (!$oFolder->Selectable() || isset($aSkip[$sName]) || \in_array($oFolder->Role(), array('trash', 'junk'), true)) {
				continue;
			}
			try {
				$oImap->FolderExamine($oFolder->FullName);
				$aUids = \array_map('intval', $oImap->MessageSearch('FLAGGED', true));
			} catch (\Throwable $oException) {
				continue;
			}
			\sort($aUids);
			$aUids = \array_slice($aUids, -self::PER_FOLDER);
			if (!$aUids) {
				continue;
			}
			$sText = 'BODY.PEEK[TEXT]<0.' . self::TEXT_BYTES . '>';
			foreach (\array_chunk($aUids, 50) as $aChunk) {
				foreach ($oImap->Fetch(array('UID', 'FLAGS', 'BODY.PEEK[HEADER]', $sText), \implode(',', $aChunk), true) as $oResponse) {
					$sHead = (string) $oResponse->GetFetchValue('BODY[HEADER]');
					$aFlags = \array_map('strtolower', (array) ($oResponse->GetFetchValue('FLAGS') ?: array()));
					$aRows[] = self::row($sHead, (string) ($oResponse->GetFetchValue('BODY[TEXT]<0>') ?? ''), $aFlags)
						+ array('uid' => (int) $oResponse->GetFetchValue('UID'), 'folder' => $sName, 'role' => $sRole);
				}
			}
		}
		return $aRows;
	}

	/** What the list shows of an email (as the column's index did) */
	private static function row(string $sHead, string $sText, array $aFlags) : array
	{
		$aMail = \AutoCategoriesClassifier::parse($sHead, $sText);
		$aHeaders = \AutoCategoriesClassifier::headers($sHead);
		$iAt = isset($aHeaders['date']) ? (int) \strtotime($aHeaders['date']) : 0;
		$iAt = $iAt ? \min($iAt, \time() + 86400) : \time();
		try {
			$oFrom = \MailSo\Mime\Email::Parse($aMail['sender']);
			$sName = $oFrom->GetDisplayName();
			$sAddress = $oFrom->GetEmail(true);
		} catch (\Throwable $oException) {
			$sName = $aMail['sender'];
			$sAddress = '';
		}
		$aCats = \array_values(\array_intersect(\AutoCategoriesClassifier::CATEGORIES, $aFlags));
		return array(
			'message_id' => \preg_match('/^(<[^>\r\n]+>)/', \trim($aHeaders['message-id'] ?? ''), $m) ? $m[1] : '',
			'at' => $iAt,
			'from' => \mb_substr($sName ?: $sAddress ?: $aMail['sender'], 0, 200),
			'address' => \mb_substr($sAddress, 0, 200),
			'subject' => \mb_substr($aMail['subject'], 0, 300),
			'preview' => \mb_substr(\trim((string) \preg_replace('/\s+/u', ' ', $aMail['text'])), 0, 200),
			'seen' => \in_array('\\seen', $aFlags, true),
			'flagged' => \in_array('\\flagged', $aFlags, true),
			'category' => $aCats[0] ?? '',
			'attachment' => 'multipart/mixed' === \strtolower(\trim(\explode(';', $aHeaders['content-type'] ?? '')[0])),
			'signed' => \str_contains(\strtolower($sHead), 'dkim=pass')
		);
	}

	/** The rows of one mailbox with their due dates; due dates of emails no longer starred go */
	public static function withDues(string $sEmail, string $sName, array $aRows) : array
	{
		$aHere = array();
		foreach ($aRows as $aRow) {
			$aHere[self::taskKey($aRow['message_id'], $aRow['folder'], $aRow['uid'])] = true;
		}
		$aTasks = self::change($sEmail, function (array &$aData) use ($aHere) {
			$aData['tasks'] = \array_intersect_key($aData['tasks'], $aHere);    // the star went away elsewhere
			return $aData['tasks'];
		});
		return \array_map(fn($aRow) => $aRow + array('account' => $sName,
			'due' => (string) ($aTasks[self::taskKey($aRow['message_id'], $aRow['folder'], $aRow['uid'])]['due'] ?? '')), $aRows);
	}

	/** Starred, with that due date ('' none): {ok, message_id, due} */
	public static function taskSet(\MailSo\Imap\ImapClient $oImap, string $sEmail, string $sFolder, int $iUid, string $sDue, string $sSubject) : array
	{
		if ($iUid < 1 || '' === $sFolder || ('' !== $sDue && !self::day($sDue))) {
			return array('error' => 'invalid');
		}
		$oImap->FolderSelect($sFolder);
		$sKey = self::taskKey(self::messageIds($oImap, array($iUid))[$iUid] ?? '', $sFolder, $iUid);
		$oUids = new \MailSo\Imap\SequenceSet(array($iUid));
		$oImap->MessageStoreFlag($oUids, array('\\Flagged'), \MailSo\Imap\Enumerations\StoreAction::ADD_FLAGS_SILENT);
		try {
			$oImap->MessageStoreFlag($oUids, array('$Completed'), \MailSo\Imap\Enumerations\StoreAction::REMOVE_FLAGS_SILENT);
		} catch (\Throwable $oException) {
		}
		$sToday = self::now()->format('Y-m-d');
		// already past the reminder of that day: no notification for it
		$bReminded = '' !== $sDue && ($sDue < $sToday || ($sDue === $sToday && (int) self::now()->format('G') >= self::REMIND_HOUR));
		self::change($sEmail, function (array &$aData) use ($sKey, $sDue, $sSubject, $bReminded) {
			$aData['tasks'][$sKey] = array('due' => $sDue, 'subject' => \mb_substr($sSubject, 0, 300), 'reminded' => $bReminded);
		});
		return array('ok' => true, 'message_id' => $sKey, 'due' => $sDue);
	}

	/** Done: the star goes, $Completed comes (when the server keeps keywords) */
	public static function taskDone(\MailSo\Imap\ImapClient $oImap, string $sEmail, string $sFolder, int $iUid) : array
	{
		if ($iUid < 1 || '' === $sFolder) {
			return array('error' => 'invalid');
		}
		$oImap->FolderSelect($sFolder);
		$sKey = self::taskKey(self::messageIds($oImap, array($iUid))[$iUid] ?? '', $sFolder, $iUid);
		$oUids = new \MailSo\Imap\SequenceSet(array($iUid));
		$oImap->MessageStoreFlag($oUids, array('\\Flagged'), \MailSo\Imap\Enumerations\StoreAction::REMOVE_FLAGS_SILENT);
		try {
			$oImap->MessageStoreFlag($oUids, array('$Completed'), \MailSo\Imap\Enumerations\StoreAction::ADD_FLAGS_SILENT);
		} catch (\Throwable $oException) {
		}
		self::change($sEmail, function (array &$aData) use ($sKey) { unset($aData['tasks'][$sKey]); });
		return array('ok' => true);
	}

	/** {due: how many are due today or before, dues {message_id: day}} of these mailboxes */
	public static function dues(array $aEmails) : array
	{
		$sToday = self::now()->format('Y-m-d');
		$iDue = 0;
		$aDues = array();
		foreach ($aEmails as $sEmail) {
			foreach (self::read($sEmail)['tasks'] as $sKey => $aTask) {
				if ('' !== (string) $aTask['due']) {
					$aDues[(string) $sKey] = $aTask['due'];
					$aTask['due'] <= $sToday && $iDue++;
				}
			}
		}
		return array('due' => $iDue, 'dues' => $aDues);
	}

	private static function day(string $sDay) : bool
	{
		return (bool) \preg_match('/^(\d{4})-(\d\d)-(\d\d)$/', $sDay, $m) && \checkdate((int) $m[2], (int) $m[3], (int) $m[1]);
	}

	/** The due day's notification, at REMIND_HOUR: one per mailbox (plugins/push-notifications). Returns how many */
	public static function remind(string $sEmail, string $sLang) : int
	{
		if ((int) self::now()->format('G') < self::REMIND_HOUR) {
			return 0;
		}
		$sToday = self::now()->format('Y-m-d');
		$aSubjects = array();
		foreach (self::read($sEmail)['tasks'] as $aTask) {
			if (empty($aTask['reminded']) && '' !== (string) $aTask['due'] && $aTask['due'] <= $sToday) {
				$aSubjects[] = (string) $aTask['subject'];
			}
		}
		if (!$aSubjects) {
			return 0;
		}
		$aT = self::TEXTS[$sLang] ?? self::TEXTS['it'];
		$sBody = ($aSubjects[0] ?: '…') . (\count($aSubjects) > 1 ? ', ' . \sprintf($aT['more'], \count($aSubjects) - 1) : '');
		if (!self::notify($sEmail, array('title' => $aT['title'], 'body' => $sBody, 'tag' => 'tasks', 'icon' => 'quokka-icon.png',
			'url' => '?quokka-account=' . \rawurlencode($sEmail) . '&quokka-tasks=1#/mailbox/INBOX'))) {
			return 0;
		}
		self::change($sEmail, function (array &$aData) use ($sToday) {
			foreach ($aData['tasks'] as &$aTask) {
				'' !== (string) $aTask['due'] && $aTask['due'] <= $sToday && $aTask['reminded'] = true;
			}
		});
		return 1;
	}

	/** A message to the devices of this mailbox through plugins/push-notifications (its "notify" event, same secret) */
	private static function notify(string $sEmail, array $aMessage) : bool
	{
		$sSecret = \trim((string) \getenv('PUSH_NOTIFICATIONS_SECRET'));
		if ('' === $sSecret) {
			return false;
		}
		$rCurl = \curl_init('http://127.0.0.1:8888/index.php?PushNotificationsNotify');
		\curl_setopt_array($rCurl, array(
			CURLOPT_POST => true,
			CURLOPT_POSTFIELDS => \json_encode($aMessage + array('user' => $sEmail, 'event' => 'notify')),
			CURLOPT_HTTPHEADER => array('Content-Type: application/json'),
			CURLOPT_USERPWD => 'dovecot:' . $sSecret,
			CURLOPT_RETURNTRANSFER => true,
			CURLOPT_TIMEOUT => 15
		));
		\curl_exec($rCurl);
		$iStatus = (int) \curl_getinfo($rCurl, CURLINFO_RESPONSE_CODE);
		return 200 === $iStatus;
	}

	// ---------- the rounds ----------

	/** Every mailbox that has something waiting: what is due, through the master user (the timer) */
	public static function timer() : array
	{
		$aDone = array('woken' => 0, 'sent' => 0, 'reminded' => 0);
		$sLang = \substr((string) (\getenv('QUOKKA_LANGUAGE') ?: 'it'), 0, 2);
		foreach (\glob(self::dir() . '*.json') ?: array() as $sFile) {
			$aData = \json_decode((string) \file_get_contents($sFile), true);
			$sEmail = (string) ($aData['email'] ?? '');
			if ('' === $sEmail) {
				continue;
			}
			$aDone['reminded'] += self::remind($sEmail, $sLang);
			$bWake = self::snoozeDue((array) $aData);
			$bSend = (bool) \array_filter((array) ($aData['scheduled'] ?? array()),
				fn($a) => !empty($a['sent']) || (empty($a['failed']) && (int) $a['at'] <= \time()));
			if ((!$bWake && !$bSend) || !\QuokkaBoxes::master()) {
				continue;
			}
			try {
				$oImap = \QuokkaBoxes::masterImap($sEmail);
				try {
					$bWake && $aDone['woken'] += self::wake($oImap, $sEmail);
					$bSend && $aDone['sent'] += self::sendDue($oImap, $sEmail, fn($sFrom) => self::masterSmtp($sFrom),
						fn($sFrom) => array(\QuokkaBoxes::masterImap($sFrom), true));
				} finally {
					$oImap->Disconnect();
				}
			} catch (\Throwable $oException) {
				\error_log("Quokka timer, {$sEmail}: " . $oException->getMessage());
			}
		}
		return $aDone;
	}

	/** In the session of the open mailbox (each message list, at most every RUN_EVERY seconds): what is due of it */
	public static function session() : void
	{
		$oActions = \RainLoop\Api::Actions();
		$oAccount = $oActions->getAccountFromToken(false);
		if (!$oAccount || !\is_file(self::file($oAccount->Email()))) {
			return;
		}
		$sEmail = $oAccount->Email();
		$aData = self::read($sEmail);
		if (\time() - (int) $aData['at'] < self::RUN_EVERY) {
			return;
		}
		self::change($sEmail, function (array &$aData) { $aData['at'] = \time(); });
		$bWake = self::snoozeDue($aData);
		$bSend = (bool) \array_filter($aData['scheduled'], fn($a) => !empty($a['sent']) || (empty($a['failed']) && (int) $a['at'] <= \time()));
		if (!$bWake && !$bSend) {
			return;
		}
		[$oImap] = \QuokkaBoxes::imap($oAccount);
		$bWake && self::wake($oImap, $sEmail);
		if ($bSend) {
			$aAccounts = \QuokkaBoxes::accounts();
			$fAccount = function (string $sFrom) use ($aAccounts) {
				foreach ($aAccounts as $sKey => $oFrom) {
					if (0 === \strcasecmp($sKey, $sFrom)) {
						return $oFrom;
					}
				}
				throw new \RuntimeException($sFrom . ' is not one of the person\'s mailboxes');
			};
			self::sendDue($oImap, $sEmail, function (string $sFrom) use ($fAccount, $oActions) {
				$oSmtp = new \MailSo\Smtp\SmtpClient();
				$oSmtp->SetLogger($oActions->Logger());
				$fAccount($sFrom)->SmtpConnectAndLogin($oActions->Plugins(), $oSmtp);
				return $oSmtp;
			}, fn($sFrom) => \QuokkaBoxes::imap($fAccount($sFrom)));
		}
	}

	/** A signed-in SMTP client of a mailbox through the master user (its domain's SMTP server, e.g. Dovecot's submission) */
	private static function masterSmtp(string $sEmail) : \MailSo\Smtp\SmtpClient
	{
		[$sUser, $sPass] = \QuokkaBoxes::master() ?? array('', '');
		$oActions = \RainLoop\Api::Actions();
		$oDomain = $oActions->DomainProvider()->Load(\MailSo\Base\Utils::getEmailAddressDomain($sEmail), true);
		if (!$oDomain || '' === $sUser) {
			throw new \RuntimeException('no domain or master user for ' . $sEmail);
		}
		$oSettings = $oDomain->SmtpSettings();
		$oSettings->username = $sEmail . '*' . $sUser;
		$oSettings->passphrase = new \SnappyMail\SensitiveString($sPass);
		$oSettings->Ehlo = \MailSo\Smtp\SmtpClient::EhloHelper();
		$oSmtp = new \MailSo\Smtp\SmtpClient();
		$oSmtp->SetLogger($oActions->Logger());
		$oSmtp->Settings = $oSettings;
		$oSmtp->Connect($oSettings);
		$oSettings->useAuth && $oSmtp->Login($oSettings);
		return $oSmtp;
	}
}
