# Trying the plugins on SnappyMail as it is upstream

An image of the official SnappyMail (v3.2.1) with only the plugins proposed upstream added: what someone using
SnappyMail would get, with nothing of Quokka.

- `login-oidc`: sign in with an OpenID Connect provider;
- `auto-categories`: each new INBOX email gets a category (bills, school, bank…), in the column and in the list;
- `send-later`: «Later» next to «Send» in the composer, emails in a "Scheduled" folder;
- `snooze`: upstream's own, with the Italian translation added;
- the **Quokka** theme (proposed upstream too): Settings → Themes, or the default for everyone in the admin panel → General.

Build and push it with `sh ~/push-images.sh snappymail-oidc`.

1. In the identity provider (Pocket ID): a new OIDC client, confidential, redirect URI
   `https://<this webmail>/?LoginOidcCallback`.
2. Start it with `docker-compose.yml` (here): `REGISTRY`, `LOGIN_OIDC_SECRET`, `SNAPPYMAIL_DATA`.
3. The admin panel: `https://<this webmail>/?admin`, user `admin`, the password is in
   `<SNAPPYMAIL_DATA>/_data_/_default_/admin_password.txt`.
   - Domains: add your mail domain (IMAP/SMTP servers), as for any SnappyMail.
   - Extensions: turn on "Login OpenID Connect", then its settings: issuer, client id and secret, the provider's
     name, the webmail's address.
   - Extensions: turn on "Automatic categories", "Send later", "Snooze" (nothing to set up).
4. Sign out of the admin panel: under the login form there is "Sign in with <provider>".
5. To try the others, in the webmail (Italian: Settings → Generali → Lingua):
   - categories: emails arrive in INBOX, the column shows the categories; change one from an open email's
     «Categoria» menu and the next email from that sender follows;
   - send later: write an email, «Più tardi», a time a couple of minutes ahead; it is sent by the next message list
     after that time (this image has no timer: keep the webmail open, or reopen it);
   - snooze: in an open email the snooze button, then a time; it comes back to INBOX when a message list is loaded
     after that time.
