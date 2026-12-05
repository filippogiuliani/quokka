# Simple rules

Rules anyone can write, and the automatic reply for holidays, in one page (Settings → Rules):

> **If** the sender contains `school.example` **then** move to `School`, mark as read, star it

They are saved as the mailbox's **Sieve** script, so the mail server applies them the moment each email arrives,
also with the webmail closed, on any device.

## How it works

- A rule applies when each condition it has matches: the sender, the recipients (To, Cc) or the subject contain a
  text (case does not count). What it does: move to a folder, mark read, star, and optionally put a label (see
  below). The first rule that moves wins (an email is in one folder), the first label wins, read and starred add up.
  Rules without a condition (they would take every email) or without an action are left out when saving.
- The automatic reply: between two dates (both optional), with your name, a subject (empty: "Re: " and the email's
  subject) and a text. Each sender gets it once every 7 days, never mailing lists, newsletters (`List-Id`,
  `List-Unsubscribe`), robots (`no-reply@…`, `mailer-daemon@…`), automatic emails, nor who wrote to you only in Bcc.
- The script (`simple-rules`) is the only place they are kept: a comment line in it carries what the page shows. It
  becomes the mailbox's active script when saved.
- Each of the person's mailboxes (the main one and the added ones) whose domain has Sieve can be chosen in the page.

## Setup

- The domain needs ManageSieve (Admin → Domains → the domain → Sieve), and the server the Sieve extensions
  `fileinto imap4flags variables encoded-character vacation date relational regex` (Dovecot's Pigeonhole has them).
- The automatic reply is sent by the mail server: with Dovecot, `submission_host` (or `sendmail_path`) must be set,
  and `sieve_vacation_send_from_recipient = yes` if the relay signs in per sender.
- "Hide the Filters page" (on by default): SnappyMail's own Filters page writes another script, and activating it
  would switch these rules off. Turn it off only if people should use both (and know which one is active).

## For other plugins

`simple-rules.labels (array &$aLabels)`: the labels a rule can put on an email (IMAP keywords):

```php
$aLabels['keys'] = array('bills', 'school');     // shown by their MESSAGE_TAGS/<key> translation when there is one
$aLabels['noReply'] = array('promotions');       // emails with these labels get no automatic reply
$aLabels['title'] = 'MY_PLUGIN/CATEGORY';        // optional: the column's name and its "none" (lang keys)
$aLabels['none'] = 'MY_PLUGIN/NO_CATEGORY';
```

With no labels the page has no label column.
