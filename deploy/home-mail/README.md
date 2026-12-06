# The family's own mail store (Dovecot next to Quokka)

The emails move home: the provider (Aruba, any provider) stays the address people write to and the way out, but
what arrives is brought home and kept here, on the same machine as Quokka. Then:

- people sign in to Quokka with Pocket ID and **no mailbox password** at all (Dovecot accepts the Pocket ID token);
- the rules and the automatic reply are the server's (Sieve): applied the moment an email arrives;
- the notifications leave the moment Dovecot delivers an email (Quokka's push-notifications plugin);
- snoozed emails come back and scheduled ones leave also with Quokka closed (Quokka signs in as Dovecot's master
  user);
- the provider keeps only what is still on its way.

```
provider ──fetchmail (every minute, then removed there)──▶ Dovecot ◀── Quokka, Pelican
    ▲                                                          │
    └──────── Postfix (signed in as the sender's mailbox) ◀────┘ (what people send, automatic replies)
```

Three containers in a second Portainer stack (`docker-compose.yml` here), on Quokka's `quokka` network: no port is
published, nothing goes through the LAN.

Below, `example.it` is your domain, `id.example.it` Pocket ID, `/srv/quokka` the folder of Quokka's stack, and
three example mailboxes: **casa@** (the family's main one), **mario@** (merged into casa's: its emails show up
there with its name as a chip) and **archivio@** (Pelican's archive, shared with casa).

## 1. The images

Postfix and fetchmail are two small images of this repository (Dovecot's is the official one). In the script that
builds the images, two more entries (`folder:image`, as the others):

    quokka/deploy/home-mail/postfix:quokka-postfix quokka/deploy/home-mail/fetchmail:quokka-fetchmail

then, with everything committed: `sh ~/push-images.sh quokka quokka-postfix quokka-fetchmail`.

## 2. Folders and files on the server

    sudo mkdir -p /srv/quokka/mail /srv/quokka/mail-config /srv/quokka/mail-secrets
    sudo chown 1000:1000 /srv/quokka/mail /srv/quokka/mail-secrets   # Dovecot and fetchmail run as user 1000

Into `/srv/quokka/mail-config` copy `dovecot.conf` and `before.sieve` from this folder, and make `users` and
`masters` from the `.example` files. In `dovecot.conf` replace `id.example.it` and `PUSH_SECRET`:

    openssl rand -hex 24          # → PUSH_SECRET here and PUSH_NOTIFICATIONS_SECRET in Quokka's stack

**users**: one line per mailbox. Who signs in with Pocket ID gets no password (`casa@example.it:::::::`): only the
token opens that mailbox. A mailbox read by something else (Pelican) or by a mail app gets one, hashed:

    docker run --rm --entrypoint /dovecot/bin/doveadm dovecot/dovecot:2.4.5 pw -s ARGON2ID

**masters**: Quokka's master user (`quokka`), with a long random password (`openssl rand -hex 24`), hashed the same way.
`allow_real_nets` keeps it to the Docker networks (`docker network inspect quokka` shows the exact subnet, if you
want it narrower).

**before.sieve**: one block per merged mailbox (mario → the `mailbox:mario@example.it` label).

Into `/srv/quokka/mail-secrets`, from the `.example` files (`chmod 600`, owner `1000:1000`):

- **fetchmailrc**: for each mailbox at the provider, where its INBOX goes (its own mailbox at home, or
  `casa+mario@` for a merged one) and, for the main one, its Spam (`casa+junk@` → Junk). `no keep`: fetched
  emails are removed at the provider.
- **sasl_passwd**: for each address that sends, its password at the provider (Postfix signs in as that mailbox).

These two hold the provider's passwords in clear: that is the price of fetching from it. They are readable only by
root and user 1000 on the server; keep them out of backups that leave the house, or encrypt those.

## 3. The stack

Portainer → Stacks → Add stack → `quokka-mail`, paste `docker-compose.yml`, variables:

    QUOKKA_REGISTRY=registry.example.com
    TZ=Europe/Rome
    MAIL_CONFIG=/srv/quokka/mail-config
    MAIL_SECRETS=/srv/quokka/mail-secrets
    MAIL_DATA=/srv/quokka/mail
    RELAY_HOST=[smtps.example.com]:465

**Before deploying**, comment out the `fetchmail` service (or deploy and stop `quokka-fetchmail` at once): it must
not start before the history is home (step 5), or it would fetch INBOX as new emails.

Check: `docker logs quokka-dovecot` ends with `starting up for imap, submission, lmtp, sieve`; `docker logs
quokka-postfix` with `starting the Postfix mail system`.

## 4. Pocket ID

The Quokka client in Pocket ID: nothing to change (the plugin asks for `offline_access` by itself; Pocket ID gives a
refresh token, kept encrypted on each device). Dovecot checks a token by calling Pocket ID's userinfo: it must
reach `https://id.example.it` from inside the container (`docker exec quokka-dovecot doveadm auth test …` fails with
a connection error otherwise; then an `extra_hosts` line in the stack pointing the name at the proxy's address).

## 5. The history (once)

Every folder of every mailbox, with its flags and dates, from the provider to Dovecot, with imapsync. It reads the
provider with each mailbox's password and writes home as the master user; it can be run again (what is
already there is skipped).

    docker run --rm --network quokka gilleslamiral/imapsync imapsync \
      --host1 imaps.example.com --ssl1 --user1 casa@example.it --password1 '…' \
      --host2 dovecot --port2 31143 --user2 'casa@example.it*quokka' --password2 '<master password>' \
      --automap --f1f2 'Spam=Junk' --nofoldersizes

For a merged mailbox, two runs into casa's: its INBOX into casa's INBOX with its label (the `\@` is needed), then
its other folders under a folder with its name:

    … --user1 mario@example.it … --user2 'casa@example.it*quokka' … \
      --folder INBOX --regexflag 's/$/ mailbox:mario\@example.it/'
    … --user1 mario@example.it … --user2 'casa@example.it*quokka' … \
      --exclude '^INBOX$' --subfolder2 mario

The switch, when the history is home: run imapsync **once more** for INBOX and Spam of each mailbox with
`--folder INBOX --folder Spam --delete1 --expunge1` (for a merged one, its INBOX with its `--regexflag` as above):
what arrived meanwhile comes home and leaves the provider. Then start `quokka-fetchmail`. From then on fetchmail brings each new email: `docker logs quokka-fetchmail` shows
`1 message for casa@example.it … flushed` for each one.

## 6. Quokka's stack

In Quokka's variables (`../.env.example`, "your own Dovecot"), then Update the stack:

    IMAP_HOST=dovecot
    IMAP_PORT=31143
    IMAP_SECURITY=none
    SMTP_HOST=dovecot
    SMTP_PORT=31587
    SMTP_SECURITY=none
    SIEVE_HOST=dovecot
    SIEVE_PORT=34190
    SIEVE_SECURITY=none
    PUSH_NOTIFICATIONS_SECRET=<the same as in dovecot.conf>
    QUOKKA_OIDC_TOKEN_DOMAINS=example.it
    IMAP_MASTER_USER=quokka
    IMAP_MASTER_PASSWORD=<the master's password, as in masters before hashing>

What changes for people:

- **Sign-in**: Pocket ID, no password asked any more; the devices that remembered one simply stop using it.
- **Other mailboxes**: no added accounts with the token (there would be no password to keep them with): another
  mailbox becomes a merged one (fetchmailrc, before.sieve), and an identity with its address to answer from it.
- **Notifications**: everyone turns them on again in Settings → Notifiche, once per device. The to-do reminders go
  to the same devices.
- **Rules and automatic reply**: Settings → Regole, written as Dovecot's Sieve script and applied as each email
  arrives.

## 7. Pelican

Pelican reads its archive from Dovecot: attach its container to the `quokka` network (Portainer → Containers →
pelican → Connected networks) and set `PELICAN_IMAP_HOST=dovecot`, `PELICAN_IMAP_PORT=31143`,
`PELICAN_IMAP_SECURITY=none`, `PELICAN_IMAP_PASSWORD=<archivio's password in users>`.

### Sharing a mailbox

So that casa sees Pelican's archive in Quokka (under "Condivise/archivio@example.it"):

    docker exec quokka-dovecot doveadm acl set -u archivio@example.it INBOX user=casa@example.it lookup read write write-seen insert

That shares the whole mailbox, its other folders too (also the ones made later, e.g. Pelican's
`PELICAN_IMAP_DONE_FOLDER`): `acl_defaults_from_inbox` in `dovecot.conf`. casa can read, flag and add emails there,
not delete them nor move them out; to allow that too, add `write-deleted expunge` to the command.

To stop sharing, every folder (a folder made while it was shared keeps its own copy of the rights; the errors about
folders never used, such as Drafts, are harmless, hence `2>/dev/null`):

    docker exec quokka-dovecot sh -c 'doveadm mailbox list -u archivio@example.it | while read -r m; do
      doveadm acl delete -u archivio@example.it "$m" user=casa@example.it 2>/dev/null; done'

## Backups

`/srv/quokka/mail` is the mail itself now: one file per email, so a copy of the folder (rsync, the NAS, …) is a
backup, also while Dovecot runs. With it `/srv/quokka/mail-config`, and `/srv/quokka/mail-secrets` only where it
stays private.

## Updating

The two images with Quokka's (`push-images.sh`, then Update with "Re-pull image"). Dovecot: `DOVECOT_TAG` (tested
with 2.4.5); read its release notes before moving it.
