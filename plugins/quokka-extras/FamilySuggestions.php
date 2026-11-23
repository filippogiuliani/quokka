<?php

/**
 * Writing an email: the others of the family who use Quokka (Wombat, after a Pocket ID sign-in) are suggested in "To",
 * by name or address: the address they have in Wombat and the mailboxes they opened in Quokka lately (QuokkaHub::seen).
 * After the address book's own suggestions; nothing when the sign-in was not with Pocket ID or Wombat does not answer.
 */
class QuokkaFamilySuggestions implements \RainLoop\Providers\Suggestions\ISuggestions
{
	public function Process(\RainLoop\Model\Account $oAccount, string $sQuery, int $iLimit = 20) : array
	{
		$oMain = \RainLoop\Api::Actions()->getMainAccountFromToken(false);
		$aWho = $oMain ? \QuokkaHub::who($oMain->Email()) : array();
		if ('ok' !== ($aWho['state'] ?? '')) {
			return array();
		}
		$sQuery = \mb_strtolower(\trim($sQuery));
		$aMine = \array_map('strtolower', \array_merge(array($oMain->Email()), \array_keys(\RainLoop\Api::Actions()->GetAccounts($oMain))));
		$aResult = array();
		foreach ($aWho['families'] ?? array() as $aFamily) {
			foreach ($aFamily['people'] ?? array() as $aPerson) {
				$sName = (string) $aPerson['name'];
				$aAddresses = \array_merge(\QuokkaHub::mailboxesOf((int) $aPerson['hub_id']), array((string) $aPerson['email']));
				foreach ($aAddresses as $sAddress) {
					$sAddress = \strtolower(\trim($sAddress));
					if (!\str_contains($sAddress, '@') || isset($aResult[$sAddress]) || \in_array($sAddress, $aMine, true)) {
						continue;
					}
					if ('' === $sQuery || \str_contains(\mb_strtolower($sName), $sQuery) || \str_contains($sAddress, $sQuery)) {
						$aResult[$sAddress] = array($sAddress, $sName);
					}
				}
			}
		}
		return \array_slice(\array_values($aResult), 0, $iLimit);
	}
}
