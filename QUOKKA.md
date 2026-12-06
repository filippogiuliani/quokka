# Quokka – how it is made

Quokka is a customised version of [SnappyMail](https://github.com/the-djmaze/snappymail) (AGPL-3.0): its own look,
categories, bills, scam warnings, two-step sign-in, phones first, and optional integrations with other self-hosted
apps (Wombat, Pelican, Kooka).
The code and its texts are in English; the interface is translated (Italian included).

**Licence.** Like SnappyMail, Quokka is under the GNU AGPL v3 (see `LICENSE`). Whoever uses it over the network can ask
for its source: this repository, branch `quokka`. The original authors' copyright notices stay as they are.

## Branches

- `master` follows upstream SnappyMail as it is (`git pull upstream master`).
- `quokka` is ours: upstream's releases are merged into it (`git merge master`).

**Version.** Quokka's version is upstream's plus one more number (`3.1.3.1`, then `3.1.3.2`…, in `package.json`):
it is part of the address of scripts and styles, so a browser never mixes an old script with new pages. Raise it
with each release of the image; after merging a new upstream version, start again at `.1` (`3.1.4.1`).

Our changes are small and kept apart, so merges stay easy. SnappyMail's own screens and templates are left as they
are: what Quokka adds to them is in `plugins/quokka-extras` (`js/Templates.js`, `js/MessageList.js`,
`js/MessageCards.js`, `js/CalendarPanel.js`), which edits the templates as they load and adds what they use to the
views (`rl-view-model.create`); its texts, and the corrections to the Italian translation, are in its `langs/`.

| What | Where |
|---|---|
| The brand: the quokka in the envelope (icons, favicon, manifest), the notification sounds; the logo «qu●kka» (Fredoka, OFL) on the sign-in page and in the column comes from quokka-extras | `branding/` (sources, `render.cjs` for the PNGs), `sounds/`, `static/` |
| The theme | `snappymail/v/0.0.0/themes/Quokka/` (CSS, Inter fonts under the OFL); quokka-extras' `css/Quokka.css` for what it adds |
| What quokka-extras needs of the core: open an email, the inbox's and archive's addresses, the stores of the list | `rl.quokka` in `dev/View/User/MailBox/FolderList.js` |
| A quick filter (`unseen=1`, `attachment=1`, `keyword=…`) is not shown as a search | `dev/View/User/MailBox/MessageList.js` (`isQuickSearch`) |
| Folders without SPECIAL-USE get their role from the usual names (Sent, Bozze, Cestino…) | `dev/Model/FolderCollection.js` |
| Phones and tablets held upright get the phone layout (up to 1023px; upstream 799px) | `dev/Stores/Theme.js`, `dev/Styles/_Values.less` |
| Notifications: not twice on a device that has push, the quokka as icon, one service worker at the root | `dev/Stores/User/Notification.js`, `.docker/quokka/quokka-sw.js` |
| A message built by a plugin (the answer to an invitation) sent from the account | `RainLoop/Actions/Messages.php` (`SendBuiltMessage`) |
| No sign-in delay when only the second step's code is missing (quokka-security) | `RainLoop/Actions/User.php` |
| New emails checked every minute by default (upstream 15) | `RainLoop/Actions/Accounts.php` |
| «Fatto» on a starred email is a hidden keyword | `dev/Stores/User/Folder.js` (`$completed`) |
| Address book fixes: changes noticed, a new contact keeps its id, a save does not open another contact | `dev/Model/Contact.js`, `dev/View/Popup/Contacts.js` |
| Avatars: a notification gets a PNG (or the quokka), not an SVG; not on the rows of "All mailboxes" | `plugins/avatars` |
| The image | `Dockerfile` (upstream's release image, fewer PHP extensions) |
| Settings at start | `.docker/quokka/setup.sh` |

SVG in templates (also those a plugin adds) needs explicit closing tags (`<path …></path>`): the template loader does
not read `/>`.

## Categories

`plugins/auto-categories` puts a category on the new emails of INBOX, as an IMAP keyword: `bills`, `school`, `bank`,
`shipping`, `account` (sign-ups, password resets, codes, new sign-ins), `social`, `promotions`. It runs before a
message list is read (at most every 30 seconds, 50 emails at a time; the first time the last 30 days). Quokka shows
them in the left column and on the rows, named in the person's language. When someone changes a category (the
"Category" menu of an email, or any client that sets keywords), it notices at the next look: it remembers the sender
(and the whole domain after two addresses) and learns the words. Nothing leaves the server; what it learned is in the
mailbox's storage. Its rules read Italian mail (the words in `Classifier.php`); for another language, add words.
Tests: `php plugins/auto-categories/tests/classifier_test.php`.

All of it is in the plugin, the interface too (`js/AutoCategories.js` adds the column, the labels on the rows, the
quick filters and the «Category» menu to SnappyMail's own views; names in its `langs/`, colours in its `css/`): the
core only knows that a `keyword=…` search is a quick filter, titled with the keyword's `MESSAGE_TAGS` name.

Each person chooses which categories to see in Settings → Categories (kept in the plugin's settings and sent with
the page as `AutoCategoriesHidden`). A category turned off disappears from the column, the
filters, the rows and the «Category» menu; the emails keep it, so turning it back on shows them again.

## Rules, automatic reply, snooze, send later

- **Rules and automatic reply**: `plugins/simple-rules` (Settings → Rules, per mailbox) writes them as the mailbox's
  Sieve script; the mail server applies them as each email arrives (its README).
- **Snooze** is upstream's `plugins/snooze` (the alarm clock on an open email; Italian in its `langs/it.json`): the
  email gets the keyword `Snoozed_<time>` and moves to the snooze folder, and comes back to INBOX unread when a list
  loads. Quokka adds (`plugins/quokka-extras`, hooks on `PluginSnoozeMessage`, `Later.php`): the folder is
  `Posticipate` (`Snoozed` in English), and the timer brings the emails back at that time with Quokka closed too.
  Emails snoozed before (kept by Message-ID) are given the keyword by the timer the first time.
- **Send later** is `plugins/send-later` (the «Later» button next to «Send», all in the plugin: its README). The
  email waits in the open mailbox's `Programmate` folder and leaves from the chosen identity's mailbox (an identity
  of another of the person's mailboxes: quokka-extras answers its hook `send-later.account`).
Both are done in the mailbox's session (before a message list) and, with Quokka closed, by the container's timer
(`.docker/quokka/timer.sh`, every minute, `?QuokkaTimer` with a key `setup.sh` makes at each start, `Later.php`),
which signs in as Dovecot's master user (`IMAP_MASTER_USER`).

## To do

As Outlook's flag: a starred email (IMAP `\Flagged`, which Outlook shows as its flag) is something to do.
«Da fare» in the column (`plugins/quokka-extras/js/Tasks.js`, a panel over the mail like the calendar; what it needs
of the core is `rl.quokka`, set in `dev/View/User/MailBox/FolderList.js`) lists the starred
emails of every folder of every mailbox (not Trash and Spam), read on the mail servers (`Later.php`, `FLAGGED`),
grouped by due date. A due date (the panel, or the bar an open starred email shows) is kept by Message-ID (folder and
uid when there is none), since IMAP has none: Outlook and phones show the flag, not the date. «Fatto» takes the star
off and puts `$Completed` (hidden in Quokka). A star taken off anywhere drops the due date the next time the list is
read. On the due day at 9 (the container's `TZ`) the devices with the notifications on get one, through
plugins/push-notifications, opening «Da fare». After a Pocket ID sign-in with Kooka, «anche in Kooka» puts the
deadline there too (`QuokkaExtrasToKooka`, one way: done in Kooka does not take the star off).

## Contacts

SnappyMail's address book, turned on by `setup.sh` (SQLite in the data volume, one per person: their main
mailbox), with its look redone (`Views/User/PopupsContacts.html`: a list, the contact beside it; on a phone one
after the other). Whoever an email is sent to is added (Settings → Contacts can turn it off), and the «To» field
suggests from it. After a Pocket ID sign-in the others of the family who use Quokka are suggested too
(`plugins/quokka-extras/FamilySuggestions.php`: their address in Wombat and the mailboxes they opened lately).

## Leaving a newsletter

An email with a `List-Unsubscribe` header shows «Unsubscribe» next to the sender. After a confirmation the
server reads the header again from the mailbox (the page never chooses where to write) and:
- **one-click** (RFC 8058: an https address and `List-Unsubscribe-Post: List-Unsubscribe=One-Click`, used by most
  big senders): sends the POST itself, to public addresses only. Done;
- otherwise, a **mailto**: the email to the list opens ready to send;
- otherwise, a **web page**: it opens, to confirm there.

## The family apps from an email

`plugins/quokka-extras/` (installed and turned on at every start by `setup.sh`). On an email in «Bills»
Quokka reads the amount, the due date and the period (`plugins/quokka-extras/js/MessageCards.js`) and offers:
- **Archive in Pelican**: the PDF attached (or the whole email as .eml) goes to Pelican's import queue, category home;
- **Reminder in Kooka**: a deadline (category money) on the due date, reminded 3 days before;
- **Not a bill**: takes the category off (plugins/auto-categories learns from it).

Quokka is an app of Wombat, like Kooka and Pelican, but it only asks (`plugins/quokka-sso/Hub.php`). After a sign-in
with Pocket ID it asks Wombat who the person is (`/api/service/whoami`, with the Pocket ID identity) and calls Kooka and
Pelican through Wombat (`/api/service/apps/<app>/families/<id>/…`), which holds the apps' keys and checks that the
person may use them in that family. One key in the container (`QUOKKA_HUB_KEY` = `WOMBAT_APP_QUOKKA_KEY`), nothing for
people to paste. The identity is kept in an encrypted cookie of the browser (key from `QUOKKA_SECRET`), bound to the
mailbox it opened, and forgotten at sign-out. A sign-in with address and password has none: there the family apps stay
off, because the mail server's password says nothing about who someone is in the family. Settings → Family apps shows
the link and, for whoever is in more than one family, which one to use.

With the link, the top bar has the family apps' switcher, the same as in the other apps (Wombat's home and the apps the
person uses in that family). And Quokka answers Wombat once: its home shows the unread emails of the person's
mailboxes (`?QuokkaHubSummary/<family>&user=<id>`, with the same key; only the counts of the inbox, read as Dovecot's
master user, `IMAP_MASTER_USER`). Quokka knows which mailboxes are whose from the last time that person opened it after a Pocket ID sign-in
(`_data_/_default_/quokka-hub/`, forgotten after 90 days).

## Sign in with Pocket ID

`plugins/login-oidc/`, a generic plugin (also proposed to SnappyMail, #2149; its README says how it works): «Sign in
with Pocket ID» under the usual form, OpenID Connect with PKCE, the mailbox password asked once **per device** and kept
encrypted with a key half of which only that device has (cookie `oidc_device`), the server's secret the other half;
a new device gives the password once or, if the person turned it on in Settings → Accesso (off by default), shows a
QR code scanned by a linked phone (nothing secret stays on the server meanwhile); Settings → Accesso lists the devices. `plugins/quokka-sso/` is only what
Quokka adds around it (its README): settings from `QUOKKA_*`, the old `?QuokkaSso…` addresses (Pocket ID's redirect
URI is still `?QuokkaSsoCallback`), the links made before (deleted at the container's start: the password once more per device), Wombat (`Hub.php`), the main
account changing.

## Under a finger (phone, tablet)

`plugins/quokka-extras/js/MessageList.js`: hold an email half a second to select it (a short vibration), then a tap selects or
deselects the others instead of opening them; a bar shows how many, with Read / Move / Archive / Delete and
"All". Swipe an email left: to the bin; right: to the archive (past a third of the row, otherwise it comes back).
SnappyMail's drag of an email onto a folder stays for the mouse.

## Security and privacy

Settings → Security and privacy (`plugins/quokka-security/`, `dev/Settings/User/Security.js`):
- **Two-step verification** for the usual sign-in: a TOTP code from an app (QR code or key), eight single-use
  backup codes shown once. The code is asked only after a right password, and only to who turned it on; Pocket ID
  and remembered devices don't ask for it. The secret is encrypted with a key from `QUOKKA_SECRET` (without it, the
  option says it is not available); turning it off or making new backup codes needs a current code. Five wrong codes
  lock the second step for ten minutes. Only "code missing" skips SnappyMail's 5-second delay on failed sign-ins.
- **Recent sign-ins**: the last 20 sign-ins (device, address, how, wrong codes). The address comes from `X-Real-IP`,
  which the proxy (NPM) sets.
- **Stolen passwords**, off unless each person turns it on: at each sign-in the password is looked up in Have I Been
  Pwned with k-anonymity (only 5 characters of its SHA-1 leave the server); if found, a warning once per session.
- **Privacy**: external images (moved here from General).

Every open email is also checked for signs of a scam (`plugins/quokka-extras/js/MessageCards.js`): a failed DMARC (or SPF without
DKIM) from the receiving server, a sender named like a bank, Poste Italiane, a courier… writing from another domain, a name
that is another address, links showing one of those companies' addresses but leading elsewhere or to a bare IP.
A red box lists the reasons, with «Move to spam» and «I trust this sender» (remembered on that device).

## Running it

`deploy/docker-compose.yml` is the stack for Portainer, `deploy/.env.example` its settings, `deploy/README.md` the
steps (image, folder, NPM, Pocket ID). The settings:

| Variable | Default | |
|---|---|---|
| `MAIL_DOMAINS` | — | the domains people sign in with, e.g. `example.it` (space separated) |
| `IMAP_HOST` / `IMAP_PORT` | — / `993` | your mail provider's IMAP server (required) |
| `SMTP_HOST` / `SMTP_PORT` | — / `465` | its SMTP server (required) |
| `IMAP_SECURITY` / `SMTP_SECURITY` | `ssl` on 993/465 | `ssl`, `starttls` or `none` |
| `QUOKKA_HUB_URL` / `QUOKKA_HUB_KEY` | — | Wombat as Quokka's server reaches it, and the key (the same as `WOMBAT_APP_QUOKKA_KEY`, with `quokka` in `WOMBAT_APPS`): Kooka and Pelican from an email, for who signs in with Pocket ID |
| `QUOKKA_KOOKA_URL` | — | optional: Kooka's calendar inside Quokka for everyone (else its address comes from Wombat, for who signs in with Pocket ID) |
| `QUOKKA_OIDC_ISSUER` / `QUOKKA_OIDC_CLIENT_ID` / `QUOKKA_OIDC_CLIENT_SECRET` | — | Pocket ID (callback: `<QUOKKA_PUBLIC_URL>/?QuokkaSsoCallback`) |
| `QUOKKA_PUBLIC_URL` | — | Quokka's address, e.g. `https://mail.example.it` |
| `QUOKKA_SECRET` | — | at least 32 random characters (`openssl rand -hex 32`); changing it forgets the Pocket ID links |
| `SIEVE_HOST` / `SIEVE_PORT` / `SIEVE_SECURITY` | — / `4190` / `starttls` | ManageSieve, for Settings → Rules (plugins/simple-rules) |
| `PUSH_NOTIFICATIONS_SECRET` | — | your own Dovecot's push to Quokka (plugins/push-notifications), 24+ characters |
| `QUOKKA_OIDC_TOKEN_DOMAINS` | — | domains whose mailboxes open with the Pocket ID token, no password |
| `IMAP_MASTER_USER` / `IMAP_MASTER_PASSWORD` | — | Dovecot's master user: snooze and send later with Quokka closed, Wombat's unread counts |
| `QUOKKA_APP_PATH` | `./` | addresses relative to the page: works at a domain's root and behind a proxy with a prefix (`/proxy/8890/`) |
| `QUOKKA_TITLE` | `Quokka` | the name on the page |
| `QUOKKA_LANGUAGE` | `it` | |
| `TZ` | — | the time zone, e.g. `Europe/Berlin` (required by the compose) |
| `QUOKKA_ENCRYPTION` | `Off` | `On` brings back OpenPGP/GnuPG/S/MIME (keys in Settings → Security, sign and encrypt when writing) |
| `QUOKKA_ADMIN_PANEL` | `Off` | `On` opens SnappyMail's admin panel at `/?admin` (plugins, logs, cache) |

SnappyMail's admin panel (`/?admin`) is off unless `QUOKKA_ADMIN_PANEL=On`: `setup.sh` sets domains and the look at
every start. The plugins are turned on once, at the first start; after that the panel decides which are on (a plugin
added by a later image is turned on there by hand), and each plugin's settings are kept. Its first password is in the
data volume, `_data_/_default_/admin_password.txt`.
