<?php
/**
 * Quokka – the mailbox's rules and automatic reply (Settings → Rules) as a Sieve script (RFC 5228), for a mail server
 * that has Sieve: it applies them as each email arrives, before its notification. The same meaning as the worker's
 * (worker/rules.py), which applies them where there is no Sieve:
 *
 *   - a rule applies when each condition it has matches: the sender, the recipients (To, Cc), the subject contain
 *     a text (case does not count; accents do: a server compares words, it doesn't fold them);
 *   - the first rule that moves wins (an email is in one folder), the first category wins, read and starred add up;
 *   - the automatic reply, between two dates, once a week per sender, never to lists, newsletters, robots, automatic
 *     emails, nor the categories promotions and social (the server itself leaves out Bcc and bounces, RFC 3834).
 *
 * Plain functions, no SnappyMail inside: tests/sieve_test.php runs them alone.
 */
class QuokkaSieve
{
	const NAME = 'quokka';
	const REPLY_DAYS = 7;
	const NO_REPLY_CATEGORIES = array('promotions', 'social');
	const ROBOT = '^(no-?reply|do-?not-?reply|mailer-daemon|postmaster|bounces?|notifications?|newsletter)([+._-]|$)';

	/** The script: $aRules and $aVacation as the worker keeps them (already cleaned) */
	public static function script(string $sAccount, array $aRules, array $aVacation) : string
	{
		$aOut = array(
			'# Quokka: the rules and the automatic reply of ' . self::comment($sAccount) . ' (Settings → Rules).',
			'# Written by Quokka each time they are saved: a change made here does not last.',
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
			if ('' !== ($sCategory = \trim((string) ($aRule['category'] ?? '')))) {
				$aDo[] = 'if string :is "${category}" "" { set "category" ' . self::quote($sCategory) . '; }';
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
		$aOut[] = 'if not string :is "${category}" "" { addflag "${category}"; }';
		$aOut[] = '';

		if (!empty($aVacation['on']) && '' !== \trim((string) ($aVacation['text'] ?? ''))) {
			$aTests = array();
			empty($aVacation['start']) || $aTests[] = 'currentdate :value "ge" "date" ' . self::quote(self::day($aVacation['start']));
			empty($aVacation['end']) || $aTests[] = 'currentdate :value "le" "date" ' . self::quote(self::day($aVacation['end']));
			$aTests[] = 'not exists ["list-id", "list-unsubscribe"]';
			$aTests[] = 'not address :localpart :regex ["from", "reply-to"] ' . self::quote(self::ROBOT);
			$aTests[] = 'not header :regex "x-auto-response-suppress" "(^|[^a-z])(all|oof)([^a-z]|$)"';
			$aTests[] = 'not string :is "${category}" [' . \implode(', ', \array_map(array(self::class, 'quote'), self::NO_REPLY_CATEGORIES)) . ']';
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

	/** A quoted string: \ and " escaped, $ written so that it is never read as a variable */
	public static function quote(string $sText) : string
	{
		$sText = \str_replace(array('\\', '"'), array('\\\\', '\\"'), $sText);
		return '"' . \str_replace('$', '${hex:24}', $sText) . '"';
	}

	/** A comment line stays one line */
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
		if (!\preg_match('/^\d{4}-\d{2}-\d{2}$/', $sDay)) {
			throw new \InvalidArgumentException('date');
		}
		return $sDay;
	}
}
