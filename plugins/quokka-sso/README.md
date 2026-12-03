# Quokka around login-oidc

Quokka signs in with Pocket ID through the generic [login-oidc](../login-oidc/README.md) plugin (the same code
proposed to SnappyMail). This plugin adds only what Quokka needs around it:

- login-oidc's settings from the environment (`QUOKKA_OIDC_ISSUER`, `QUOKKA_OIDC_CLIENT_ID`,
  `QUOKKA_OIDC_CLIENT_SECRET`, optional `QUOKKA_OIDC_NAME`, `QUOKKA_PUBLIC_URL`, `QUOKKA_SECRET`), with the redirect
  URI Pocket ID already knows: `<QUOKKA_PUBLIC_URL>/?QuokkaSsoCallback`;
- the old addresses `?QuokkaSso` and `?QuokkaSsoCallback` (Wombat and the other apps link to the first);
- the links made before login-oidc (`_data_/_default_/quokka-sso/`, opened with `QUOKKA_SECRET` alone) are deleted
  when the container starts (`setup.sh`): after the update each person gives the mailbox password once per device;
- the family apps through Wombat for whoever signs in with Pocket ID (`Hub.php`);
- another account made the main one: the link moves with it.

The notification to the linked devices when a new one asks to come in is sent by Quokka's worker
(`quokka-extras`, `DeviceApproval` on `login-oidc.device-approval`); two-step verification asks for its code on the
link page through `login-oidc.link-error` (`quokka-security`).
