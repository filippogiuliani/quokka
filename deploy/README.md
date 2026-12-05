# Putting Quokka on the server

Two containers: **quokka** (the webmail) and **quokka-worker** (the categories). Both images are built from the
`quokka` branch and pushed to your registry (`QUOKKA_REGISTRY`); the server runs them with `docker-compose.yml` as a
Portainer stack, behind Nginx Proxy Manager.

Optionally the emails can move home too: a Dovecot next to Quokka keeps them, the provider stays the address and the
way out, people sign in with Pocket ID and no password, rules and notifications act the moment an email arrives.
That is a second stack: [home-mail/README.md](home-mail/README.md).

## 1. The images

From the development machine, with everything committed:

    sh ~/push-images.sh quokka quokka-worker

Each image gets two tags, the commit (e.g. `3a4568e`) and `latest`. To pin a version, set `QUOKKA_TAG` to the commit.

## 2. On the server

    sudo mkdir -p /srv/quokka/data /srv/quokka/worker
    sudo chown 1000:1000 /srv/quokka/worker        # the worker runs as user 1000
    openssl rand -hex 32                               # → QUOKKA_SECRET: keep a copy in the password manager

`/srv/quokka/data` needs nothing: Quokka's container gives it to its own user at every start.

## 3. The worker's mailboxes

Nothing to do: every time someone signs in to Quokka, Quokka passes the mailboxes in their **Settings → Accounts**
(the main one and the added ones) to the worker, which keeps the passwords encrypted with `QUOKKA_SECRET` in its data
folder and reads those mailboxes from then on (categories, notifications). A changed password reaches it at the next
sign-in.

Optionally, for a mailbox nobody opens in Quokka, an `accounts.json` with the passwords **encrypted** (plain ones are
refused), set as `WORKER_ACCOUNTS`:

    docker run --rm -it -e QUOKKA_SECRET=<the same value> <your registry>/quokka-worker encrypt

    [
      {"user": "mario@example.it", "password": "enc:v1:…"}
    ]

    sudo chown 1000:1000 /srv/quokka/accounts.json && sudo chmod 600 /srv/quokka/accounts.json

### The worker's key (Tang, optional and recommended)

The worker signs in to the mailboxes by itself, also at night, so it keeps their passwords. Without Tang they are
encrypted with `QUOKKA_SECRET`: a backup of `WORKER_DATA` alone gives nothing away, but the server (data and stack
together) does. With a [Tang](https://github.com/latchset/tang) server on **another** machine of the house they are
encrypted with a main key too, which no disk keeps: at each start the worker rebuilds it with Tang's help
(worker/tang.py). A backup, the stolen disk or the stolen server, away from the house's network, open nothing.
Tang itself keeps nothing about the worker: that machine alone opens nothing either. (Whoever controls the running
server can still read the passwords from memory: so can any service that signs in to mailboxes by itself.)

On the other machine, e.g. a Debian LXC container on Proxmox (Tang needs very little):

    apt update && apt install -y tang
    systemctl edit tangd.socket        # in the editor:  [Socket]  ListenStream=  ListenStream=7500
    systemctl enable --now tangd.socket
    tang-show-keys 7500                # the thumbprint for WORKER_TANG_THP

Keep port 7500 reachable from the Quokka server only (the house's network, never published to the internet). Then
set `WORKER_TANG_URL=http://<that machine>:7500` and `WORKER_TANG_THP` in the stack. At the next start
`docker logs quokka-worker` says `main key made and bound to Tang …`: the passwords already kept are sealed again
with it, and `WORKER_DATA/tang.json` keeps the binding (useless without Tang; back it up with the rest).
When Tang does not answer, the worker waits and reads no mailbox (`Tang … does not answer: waiting for it`) and
goes on by itself as soon as it does; the container shows unhealthy after 10 minutes. Losing the Tang machine
loses only the kept passwords: delete `tang.json`, and they come back as people sign in to Quokka again.

## 4. The stack

Portainer → Stacks → Add stack → name `quokka`, paste `docker-compose.yml`, then in "Environment variables" →
"Advanced mode" paste `.env.example` filled in. Deploy.

Check: `docker logs quokka` ends with nginx/php started and `[INFO] Quokka: …` lines; `docker logs quokka-worker`
says `worker: categories …` and, within a minute, `N sorted` for each mailbox.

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

With your own Dovecot ([home-mail](home-mail/README.md)) Quokka sends them itself, the moment Dovecot delivers an
email (plugins/push-notifications), and the worker's reminders go the same way. Otherwise the worker sends them (worker/push.py): every person turns them on in **Settings → Notifiche**, mailbox by mailbox and
device by device, and chooses how often (as soon as an email arrives, or every 5, 10, 15, 30, 60 minutes; always one
notification per email, like Gmail). Nothing else to set up, as long as:

- the worker and Quokka are on the same Docker network (`quokka` in this compose: Quokka reaches it at
  `QUOKKA_WORKER_URL`, by default `http://quokka-worker:8025`; that port is never published) and share `QUOKKA_SECRET`;
- the person signed in to that mailbox in Quokka at least once since this version (that is how the worker learns it);
- Quokka is opened over **https** (browsers allow notifications only there);
- on iPhone and iPad, Quokka is added to the Home Screen (iOS 16.4 or later) and opened from there.

The worker makes its notification key once and keeps it in `WORKER_DATA` (`vapid_private.pem`): keep it with the
backups, or every device has to turn the notifications on again.

## 9. Every mailbox in the column

With more than one mailbox (Settings → Accounts), the column shows each of them with its folders, as Outlook does,
each one closed or open. Choosing a folder of another mailbox switches to that mailbox. The folders and unread counts
of the mailboxes not shown come from the worker, which keeps an index of each INBOX and system folder
(worker/inbox.py, in `WORKER_DATA`; the system folders are found by their special-use flag or the usual names, and
only read): the same network and `QUOKKA_SECRET` as the notifications, nothing else to set up. `INDEX_DAYS` on the
worker (default 60) says how far back it goes.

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

## 12. Rules, automatic reply, snooze, send later

The worker does them (the mail provider may have no filters of its own; with your own Dovecot, rules and automatic
reply are its Sieve script instead, applied as each email arrives: [home-mail](home-mail/README.md)): **Settings → Regole** for the rules and the
automatic reply of each mailbox, the alarm clock on emails to snooze them, **Più tardi** next to «Invia» to send one
later. The automatic reply and the scheduled emails leave from the worker: it needs `SMTP_HOST` (and `SMTP_PORT`,
`SMTP_SECURITY`, as Quokka's), and signs in with each mailbox's own password. The first time, each mailbox gets the
folders `Posticipate` and `Programmate`.

## 13. To do

**Da fare** in the column: the starred emails of all the mailboxes, with due dates and a notification at 9 on the due
day (to the devices with the notifications on). The worker does it: nothing to set up.

## 14. Contacts

The address book is on: one per person, in `QUOKKA_DATA`. Whoever an email is sent to is added; **Rubrica** in the
menu at the top right imports a vCard or CSV (from Gmail, Outlook, a phone). After a Pocket ID sign-in, the others of
the family who use Quokka are suggested in «A» too.

## Updating

`sh ~/push-images.sh quokka quokka-worker`, then Portainer → the stack → Update, with "Re-pull image". Settings,
contacts, what the worker learned and the encrypted links are in the data folders and stay.

## Backups

`/srv/quokka/data`, `/srv/quokka/worker`, `/srv/quokka/accounts.json`. The mail itself stays at your mail provider. Without
`QUOKKA_SECRET` the encrypted parts of a backup can't be read: that is the point, so keep the key apart.
