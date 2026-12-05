<?php
/**
 * Simple rules: the rules and the automatic reply of one mailbox as its Sieve script (RFC 5228), applied by the mail
 * server as each email arrives.
 *
 *   - a rule applies when each condition it has matches: the sender, the recipients (To, Cc), the subject contain
 *     a text (case does not count; accents do: a server compares words, it doesn't fold them);
 *   - the first rule that moves wins (an email is in one folder), the first label wins, read and starred add up;
 *   - the automatic reply, between two dates, once a week per sender, never to lists, newsletters, robots, automatic
 *     emails, nor the labels given as "no reply" (the server itself leaves out Bcc and bounces, RFC 3834).
 *
 * The script carries what the settings page shows, as one comment line (DATA): the script is the only place the
 * rules are kept.
 *
 * Plain functions, no SnappyMail inside: tests/sieve_test.php runs them alone.
 */
class SimpleRulesSieve
{
	const NAME = 'simple-rules';
	const DATA = '# simple-rules-data: ';
	const REPLY_DAYS = 7;
	const ROBOT = '^(no-?reply|do-?not-?reply|mailer-daemon|postmaster|bounces?|notifications?|newsletter)([+._-]|$)';
	const MAX_RULES = 50;
	const TEXT_MAX = 200;
	const REPLY_TEXT_MAX = 5000;

	/** The script: $aRules and $aVacation already cleaned (clean*), $aNoReply the labels never answered */
	public static function script(string $sAccount, array $aRules, array $aVacation, array $aNoReply = array()) : string
	{
		$aOut = array(
			'# The rules and the automatic reply of ' . self::comment($sAccount) . ', written by the webmail (Settings → Rules)',
			'# each time they are saved: a change made here does not last.',
			self::DATA . \base64_encode(\json_encode(array('rules' => \array_values($aRules), 'vacation' => $aVacation))),
			'require ["fileinto", "imap4flags", "variables", "encoded-character", "vacation", "date", "relational", "regex", "comparator-i;unicode-casemap"];',
			''
		);
		foreach (\array_values($aRules) as $i => $aRule) {
			$aTests = array();
			foreach (array('from' => '"from"', 'to' => '["to", "cc"]', 'subject' => '"subject"') as $sKey => $sHeaders) {
				$sText = \trim((string) ($aRule[$sKey] ?? ''));
				if ('' !== $sText) {
					$aTests[] = 'header :comparator "i;unicode-casemap" :contains ' . $sHeaders . ' ' . self::quote($sText);
				}
			}
			$aDo = array();
			if ('' !== ($sFolder = \trim((string) ($aRule['folder'] ?? '')))) {
				$aDo[] = 'if string :is "${folder}" "" { set "folder" ' . self::quote($sFolder) . '; }';
			}
			if ('' !== ($sLabel = \trim((string) ($aRule['label'] ?? '')))) {
				$aDo[] = 'if string :is "${label}" "" { set "label" ' . self::quote($sLabel) . '; }';
			}
			empty($aRule['read']) || $aDo[] = 'addflag "\\\\Seen";';
			empty($aRule['flag']) || $aDo[] = 'addflag "\\\\Flagged";';
			if (!$aTests || !$aDo) {
				continue;                       // no condition would take every email; no action does nothing
			}
			$aOut[] = '# rule ' . ($i + 1);
			$aOut[] = 'if allof (' . \implode(",\n          ", $aTests) . ') {';
			foreach ($aDo as $sDo) {
				$aOut[] = "\t" . $sDo;
			}
			$aOut[] = '}';
		}
		$aOut[] = 'if not string :is "${label}" "" { addflag "${label}"; }';
		$aOut[] = '';

		if (!empty($aVacation['on']) && '' !== \trim((string) ($aVacation['text'] ?? ''))) {
			$aTests = array();
			empty($aVacation['start']) || $aTests[] = 'currentdate :value "ge" "date" ' . self::quote(self::day($aVacation['start']));
			empty($aVacation['end']) || $aTests[] = 'currentdate :value "le" "date" ' . self::quote(self::day($aVacation['end']));
			$aTests[] = 'not exists ["list-id", "list-unsubscribe"]';
			$aTests[] = 'not address :localpart :regex ["from", "reply-to"] ' . self::quote(self::ROBOT);
			$aTests[] = 'not header :regex "x-auto-response-suppress" "(^|[^a-z])(all|oof)([^a-z]|$)"';
			$aNoReply = \array_values(\array_filter(\array_map('strval', $aNoReply)));
			$aNoReply && $aTests[] = 'not string :is "${label}" [' . \implode(', ', \array_map(array(self::class, 'quote'), $aNoReply)) . ']';
			$sName = \trim((string) ($aVacation['name'] ?? ''));
			$sFrom = '' !== $sName ? self::phrase($sName) . ' <' . $sAccount . '>' : $sAccount;
			$sSubject = \trim((string) ($aVacation['subject'] ?? ''));
			$aOut[] = '# the automatic reply';
			$aOut[] = 'set "subject" "";';
			$aOut[] = 'if header :matches "subject" "*" { set "subject" "${1}"; }';
			$aOut[] = 'if allof (' . \implode(",\n          ", $aTests) . ') {';
			$aOut[] = "\t" . 'vacation :days ' . self::REPLY_DAYS
				. ' :from ' . self::quote($sFrom)
				. ' :addresses ' . self::quote($sAccount)
				. ' :subject ' . ('' !== $sSubject ? self::quote($sSubject) : '"Re: ${subject}"')
				. "\n\t\t" . self::quote(\preg_replace('/\R/u', "\n", \trim((string) $aVacation['text']))) . ';';
			$aOut[] = '}';
			$aOut[] = '';
		}

		$aOut[] = 'if not string :is "${folder}" "" { fileinto "${folder}"; }';
		return \str_replace("\n", "\r\n", \implode("\n", $aOut)) . "\r\n";
	}

	/** What a script written here holds: {rules, vacation} (empty ones for another script, or none) */
	public static function data(string $sScript) : array
	{
		$aData = null;
		if (\preg_match('/^' . \preg_quote(self::DATA, '/') . '([A-Za-z0-9+\/=]+)\r?$/m', $sScript, $m)) {
			$aData = \json_decode((string) \base64_decode($m[1], true), true);
		}
		return array(
			'rules' => \is_array($aData['rules'] ?? null) ? $aData['rules'] : array(),
			'vacation' => \is_array($aData['vacation'] ?? null) ? $aData['vacation'] : array('on' => false)
		);
	}

	/** The rules as the page sends them → the ones that make sense (a condition and an action); \InvalidArgumentException */
	public static function cleanRules($mRules, array $aLabels = array(), int $iTextMax = self::TEXT_MAX) : array
	{
		if (!\is_array($mRules) || \count($mRules) > self::MAX_RULES) {
			throw new \InvalidArgumentException('rules');
		}
		$aOut = array();
		foreach ($mRules as $mRule) {
			if (!\is_array($mRule)) {
				throw new \InvalidArgumentException('rule');
			}
			$aRule = array();
			foreach (array('from', 'to', 'subject') as $sKey) {
				$aRule[$sKey] = \mb_substr(\trim((string) ($mRule[$sKey] ?? '')), 0, $iTextMax);
			}
			$aRule['folder'] = \mb_substr(\trim((string) ($mRule['folder'] ?? '')), 0, 300);
			$sLabel = (string) ($mRule['label'] ?? '');
			$aRule['label'] = \in_array($sLabel, $aLabels, true) ? $sLabel : '';
			$aRule['read'] = !empty($mRule['read']);
			$aRule['flag'] = !empty($mRule['flag']);
			if ('INBOX' === \strtoupper($aRule['folder'])) {
				$aRule['folder'] = '';
			}
			if (('' === $aRule['from'] && '' === $aRule['to'] && '' === $aRule['subject'])
				|| ('' === $aRule['folder'] && '' === $aRule['label'] && !$aRule['read'] && !$aRule['flag'])) {
				continue;
			}
			$aOut[] = $aRule;
		}
		return $aOut;
	}

	/** The automatic reply as the page sends it, checked; \InvalidArgumentException('vacation' | 'date' | 'text' | 'dates') */
	public static function cleanVacation($mVacation) : array
	{
		if (!\is_array($mVacation)) {
			throw new \InvalidArgumentException('vacation');
		}
		$fDay = function ($mDay) : string {
			$sDay = \trim((string) $mDay);
			return '' === $sDay ? '' : self::day($sDay);
		};
		$aOut = array(
			'on' => !empty($mVacation['on']),
			'start' => $fDay($mVacation['start'] ?? ''),
			'end' => $fDay($mVacation['end'] ?? ''),
			'subject' => \mb_substr(\trim((string) ($mVacation['subject'] ?? '')), 0, 200),
			'text' => \mb_substr(\trim((string) ($mVacation['text'] ?? '')), 0, self::REPLY_TEXT_MAX),
			'name' => \mb_substr(\trim((string) ($mVacation['name'] ?? '')), 0, 100)
		);
		if ($aOut['on'] && '' === $aOut['text']) {
			throw new \InvalidArgumentException('text');
		}
		if ($aOut['start'] && $aOut['end'] && $aOut['end'] < $aOut['start']) {
			throw new \InvalidArgumentException('dates');
		}
		return $aOut;
	}

	/** Answering today (the server's date)? */
	public static function active(array $aVacation, ?string $sToday = null) : bool
	{
		$sToday = $sToday ?: \date('Y-m-d');
		return !empty($aVacation['on']) && (empty($aVacation['start']) || $aVacation['start'] <= $sToday)
			&& (empty($aVacation['end']) || $sToday <= $aVacation['end']);
	}

	/** A quoted string: \ and " escaped, $ written so that it is never read as a variable */
	public static function quote(string $sText) : string
	{
		$sText = \str_replace(array('\\', '"'), array('\\\\', '\\"'), $sText);
		return '"' . \str_replace('$', '${hex:24}', $sText) . '"';
	}

	private static function comment(string $sText) : string
	{
		return \preg_replace('/[\r\n]+/', ' ', $sText);
	}

	/** A display name for :from, quoted as a phrase when it needs to be */
	private static function phrase(string $sName) : string
	{
		$sName = \preg_replace('/[\r\n"\\\\]+/', ' ', $sName);
		return \preg_match('/^[\p{L}\p{N} !#%&\'*+\/=?^_`{|}~-]+$/u', $sName) ? $sName : '"' . $sName . '"';
	}

	private static function day($mDay) : string
	{
		$sDay = (string) $mDay;
		if (!\preg_match('/^\d{4}-\d{2}-\d{2}$/', $sDay) || !\checkdate((int) \substr($sDay, 5, 2), (int) \substr($sDay, 8, 2), (int) \substr($sDay, 0, 4))) {
			throw new \InvalidArgumentException('date');
		}
		return $sDay;
	}
}
