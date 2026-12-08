<?php
/**
 * Filters: the rules and the automatic reply of a mailbox as its Sieve script (RFC 5228), applied by the mail server
 * as each email arrives, with the webmail closed too.
 *
 *   - a rule: conditions (all or any of them) on the sender, the recipients, the subject, the text, a header, the size;
 *     then move to a folder, star, mark read, put tags, forward (keeping a copy or not), delete, reject, stop;
 *   - the first rule that moves wins (an email is in one folder), stars, read and tags add up;
 *   - "stop here" skips the rules below it (not the automatic reply);
 *   - the automatic reply between two dates, once a week per sender, never to lists, newsletters, robots, automatic
 *     emails (the server itself leaves out Bcc and bounces, RFC 3834), nor to an email deleted or rejected;
 *   - the person's own script (written as Sieve text) runs after them: `include :personal`.
 *
 * The script carries what the page shows as one comment line (DATA): it is the only place the rules are kept.
 * Plain functions, no SnappyMail inside: tests/sieve_test.php runs them alone.
 */
class FiltersSieve
{
	const NAME = 'filters';           // the active script, written by the page
	const OWN = 'my-filters';         // the person's own script (Sieve text), included at the end
	const DATA = '# filters-data: ';
	const REPLY_DAYS = 7;
	const ROBOT = '^(no-?reply|do-?not-?reply|mailer-daemon|postmaster|bounces?|notifications?|newsletter)([+._-]|$)';
	const MAX_RULES = 100;
	const MAX_CONDS = 10;
	const TEXT_MAX = 200;
	const REPLY_TEXT_MAX = 5000;
	const FIELDS = array('from', 'to', 'subject', 'body', 'header', 'size');
	const OPS = array('contains', 'not_contains', 'is', 'not_is', 'regex', 'over', 'under');

	/**
	 * The script: $aRules and $aVacation already cleaned (clean*); $bOwn: include the person's own script; $aSwitches
	 * {off: all of them, rulesOff: the Simple rules, ownOff: their own script}, kept in the data line (all off: the
	 * script is not the active one; the rules off: left out; their own off: not included)
	 */
	public static function script(string $sAccount, array $aRules, array $aVacation, bool $bOwn = false, array $aSwitches = array()) : string
	{
		$aNeed = array('variables' => 1, 'encoded-character' => 1);
		$bStops = false;
		$aBody = array();
		foreach (empty($aSwitches['rulesOff']) ? \array_values($aRules) : array() as $i => $aRule) {
			if (empty($aRule['on'])) {
				continue;
			}
			$aTests = array();
			foreach ($aRule['conds'] as $aCond) {
				$aTests[] = self::test($aCond, $aNeed);
			}
			$aDo = array();
			if ('' !== $aRule['folder']) {
				$aNeed['fileinto'] = 1;
				$aDo[] = 'if string :is "${folder}" "" { set "folder" ' . self::quote($aRule['folder']) . '; }';
			}
			$aFlags = $aRule['tags'];
			$aRule['star'] && \array_unshift($aFlags, '\\Flagged');
			$aRule['read'] && \array_unshift($aFlags, '\\Seen');
			foreach ($aFlags as $sFlag) {
				$aNeed['imap4flags'] = 1;
				$aDo[] = 'addflag ' . self::quote($sFlag) . ';';
			}
			if ('' !== $aRule['forward']) {
				$aRule['keep'] && $aNeed['copy'] = 1;
				$aDo[] = 'redirect ' . ($aRule['keep'] ? ':copy ' : '') . self::quote($aRule['forward']) . ';';
			}
			if ($aRule['delete']) {
				$aDo[] = 'set "drop" "1";';
				$aDo[] = 'discard;';
			} else if ('' !== $aRule['reject']) {
				$aNeed['reject'] = 1;
				$aDo[] = 'set "drop" "1";';
				$aDo[] = 'reject ' . self::quote($aRule['reject']) . ';';
			}
			$aRule['stop'] && $aDo[] = 'set "stop" "1";';
			if (!$aDo) {
				continue;
			}
			$sTests = 'any' === $aRule['match'] && \count($aTests) > 1
				? 'anyof (' . \implode(', ', $aTests) . ')' : \implode(",\n          ", $aTests);
			$aBody[] = '# rule ' . ($i + 1);
			$aBody[] = 'if allof (' . ($bStops ? 'string :is "${stop}" "",' . "\n          " : '') . $sTests . ') {';
			foreach ($aDo as $sDo) {
				$aBody[] = "\t" . $sDo;
			}
			$aBody[] = '}';
			$bStops = $bStops || $aRule['stop'];
		}
		$aBody[] = '';

		if (!empty($aVacation['on']) && '' !== \trim((string) ($aVacation['text'] ?? ''))) {
			$aNeed['vacation'] = 1;
			$aTests = array('string :is "${drop}" ""');
			if (!empty($aVacation['start']) || !empty($aVacation['end'])) {
				$aNeed['date'] = $aNeed['relational'] = 1;
			}
			empty($aVacation['start']) || $aTests[] = 'currentdate :value "ge" "date" ' . self::quote(self::day($aVacation['start']));
			empty($aVacation['end']) || $aTests[] = 'currentdate :value "le" "date" ' . self::quote(self::day($aVacation['end']));
			$aNeed['regex'] = 1;
			$aTests[] = 'not exists ["list-id", "list-unsubscribe"]';
			$aTests[] = 'not address :localpart :regex ["from", "reply-to"] ' . self::quote(self::ROBOT);
			$aTests[] = 'not header :regex "x-auto-response-suppress" "(^|[^a-z])(all|oof)([^a-z]|$)"';
			$sName = \trim((string) ($aVacation['name'] ?? ''));
			$sFrom = '' !== $sName ? self::phrase($sName) . ' <' . $sAccount . '>' : $sAccount;
			$sSubject = \trim((string) ($aVacation['subject'] ?? ''));
			$aBody[] = '# the automatic reply';
			$aBody[] = 'set "subject" "";';
			$aBody[] = 'if header :matches "subject" "*" { set "subject" "${1}"; }';
			$aBody[] = 'if allof (' . \implode(",\n          ", $aTests) . ') {';
			$aBody[] = "\t" . 'vacation :days ' . self::REPLY_DAYS
				. ' :from ' . self::quote($sFrom)
				. ' :addresses ' . self::quote($sAccount)
				. ' :subject ' . ('' !== $sSubject ? self::quote($sSubject) : '"Re: ${subject}"')
				. "\n\t\t" . self::quote(\preg_replace('/\R/u', "\n", \trim((string) $aVacation['text']))) . ';';
			$aBody[] = '}';
			$aBody[] = '';
		}

		if ($bOwn) {
			$aNeed['include'] = 1;
			$aBody[] = '# your own script (Settings → Filters → Sieve)';
			$aBody[] = 'include :personal :optional ' . self::quote(self::OWN) . ';';
			$aBody[] = '';
		}
		if (isset($aNeed['fileinto'])) {
			$aBody[] = 'if allof (string :is "${drop}" "", not string :is "${folder}" "") { fileinto "${folder}"; }';
		}

		$aOut = array(
			'# The filters and the automatic reply of ' . self::comment($sAccount) . ', written by the webmail (Settings → Filters)',
			'# each time they are saved: a change made here does not last.',
			self::DATA . \base64_encode(\json_encode(array('rules' => \array_values($aRules), 'vacation' => $aVacation) + self::switches($aSwitches))),
			'require ' . self::strings(\array_keys($aNeed)) . ';',
			''
		);
		return \str_replace("\n", "\r\n", \implode("\n", \array_merge($aOut, $aBody))) . "\r\n";
	}

	/** One condition as a Sieve test; the extensions it needs added to $aNeed */
	private static function test(array $aCond, array &$aNeed) : string
	{
		$sOp = $aCond['op'];
		$sValue = $aCond['value'];
		if ('size' === $aCond['field']) {
			return 'size :' . ('under' === $sOp ? 'under' : 'over') . ' ' . \strtoupper($sValue);
		}
		$bNot = 'not_contains' === $sOp || 'not_is' === $sOp;
		if ('regex' === $sOp) {
			$aNeed['regex'] = 1;
			$sMatch = ':regex';
		} else {
			$aNeed['comparator-i;unicode-casemap'] = 1;
			$sMatch = ':comparator "i;unicode-casemap" ' . ('is' === $sOp || 'not_is' === $sOp ? ':is' : ':contains');
		}
		switch ($aCond['field']) {
			case 'body':
				$aNeed['body'] = 1;
				$sTest = 'body :text ' . $sMatch . ' ' . self::quote($sValue);
				break;
			case 'from':
			case 'to':
				$sHeaders = 'from' === $aCond['field'] ? '"from"' : '["to", "cc"]';
				// "is" an address: the address alone, not the name before it
				$sTest = (':regex' !== $sMatch && \str_ends_with($sMatch, ':is') ? 'address :all ' : 'header ')
					. $sMatch . ' ' . $sHeaders . ' ' . self::quote($sValue);
				break;
			default:
				$sHeader = 'subject' === $aCond['field'] ? 'subject' : $aCond['header'];
				$sTest = 'header ' . $sMatch . ' ' . self::quote($sHeader) . ' ' . self::quote($sValue);
		}
		return ($bNot ? 'not ' : '') . $sTest;
	}

	/** Anything for the server to do: a rule switched on (the rules on), the automatic reply on, their own script (on) */
	public static function hasWork(array $aRules, array $aVacation, string $sOwn, array $aSwitches = array()) : bool
	{
		return ('' !== \trim($sOwn) && empty($aSwitches['ownOff'])) || !empty($aVacation['on'])
			|| (empty($aSwitches['rulesOff']) && \array_filter($aRules, fn($a) => !empty($a['on'])));
	}

	/** {off, rulesOff, ownOff} as booleans */
	public static function switches(array $aSwitches) : array
	{
		return array('off' => !empty($aSwitches['off']), 'rulesOff' => !empty($aSwitches['rulesOff']), 'ownOff' => !empty($aSwitches['ownOff']));
	}

	/** What a script written here holds: {rules, vacation, switches} (empty ones and switches null for another script, or none) */
	public static function data(string $sScript) : array
	{
		$aData = null;
		if (\preg_match('/^' . \preg_quote(self::DATA, '/') . '([A-Za-z0-9+\/=]+)\r?$/m', $sScript, $m)) {
			$aData = \json_decode((string) \base64_decode($m[1], true), true);
		}
		return array(
			'rules' => \is_array($aData['rules'] ?? null) ? $aData['rules'] : array(),
			'vacation' => \is_array($aData['vacation'] ?? null) ? $aData['vacation'] : array('on' => false),
			'switches' => \is_array($aData) ? self::switches($aData) : null
		);
	}

	/** The rules as the page sends them, checked; \InvalidArgumentException naming what is wrong */
	public static function cleanRules($mRules) : array
	{
		if (!\is_array($mRules) || \count($mRules) > self::MAX_RULES) {
			throw new \InvalidArgumentException('rules');
		}
		$aOut = array();
		foreach (\array_values($mRules) as $mRule) {
			if (!\is_array($mRule) || !\is_array($mRule['conds'] ?? null) || \count($mRule['conds']) > self::MAX_CONDS) {
				throw new \InvalidArgumentException('rule');
			}
			$aConds = array();
			foreach ($mRule['conds'] as $mCond) {
				$sField = (string) ($mCond['field'] ?? '');
				$sOp = (string) ($mCond['op'] ?? '');
				$sValue = \mb_substr(\trim((string) ($mCond['value'] ?? '')), 0, self::TEXT_MAX);
				$sHeader = \trim((string) ($mCond['header'] ?? ''));
				if (!\in_array($sField, self::FIELDS, true) || !\in_array($sOp, self::OPS, true)) {
					throw new \InvalidArgumentException('condition');
				}
				if ('' === $sValue) {
					continue;                       // an empty condition is no condition
				}
				if ('size' === $sField) {
					if (!\in_array($sOp, array('over', 'under'), true) || !\preg_match('/^\d{1,9}[KMG]?$/i', $sValue)) {
						throw new \InvalidArgumentException('size');
					}
				} else if (\in_array($sOp, array('over', 'under'), true)) {
					throw new \InvalidArgumentException('condition');
				}
				if ('header' === $sField && !\preg_match('/^[\x21-\x39\x3B-\x7E]{1,100}$/', $sHeader)) {
					throw new \InvalidArgumentException('header');
				}
				if ('regex' === $sOp && false === @\preg_match('/' . \str_replace('/', '\/', $sValue) . '/', '')) {
					throw new \InvalidArgumentException('regex');
				}
				$aConds[] = array('field' => $sField, 'header' => 'header' === $sField ? $sHeader : '', 'op' => $sOp, 'value' => $sValue);
			}
			$aRule = array(
				'on' => !\array_key_exists('on', $mRule) || !empty($mRule['on']),
				'match' => 'any' === ($mRule['match'] ?? '') ? 'any' : 'all',
				'conds' => $aConds,
				'folder' => \mb_substr(\trim((string) ($mRule['folder'] ?? '')), 0, 300),
				'star' => !empty($mRule['star']),
				'read' => !empty($mRule['read']),
				'tags' => \array_values(\array_unique(\array_filter(\array_map('strval', (array) ($mRule['tags'] ?? array())),
					fn($s) => (bool) \preg_match('/^[^\s(){%*"\\\\\]\x00-\x1F\x7F]{1,100}$/', $s) && '\\' !== $s[0]))),
				'forward' => \trim((string) ($mRule['forward'] ?? '')),
				'keep' => !empty($mRule['keep']),
				'delete' => !empty($mRule['delete']),
				'reject' => \mb_substr(\trim((string) ($mRule['reject'] ?? '')), 0, 1000),
				'stop' => !empty($mRule['stop'])
			);
			if ('INBOX' === \strtoupper($aRule['folder'])) {
				$aRule['folder'] = '';
			}
			if ('' !== $aRule['forward'] && !\filter_var($aRule['forward'], FILTER_VALIDATE_EMAIL)) {
				throw new \InvalidArgumentException('forward');
			}
			if (!$aConds) {
				throw new \InvalidArgumentException('no_condition');     // it would take every email
			}
			if ('' === $aRule['folder'] && !$aRule['star'] && !$aRule['read'] && !$aRule['tags'] && '' === $aRule['forward']
			 && !$aRule['delete'] && '' === $aRule['reject'] && !$aRule['stop']) {
				throw new \InvalidArgumentException('no_action');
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

	private static function strings(array $aList) : string
	{
		return '[' . \implode(', ', \array_map(fn($s) => '"' . $s . '"', $aList)) . ']';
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
