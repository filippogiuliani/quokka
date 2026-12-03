# Trying login-oidc on SnappyMail as it is upstream

An image of the official SnappyMail (v3.2.1) with only the `login-oidc` plugin added: what someone using
SnappyMail would get, with nothing of Quokka. Build and push it with `sh ~/push-images.sh snappymail-oidc`.

1. In the identity provider (Pocket ID): a new OIDC client, confidential, redirect URI
   `https://<this webmail>/?LoginOidcCallback`.
2. Start it with `docker-compose.yml` (here): `REGISTRY`, `LOGIN_OIDC_SECRET`, `SNAPPYMAIL_DATA`.
3. The admin panel: `https://<this webmail>/?admin`, user `admin`, the password is in
   `<SNAPPYMAIL_DATA>/_data_/_default_/admin_password.txt`.
   - Domains: add your mail domain (IMAP/SMTP servers), as for any SnappyMail.
   - Extensions: turn on "Login OpenID Connect", then its settings: issuer, client id and secret, the provider's
     name, the webmail's address.
4. Sign out of the admin panel: under the login form there is "Sign in with <provider>".
