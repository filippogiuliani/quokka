<?php
// php tests/sieve_test.php  (from plugins/quokka-extras): the rules and the automatic reply as a Sieve script
require __DIR__ . '/../Sieve.php';
$fails = 0;
function check($name, $got, $want) {
	global $fails;
	if ($got !== $want) { $fails++; echo "FAIL $name\n  got:  " . var_export($got, true) . "\n  want: " . var_export($want, true) . "\n"; }
	else echo "ok   $name\n";
}
function has($script, $text) { return false !== strpos($script, $text); }

check('quote escapes', QuokkaSieve::quote('a "b" \\c'), '"a \\"b\\" \\\\c"');
check('quote never a variable', QuokkaSieve::quote('${folder} costa 5$'), '"${hex:24}{folder} costa 5${hex:24}"');

$rules = array(
	array('from' => 'scuola.example', 'to' => '', 'subject' => '', 'folder' => 'Scuola/Gite', 'category' => 'school', 'read' => false, 'flag' => false),
	array('from' => '', 'to' => 'famiglia', 'subject' => 'newsletter', 'folder' => '', 'category' => '', 'read' => true, 'flag' => true),
	array('from' => '', 'to' => '', 'subject' => '', 'folder' => 'X', 'category' => '', 'read' => false, 'flag' => false),   // no condition
);
$s = QuokkaSieve::script('me@example.it', $rules, array('on' => false));
check('every line ends with CRLF', preg_match("/[^\r]\n/", $s), 0);
check('a condition per text', has($s, "if allof (header :comparator \"i;unicode-casemap\" :contains \"from\" \"scuola.example\") {\r\n"), true);
check('both conditions', has($s, "if allof (header :comparator \"i;unicode-casemap\" :contains [\"to\", \"cc\"] \"famiglia\",\r\n          header :comparator \"i;unicode-casemap\" :contains \"subject\" \"newsletter\") {"), true);
check('the first move wins', has($s, 'if string :is "${folder}" "" { set "folder" "Scuola/Gite"; }'), true);
check('read and starred', has($s, "\taddflag \"\\\\Seen\";\r\n\taddflag \"\\\\Flagged\";"), true);
check('a rule without condition is left out', substr_count($s, '# rule '), 2);
check('the category, then the move, last', preg_match('/addflag "\$\{category\}"; }\r\n\r\nif not string :is "\$\{folder\}" "" \{ fileinto "\$\{folder\}"; }\r\n$/', $s), 1);
check('no reply when off', has($s, 'vacation'), true);   // only in "require"
check('no reply block when off', has($s, 'vacation :days'), false);

$s = QuokkaSieve::script('me@example.it', array(), array('on' => true, 'start' => '2026-12-20', 'end' => '2027-01-06',
	'subject' => '', 'name' => 'Filippo G.', 'text' => "In ferie fino al 6.\nA presto"));
check('dates', has($s, 'currentdate :value "ge" "date" "2026-12-20"') && has($s, 'currentdate :value "le" "date" "2027-01-06"'), true);
check('reply as the worker', has($s, 'vacation :days 7 :from "\"Filippo G.\" <me@example.it>" :addresses "me@example.it" :subject "Re: ${subject}"'), true);
check('text with CRLF', has($s, "\"In ferie fino al 6.\r\nA presto\";"), true);
check('never lists or robots', has($s, 'not exists ["list-id", "list-unsubscribe"]') && has($s, 'not address :localpart :regex ["from", "reply-to"]'), true);
check('never promotions', has($s, 'not string :is "${category}" ["promotions", "social"]'), true);
$s = QuokkaSieve::script('me@example.it', array(), array('on' => true, 'subject' => 'Assente', 'name' => 'Anna', 'text' => 'Via'));
check('own subject, plain name, no dates', has($s, ':from "Anna <me@example.it>" :addresses "me@example.it" :subject "Assente"') && !has($s, 'currentdate'), true);
try {
	QuokkaSieve::script('me@example.it', array(), array('on' => true, 'start' => '20" ; discard ; "', 'text' => 'x'));
	check('a bad date refused', 'written', 'refused');
} catch (\InvalidArgumentException $e) {
	check('a bad date refused', 'refused', 'refused');
}
echo $fails ? "$fails FAILED\n" : "all passed\n";
exit($fails ? 1 : 0);
