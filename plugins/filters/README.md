# Filters

Settings → Filters in three ways to write the same thing, saved as the mailbox's **Sieve** script, so the mail
server applies it the moment each email arrives, with the webmail closed too, on any device:

- **Simple**: rules anyone understands, and the automatic reply.
  > **If** the sender contains `school.example` **→** move to **School**, star, tag `Kids`

  Conditions on the sender, the recipients, the subject, the text, any header, the size (all of them or any);
  actions: move to a folder, star, mark read, tags (with plugins/tags: the person's tags by name and colour),
  and under "More options" forward (keeping a copy or not), delete, reject, stop. Rules can be switched off,
  reordered, exported to a file and imported.
- **Advanced**: the person's own script as blocks (to come: SnappyMail's sieve-gui).
- **Sieve**: that script as text, checked by the server.

Two scripts: `filters` (active, written from the Simple rules and the automatic reply, carrying them as one comment
line) includes `my-filters` (the person's own) at the end. A script that was active before (SnappyMail's own Filters
page, another program's) becomes `my-filters` the first time something is saved, so nothing is lost.

## Setup

- The domain needs ManageSieve (Admin → Domains → the domain → Sieve). SnappyMail's own Filters page is hidden while
  the plugin is on: it would activate another script.
- The server needs the Sieve extensions the rules use (`fileinto imap4flags variables encoded-character`, and as
  needed `body regex copy reject vacation date relational include comparator-i;unicode-casemap`); Dovecot's
  Pigeonhole has them.
- The automatic reply is sent by the mail server: with Dovecot `submission_host` (or `sendmail_path`) must be set.

`php tests/sieve_test.php` prints the script written for a few rules.
