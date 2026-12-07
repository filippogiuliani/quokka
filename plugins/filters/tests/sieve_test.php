<?php
/** php tests/sieve_test.php: the script written for a few rules (prints it; fails loudly when a rule is refused) */
require __DIR__ . '/../Sieve.php';

$aRules = FiltersSieve::cleanRules(array(
	array('match' => 'all', 'conds' => array(array('field' => 'from', 'op' => 'contains', 'value' => 'school.example')),
		'folder' => 'School', 'star' => true, 'tags' => array('kids', '$label1')),
	array('match' => 'all', 'conds' => array(
			array('field' => 'subject', 'op' => 'contains', 'value' => 'invoice'),
			array('field' => 'body', 'op' => 'not_contains', 'value' => 'cancelled'),
			array('field' => 'header', 'header' => 'X-Mailer', 'op' => 'regex', 'value' => '^Invoices')),
		'read' => true, 'tags' => array('to_pay'), 'forward' => 'accounts@family.example', 'keep' => true, 'stop' => true),
	array('match' => 'any', 'conds' => array(
			array('field' => 'to', 'op' => 'is', 'value' => 'parents@school.example'),
			array('field' => 'size', 'op' => 'over', 'value' => '20M')),
		'folder' => 'School/Notices'),
	array('on' => false, 'conds' => array(array('field' => 'from', 'op' => 'contains', 'value' => 'x')), 'delete' => true),
	array('conds' => array(array('field' => 'from', 'op' => 'is', 'value' => 'spam@bad.example')), 'reject' => 'No, thanks')
));
$aVacation = FiltersSieve::cleanVacation(array('on' => true, 'start' => '2026-12-20', 'end' => '2027-01-06', 'name' => 'Filippo', 'text' => 'On holiday.'));
echo FiltersSieve::script('filippo@famiglia.test', $aRules, $aVacation, true);

foreach (array(
	'no_condition' => array(array('conds' => array(), 'star' => true)),
	'no_action' => array(array('conds' => array(array('field' => 'from', 'op' => 'contains', 'value' => 'a')))),
	'size' => array(array('conds' => array(array('field' => 'size', 'op' => 'over', 'value' => 'big')), 'star' => true)),
	'forward' => array(array('conds' => array(array('field' => 'from', 'op' => 'contains', 'value' => 'a')), 'forward' => 'nope')),
) as $sWanted => $aBad) {
	try {
		FiltersSieve::cleanRules($aBad);
		throw new \RuntimeException('accepted: ' . $sWanted);
	} catch (\InvalidArgumentException $e) {
		$e->getMessage() === $sWanted || throw new \RuntimeException('wanted ' . $sWanted . ', got ' . $e->getMessage());
	}
}
echo "\n# refusals OK\n";
