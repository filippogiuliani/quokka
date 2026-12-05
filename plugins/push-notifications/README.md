# Push notifications

Notifications of new emails on the person's devices (phone, computer), also with the webmail closed, sent the
moment the mail server delivers them. It needs your own **Dovecot** (2.3 or 2.4): a mail server you don't run (a
hosting provider's) can't tell SnappyMail that an email arrived.

## How it works

- In Settings → Notifications, each person turns them on, separately on each device and for each mailbox. The
  browser makes a Web Push subscription; the plugin keeps it and registers the mailbox in Dovecot (IMAP METADATA
  `/private/vendor/vendor.dovecot/http-notify`), which from then on tells the plugin about each new email in INBOX.
  When the last device of a mailbox turns them off, the registration goes away.
- Dovecot's `push_notification` plugin (OX driver) calls `index.php?PushNotificationsNotify` with sender, subject and
  UID; the plugin sends a Web Push to that mailbox's devices: the sender as title, the subject as text, a click
  opens the email. Devices whose browser dropped the subscription (404/410) are forgotten.
- Web Push as RFC 8030/8291/8292, with PHP's openssl and hash only: the payload is encrypted for each device
  (aes128gcm), the server signs with its own VAPID key, made at the first use and kept in the data folder. Nothing to
  install, no external service besides the browsers' push services.
- Dovecot's call carries Basic auth (user `dovecot`, the plugin's secret): anything else is refused.
- The service worker is served by the plugin (`?PushNotificationsWorker`), at the root of the webmail.
- When it's turned on, the device receives a test notification, so the person knows it works.

## Setup

1. Enable the plugin and give it a **secret**: at least 24 random characters (`openssl rand -hex 24`), in the
   plugin's settings ("Dovecot's password") or in the environment variable `PUSH_NOTIFICATIONS_SECRET`. "Contact
   for the push services" is the VAPID contact (`mailto:postmaster@example.com`); push services may use it to reach
   you.
2. The domain's IMAP must not hide `METADATA` (Admin → Domains → the domain → "Disabled capabilities").
3. Dovecot, where it delivers (LMTP or LDA). Dovecot 2.4:

   ```
   mail_attribute {
     dict file {
       path = %{home}/dovecot-attributes
     }
   }
   imap_metadata = yes

   protocol lmtp {
     mail_plugins {
       notify = yes
       push_notification = yes
     }
   }
   push_notification ox {
     ox_url = https://dovecot:SECRET@mail.example.com/index.php?PushNotificationsNotify
   }
   ```

   Dovecot 2.3:

   ```
   mail_attribute_dict = file:%h/dovecot-attributes
   protocol imap {
     imap_metadata = yes
   }
   protocol lmtp {
     mail_plugins = $mail_plugins notify push_notification
   }
   plugin {
     push_notification_driver = ox:url=https://dovecot:SECRET@mail.example.com/index.php?PushNotificationsNotify
   }
   ```

   The URL must name `index.php`: Dovecot sends a `PUT`, which web servers refuse on `/` (405). It may well be an
   internal address (`http://snappymail:8888/index.php?…` in the same Docker network): only Dovecot calls it.

## Notes

- The webmail must be on HTTPS (browsers allow Web Push only there).
- iPhone and iPad: only once the webmail is added to the Home Screen (iOS 16.4 or later); the tab says so.
- A device offline for more than a day misses the notification (the email is there all the same).
- Only new emails delivered into INBOX notify: an email moved or copied there by a client does not, and neither do
  those that a Sieve rule files elsewhere. One a rule marks as read but leaves in INBOX still does (Dovecot's
  notification doesn't say how the email is flagged).
- What the notification contains goes, encrypted, through the browser's push service (Google, Mozilla, Apple): only
  the device can read it.

## For other plugins

- `push-notifications.settings (array &$aSettings)`: fill the settings (e.g. from the environment).
- `push-notifications.payload (array &$aPayload, string $sEmail, array $aEvent)`: change a notification before it
  goes (`title`, `body`, `tag`, `url`, `icon`, `badge`); `$aEvent` is what Dovecot sent.
- The tab fires a `push-notifications` event on `window` (`detail: {on, mailbox}`) when they're turned on or off.
