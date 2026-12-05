# Putting Quokka on the server

One container, **quokka** (the webmail). Its image is built from the `quokka` branch and pushed to your registry
(`QUOKKA_REGISTRY`); the server runs it with `docker-compose.yml` as a Portainer stack, behind Nginx Proxy Manager.

Optionally the emails can move home too: a Dovecot next to Quokka keeps them, the provider stays the address and the
way out, people sign in with Pocket ID and no password, rules and notifications act the moment an email arrives.
That is a second stack: [home-mail/README.md](home-mail/README.md).

## 1. The images

From the development machine, with everything committed:

    sh ~/push-images.sh quokka

The image gets two tags, the commit (e.g. `3a4568e`) and `latest`. To pin a version, set `QUOKKA_TAG` to the commit.

## 2. On the server

    sudo mkdir -p /srv/quokka/data
    openssl rand -hex 32                               # → QUOKKA_SECRET: keep a copy in the password manager

`/srv/quokka/data` needs nothing: Quokka's container gives it to its own user at every start.

## 3. What works by itself

Nothing runs next to Quokka: what it does in the background happens in its own container.
- **Categories** (plugins/auto-categories): the new emails of INBOX get one when the webmail loads a list (the first
  time, those of the last 30 days); a category changed by hand teaches the next emails from that sender.
- **Snooze** (plugins/snooze), **send later** (plugins/send-later), **to do** (plugins/quokka-extras): a timer in the container looks every minute. To
  do it with Quokka closed it signs in as your own Dovecot's master user (`IMAP_MASTER_USER`,
  [home-mail](home-mail/README.md)); without one, snoozed emails come back and scheduled ones leave while their
  mailbox is open in Quokka.

## 4. The stack

Portainer → Stacks → Add stack → name `quokka`, paste `docker-compose.yml`, then in "Environment variables" →
"Advanced mode" paste `.env.example` filled in. Deploy.

Check: `docker logs quokka` ends with nginx/php started and `[INFO] Quokka: …` lines.

## 5. Nginx Proxy Manager

- Attach the NPM container to the `quokka` network (Portainer → Containers → npm → Connected networks → `quokka`).
- Proxy host `mail.example.it` → scheme `http`, host `quokka`, port `8888`; SSL with Let's Encrypt, Force SSL,
  HTTP/2. "Block common exploits" can stay on.
- Attachments up to 25 MB: if NPM refuses bigger uploads, in the host's Advanced tab: `client_max_body_size 30m;`

NPM sends `X-Real-IP`, which is how Settings → Security and privacy → Recent sign-ins shows where a sign-in came from.

## 6. Pocket ID (optional)

In Pocket ID: a new OIDC client "Quokka", callback `https://mail.example.it/?QuokkaSsoCallback`, confidential
(with a secret). Put its issuer, id and secret in `QUOKKA_OIDC_*` and update the stack. The first time, each person
signs in with Pocket ID and gives their mailbox's password once **on each device**; after that Pocket ID is enough
there. The password is kept encrypted for that device only: the key needs a random half that only the device has.

## 7. First sign-in

- SnappyMail's admin panel (`/?admin`) is off: domains, plugins and the look come from these settings at every start.
  To read logs or clear the cache, `QUOKKA_ADMIN_PANEL=On` opens it; its first password is in
  `/srv/quokka/data/_data_/_default_/admin_password.txt` (change it and turn on its two-step code), then turn it off again.
  Change it, or turn the panel off in it once everything works.
- Open a mailbox and look at the left column: Sent, Drafts, Spam, Trash and Archive should be there. If
  one is missing or wrong (the usual names, in English and Italian, are recognised automatically), Settings → Folders → System
  folders.

## 8. Notifications with Quokka closed

They need your own Dovecot ([home-mail](home-mail/README.md)): it tells Quokka of each email the moment it delivers it,
and Quokka sends the notification (plugins/push-notifications); the due-day reminders of «Da fare» go the same way.
Each person turns them on in **Settings → Notifiche**, device by device. Quokka must be opened over **https**
(browsers allow notifications only there); on iPhone and iPad, added to the Home Screen (iOS 16.4 or later) and
opened from there. While Quokka is open in a tab, its own notifications work with any provider.

## 9. Every mailbox in the column

With more than one mailbox (Settings → Accounts), the column shows each of them with its folders, as Outlook does,
each one closed or open. Choosing a folder of another mailbox switches to that mailbox. The folders and unread counts
of the mailboxes not shown are read from their servers every minute while Quokka is open (the system folders are
found by their special-use flag or the usual names). An added mailbox can be **merged** into the main one: its new
emails (and, if asked, the old ones) move to the main INBOX while that is open, each with the mailbox's label.

## 10. Calendar and invitations (Kooka)

For whoever signs in with Pocket ID and uses Kooka in their family in Wombat (or for everyone, with `QUOKKA_KOOKA_URL`
set), the column and the phone's bottom menu have **Calendario**: Kooka's calendar in a panel inside Quokka ("Posta" goes back to the mail). Kooka must allow it: `KOOKA_EMBED_FROM=<Quokka's address>` in Kooka's
environment (and both on the same domain, e.g. kooka.example.com and quokka.example.com, so the Kooka sign-in is kept).
An email with an invitation (.ics) shows a card: the event at the local time (`TZ`), what the person already has in
Kooka at that time, and **Accetta / Forse / Rifiuta** (saved in Kooka, and the answer goes to the organiser from the
person's own mailbox) or **Aggiungi al calendario** for a plain .ics.

## 11. Kooka and Pelican through Wombat

Quokka reaches Kooka and Pelican through Wombat, as the other apps do: no personal tokens.
1. A key: `python3 -c 'import secrets; print(secrets.token_urlsafe(32))'`.
2. In Wombat's stack: `quokka` in `WOMBAT_APPS`, `WOMBAT_APP_QUOKKA_URL=<Quokka's address>`, `WOMBAT_APP_QUOKKA_KEY=<the key>`.
   Then in Wombat → Family, give the members access to Quokka (new members get it by themselves).
3. Here: `QUOKKA_HUB_URL=<Wombat's address>` (the public one, or `http://wombat:3004` with Quokka attached to Wombat's
   network) and `QUOKKA_HUB_KEY=<the key>`.

It works for whoever signs in with **Pocket ID** (the same Pocket ID as Wombat): Quokka asks Wombat who they are and
which apps they use in which family. With address and password the family apps stay off. Kooka and Pelican must know the
family: each person signs in there once with Pocket ID.

Wombat's home also shows the unread emails: Wombat asks Quokka at `WOMBAT_APP_QUOKKA_URL` (or
`WOMBAT_APP_QUOKKA_INTERNAL_URL`, when Wombat reaches Quokka by another address), so Wombat's container must reach it.
Quokka reads the counts as your Dovecot's master user (`IMAP_MASTER_USER`): without it Wombat shows none.

## 12. Rules, automatic reply, snooze, send later

**Settings → Regole** (plugins/simple-rules) writes the rules and the automatic reply of each mailbox as its Sieve
script, applied by the mail server as each email arrives: it needs ManageSieve (`SIEVE_HOST`, e.g. your own Dovecot).
The alarm clock on an open email snoozes it (plugins/snooze), **Più tardi** next to «Invia» sends one later (section 3); the first time,
each mailbox gets the folders `Posticipate` and `Programmate`. Scheduled emails leave through the mailbox's SMTP server
(`SMTP_HOST`).

## 13. To do

**Da fare** in the column: the starred emails of all the mailboxes, with due dates and a notification at 9 (`TZ`) on
the due day (to the devices with the notifications on). Nothing to set up.

## 14. Contacts

The address book is on: one per person, in `QUOKKA_DATA`. Whoever an email is sent to is added; **Rubrica** in the
menu at the top right imports a vCard or CSV (from Gmail, Outlook, a phone). After a Pocket ID sign-in, the others of
the family who use Quokka are suggested in «A» too.

## Updating

`sh ~/push-images.sh quokka`, then Portainer → the stack → Update, with "Re-pull image". Settings, contacts, what
the categories learned, snoozed and scheduled emails and the encrypted links are in the data folder and stay.

## Backups

`/srv/quokka/data`. The mail itself stays at your mail provider. Without
`QUOKKA_SECRET` the encrypted parts of a backup can't be read: that is the point, so keep the key apart.
