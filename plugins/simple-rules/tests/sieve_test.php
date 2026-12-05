<?php
// php tests/sieve_test.php  (from plugins/simple-rules): the rules and the automatic reply as a Sieve script
require __DIR__ . '/../Sieve.php';
$fails = 0;
function check($name, $got, $want) {
	global $fails;
	if ($got !== $want) { $fails++; echo "FAIL $name\n  got:  " . var_export($got, true) . "\n  want: " . var_export($want, true) . "\n"; }
	else echo "ok   $name\n";
}
function has($script, $text) { return false !== strpos($script, $text); }

check('quote escapes', SimpleRulesSieve::quote('a "b" \\c'), '"a \\"b\\" \\\\c"');
check('quote never a variable', SimpleRulesSieve::quote('${folder} costa 5$'), '"${hex:24}{folder} costa 5${hex:24}"');

$rules = array(
	array('from' => 'scuola.example', 'to' => '', 'subject' => '', 'folder' => 'Scuola/Gite', 'label' => 'school', 'read' => false, 'flag' => false),
	array('from' => '', 'to' => 'famiglia', 'subject' => 'newsletter', 'folder' => '', 'label' => '', 'read' => true, 'flag' => true),
	array('from' => '', 'to' => '', 'subject' => '', 'folder' => 'X', 'label' => '', 'read' => false, 'flag' => false),   // no condition
);
$s = SimpleRulesSieve::script('me@example.it', $rules, array('on' => false));
check('every line ends with CRLF', preg_match("/[^\r]\n/", $s), 0);
check('a condition per text', has($s, "if allof (header :comparator \"i;unicode-casemap\" :contains \"from\" \"scuola.example\") {\r\n"), true);
check('both conditions', has($s, "if allof (header :comparator \"i;unicode-casemap\" :contains [\"to\", \"cc\"] \"famiglia\",\r\n          header :comparator \"i;unicode-casemap\" :contains \"subject\" \"newsletter\") {"), true);
check('the first move wins', has($s, 'if string :is "${folder}" "" { set "folder" "Scuola/Gite"; }'), true);
check('read and starred', has($s, "\taddflag \"\\\\Seen\";\r\n\taddflag \"\\\\Flagged\";"), true);
check('a rule without condition is left out', substr_count($s, '# rule '), 2);
check('the label, then the move, last', preg_match('/addflag "\$\{label\}"; }\r\n\r\nif not string :is "\$\{folder\}" "" \{ fileinto "\$\{folder\}"; }\r\n$/', $s), 1);
check('no reply when off', has($s, 'vacation'), true);   // only in "require"
check('no reply block when off', has($s, 'vacation :days'), false);

$s = SimpleRulesSieve::script('me@example.it', array(), array('on' => true, 'start' => '2026-12-20', 'end' => '2027-01-06',
	'subject' => '', 'name' => 'Filippo G.', 'text' => "In ferie fino al 6.\nA presto"), array('promotions', 'social'));
check('dates', has($s, 'currentdate :value "ge" "date" "2026-12-20"') && has($s, 'currentdate :value "le" "date" "2027-01-06"'), true);
check('reply as the worker', has($s, 'vacation :days 7 :from "\"Filippo G.\" <me@example.it>" :addresses "me@example.it" :subject "Re: ${subject}"'), true);
check('text with CRLF', has($s, "\"In ferie fino al 6.\r\nA presto\";"), true);
check('never lists or robots', has($s, 'not exists ["list-id", "list-unsubscribe"]') && has($s, 'not address :localpart :regex ["from", "reply-to"]'), true);
check('never the no-reply labels', has($s, 'not string :is "${label}" ["promotions", "social"]'), true);
$s = SimpleRulesSieve::script('me@example.it', array(), array('on' => true, 'subject' => 'Assente', 'name' => 'Anna', 'text' => 'Via'));
check('own subject, plain name, no dates', has($s, ':from "Anna <me@example.it>" :addresses "me@example.it" :subject "Assente"') && !has($s, 'currentdate'), true);
check('no labels given: none left out', has($s, 'not string :is "${label}" ['), false);
try {
	SimpleRulesSieve::script('me@example.it', array(), array('on' => true, 'start' => '20" ; discard ; "', 'text' => 'x'));
	check('a bad date refused', 'written', 'refused');
} catch (\InvalidArgumentException $e) {
	check('a bad date refused', 'refused', 'refused');
}
// what the page shows comes back from the script
$rules = SimpleRulesSieve::cleanRules(array(array('from' => ' scuola ', 'folder' => 'Scuola', 'label' => 'school'),
	array('subject' => 'x', 'label' => 'nope', 'read' => 1), array('subject' => 'y', 'folder' => 'inbox')), array('school'));
check('cleaned', $rules, array(
	array('from' => 'scuola', 'to' => '', 'subject' => '', 'folder' => 'Scuola', 'label' => 'school', 'read' => false, 'flag' => false),
	array('from' => '', 'to' => '', 'subject' => 'x', 'folder' => '', 'label' => '', 'read' => true, 'flag' => false)));
$vac = SimpleRulesSieve::cleanVacation(array('on' => 1, 'start' => '2026-12-20', 'end' => '', 'text' => " Via \n", 'name' => 'Anna'));
$s = SimpleRulesSieve::script('me@example.it', $rules, $vac);
check('data back', SimpleRulesSieve::data($s), array('rules' => $rules, 'vacation' => $vac));
check('no data in another script', SimpleRulesSieve::data("require \"fileinto\";\r\n"), array('rules' => array(), 'vacation' => array('on' => false)));
foreach (array(array(array('on' => 1, 'text' => ''), 'text'), array(array('start' => '2026-12-20', 'end' => '2026-12-01'), 'dates'),
	array(array('start' => '2026-02-30'), 'date'), array('x', 'vacation')) as [$in, $why]) {
	try { SimpleRulesSieve::cleanVacation($in); check("vacation refused: $why", 'kept', $why); }
	catch (\InvalidArgumentException $e) { check("vacation refused: $why", $e->getMessage(), $why); }
}
check('active between the dates', array(SimpleRulesSieve::active($vac, '2026-12-19'), SimpleRulesSieve::active($vac, '2026-12-25')), array(false, true));
echo $fails ? "$fails FAILED\n" : "all passed\n";
exit($fails ? 1 : 0);
