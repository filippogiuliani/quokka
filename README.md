# Quokka

My customised version of [SnappyMail](https://github.com/the-djmaze/snappymail).

The mail engine, the IMAP/SMTP code and most of the interface are SnappyMail's, by DJ Maze and its contributors (and
RainLoop before them); Quokka adds a different look and the features below. Fixes that are useful to everyone are
sent upstream.

## What it adds

- **Every mailbox in one place**: all of them in the column with their folders, "All mailboxes" (inboxes, Sent,
  Trash… of every mailbox in one list), switching mailbox without reloading, search across every mailbox and
  folder; manage the folders and identities of any mailbox, and write from any of them.
- **Categories**: a small service (the *worker*) tags new emails as bills, school, bank, shipping, account, social,
  promotions, and learns when someone moves an email to another category. Its word lists are Italian.
- **Bills, scams, newsletters**: amount and due date read from a bill; a warning on emails that look like a scam;
  one-click unsubscribe (RFC 8058).
- **Notifications** of new emails also with the app closed (Web Push, sent by the worker).
- **Rules, automatic reply, snooze, send later**, done by the worker, so they work with any provider (also one
  without Sieve) and with the app closed: rules on new emails (move, mark read, star, category), a holiday reply
  (RFC 3834: never to lists or automatic emails), snoozed emails back in the inbox at a chosen time, emails sent at
  a chosen time.
- **To do**, as Outlook's flagged emails: the starred emails of every mailbox and folder in one list, with due dates,
  a notification on the day and «Done»; optionally the deadline in Kooka too.
- **Contacts**: an address book with suggestions while writing (whoever you write to is added), vCard/CSV import
  and export; after a Pocket ID sign-in the others of the family are suggested too.
- **Phones**: a bottom bar, swipe to archive or delete, hold to select.
- **Sign-in**: with an OpenID Connect provider such as Pocket ID (the mailbox password is asked once per device and
  kept encrypted with a key half of which only that device has), two-step verification (TOTP) for the usual sign-in, recent sign-ins, a check of the password against
  known breaches (opt-in).
- **Integrations** (optional): a calendar inside the webmail and invitations saved there, a deadline or a document
  sent from an email to other self-hosted apps (Kooka, Pelican, through Wombat).

## To do

- **Undo send**: a few seconds to change one's mind after "Send".
- **Canned replies**: saved texts to put in an email.
- **Contacts on phones and computers**: a CardDAV server (next to Kooka's CalDAV, with the same app passwords), so
  the address book syncs with phones; Quokka would sync with it too.

## Running it

Two Docker images, `quokka` and `quokka-worker`: see [deploy/README.md](deploy/README.md) for the stack, the
settings and the steps. [QUOKKA.md](QUOKKA.md) explains how the code is organised, what changed from SnappyMail and
how each feature works.

## Branches

- `quokka`: Quokka (this README).
- `master`: SnappyMail as it is upstream. Its releases are merged into `quokka`.

## Licence

GNU Affero General Public License v3, like SnappyMail: see [LICENSE](LICENSE). Whoever uses Quokka over a network
may ask for its source: this repository. The original copyright notices are kept. Fonts: Inter and Fredoka (SIL
Open Font License).

For SnappyMail itself (documentation, support, releases): https://github.com/the-djmaze/snappymail and
https://snappymail.eu.
