#!/bin/sh
# Quokka: settings from the environment, applied at every start (after upstream's entrypoint made the config).
#   QUOKKA_TITLE        page title (default "Quokka")
#   QUOKKA_LANGUAGE     default language (default "it")
#   MAIL_DOMAINS       the domains people sign in with, space separated (e.g. "example.it example.com")
#   IMAP_HOST / IMAP_PORT   the mail provider's IMAP server (required with MAIL_DOMAINS) / default 993 (SSL)
#   SMTP_HOST / SMTP_PORT   its SMTP server (required with MAIL_DOMAINS) / default 465 (SSL)
#   IMAP_SECURITY / SMTP_SECURITY   ssl | starttls | none (default: ssl on 993 and 465, starttls otherwise)
#   SIEVE_HOST / SIEVE_PORT / SIEVE_SECURITY   the mail server's ManageSieve, e.g. your own Dovecot: Settings → Rules
#                       (rules and automatic reply, plugins/simple-rules) are its Sieve script, applied as the emails
#                       arrive; empty = no rules (default port 4190, starttls)
#   PUSH_NOTIFICATIONS_SECRET   with your own Dovecot: it posts each new email to Quokka (push_notification, OX
#                       driver, ox_url = http://dovecot:<this>@quokka:8888/index.php?PushNotificationsNotify) and Quokka notifies
#                       the devices at once (plugins/push-notifications); 24+ characters
#   IMAP_MASTER_USER / IMAP_MASTER_PASSWORD   your own Dovecot's master user (signs in as "address*user"): snoozed
#                       emails come back and scheduled ones go out also with Quokka closed, and Wombat shows the
#                       unread counts; without, those happen only while the mailbox is open in Quokka
#   QUOKKA_OIDC_TOKEN_DOMAINS   domains whose mailboxes open with the Pocket ID token, no password (their IMAP and
#                       SMTP servers must accept it, e.g. your own Dovecot); space separated, * for all
#   QUOKKA_OIDC_MAILBOX_CLAIM   the Pocket ID claim with the person's mailbox, when it is not their email there (a
#                       custom claim, e.g. "mailbox"; Dovecot's username_attribute the same); empty: email
set -eu
DATA=/var/lib/snappymail/_data_/_default_
INI=$DATA/configs/application.ini
TITLE=${QUOKKA_TITLE:-Quokka}
LANGUAGE=${QUOKKA_LANGUAGE:-it}
IMAP_HOST=${IMAP_HOST:-}
IMAP_PORT=${IMAP_PORT:-993}
SMTP_HOST=${SMTP_HOST:-}
SMTP_PORT=${SMTP_PORT:-465}
SIEVE_HOST=${SIEVE_HOST:-}
SIEVE_PORT=${SIEVE_PORT:-4190}
if [ -n "${MAIL_DOMAINS:-}" ] && { [ -z "$IMAP_HOST" ] || [ -z "$SMTP_HOST" ]; }; then
    echo "[ERROR] Quokka: MAIL_DOMAINS is set but IMAP_HOST or SMTP_HOST is missing (your mail provider's servers)" >&2
    exit 1
fi

# key = value inside one [section] of application.ini
set_ini() {
    if sed -n "/^\[$1\]/,/^\[/p" "$INI" | grep -q "^$2 = "; then
        sed -i "/^\[$1\]/,/^\[/ s|^$2 = .*|$2 = $3|" "$INI"
    else
        # a key the installed application.ini does not have yet (a newer SnappyMail option): added under its section
        sed -i "/^\[$1\]/a $2 = $3" "$INI"
    fi
}

echo "[INFO] Quokka: title, theme and language"
set_ini webmail title "\"$TITLE\""
set_ini webmail loading_description "\"$TITLE\""
set_ini webmail theme '"Quokka"'
# Encryption (OpenPGP, GnuPG, and with them S/MIME and Mailvelope in the settings): off by default, QUOKKA_ENCRYPTION=On to have it
if [ "${QUOKKA_ENCRYPTION:-Off}" = "On" ]; then crypto=On; else crypto=Off; fi
set_ini security openpgp "$crypto"
set_ini security gnupg "$crypto"
# SnappyMail's admin panel (/?admin): off, since this file sets domains and the look at every start; QUOKKA_ADMIN_PANEL=On
# opens it (which plugins are on, their settings, logs, cache), protected by the password in _data_/_default_/admin_password.txt
if [ "${QUOKKA_ADMIN_PANEL:-Off}" = "On" ]; then admin=On; else admin=Off; fi
set_ini security allow_admin_panel "$admin"
echo "[INFO] Quokka: admin panel ${admin}"
# addresses relative to the page: the same image works at the root of a domain and behind a proxy that serves it
# under a prefix (https://example.it/proxy/8890/); QUOKKA_APP_PATH sets an absolute one when needed
set_ini webmail app_path "\"${QUOKKA_APP_PATH:-./}\""
set_ini webmail language "\"$LANGUAGE\""
set_ini webmail allow_user_background 'Off'
# the check for new emails (Settings → General, per mailbox): from 1 minute, not upstream's 5
set_ini webmail min_refresh_interval 1
set_ini webmail allow_themes 'Off'          # one look for everyone: the Quokka theme (no Themes page)
set_ini webmail allow_additional_accounts 'Off'   # one mailbox per person (others are merged into it: deploy/home-mail)
set_ini webmail popup_identity 'Off'      # no "set up your identity" window after the first sign-in
set_ini webmail message_read_delay 0     # an email opened is read at once (upstream waits 5 seconds)
set_ini login allow_languages_on_login 'Off'
# the address book: one per person (their main mailbox), in an SQLite file in the data volume; whoever an email is
# sent to is saved in it (Settings → Contacts can turn that off), and the "To" field suggests from it
set_ini contacts enable 'On'
set_ini contacts type '"sqlite"'
set_ini contacts allow_sync 'Off'
set_ini defaults contacts_autosave 'On'
# a preview line in the list also for mailboxes whose server has no PREVIEW (RFC 8970), e.g. the provider's ones
set_ini imap message_list_force_preview 'On'
# the list grouped by day ("Oggi", "Ieri"), no checkboxes (they can be turned on in Settings)
set_ini defaults mail_list_grouped 'On'
set_ini defaults view_use_checkboxes 'Off'

# 1 = SSL/TLS from the start, 2 = STARTTLS, 0 = none (only for a test server on the same machine)
security() {
    case "$2" in ssl) echo 1 ;; starttls) echo 2 ;; none) echo 0 ;;
        *) case "$1" in 993|465) echo 1 ;; *) echo 2 ;; esac ;; esac
}

first=""
for domain in ${MAIL_DOMAINS:-}; do
    [ -n "$first" ] || first=$domain
    echo "[INFO] Quokka: mail server for $domain: IMAP $IMAP_HOST:$IMAP_PORT, SMTP $SMTP_HOST:$SMTP_PORT"
    cat > "$DATA/domains/$domain.json" <<EOF
{
    "IMAP": {
        "host": "$IMAP_HOST", "port": $IMAP_PORT, "type": $(security "$IMAP_PORT" "${IMAP_SECURITY:-}"), "timeout": 300,
        "shortLogin": false, "lowerLogin": true, "sasl": ["PLAIN", "LOGIN"],
        "ssl": {"verify_peer": true, "verify_peer_name": true, "allow_self_signed": false, "SNI_enabled": true,
                "disable_compression": true, "security_level": 1},
        "disabled_capabilities": [$([ -z "${PUSH_NOTIFICATIONS_SECRET:-}" ] && printf '"METADATA", ')"OBJECTID", "STATUS=SIZE"],
        "use_expunge_all_on_delete": false, "fast_simple_search": true, "force_select": false,
        "message_all_headers": false, "message_list_limit": 10000, "search_filter": ""
    },
    "SMTP": {
        "host": "$SMTP_HOST", "port": $SMTP_PORT, "type": $(security "$SMTP_PORT" "${SMTP_SECURITY:-}"), "timeout": 60,
        "shortLogin": false, "lowerLogin": true, "sasl": ["PLAIN", "LOGIN"],
        "ssl": {"verify_peer": true, "verify_peer_name": true, "allow_self_signed": false, "SNI_enabled": true,
                "disable_compression": true, "security_level": 1},
        "useAuth": true, "setSender": false, "usePhpMail": false
    },
    "Sieve": {"host": "$SIEVE_HOST", "port": $SIEVE_PORT, "type": $(security "$SIEVE_PORT" "${SIEVE_SECURITY:-}"), "timeout": 10,
              "enabled": $([ -n "$SIEVE_HOST" ] && echo true || echo false)},
    "whiteList": ""
}
EOF
    chown www-data:www-data "$DATA/domains/$domain.json"
done
# Signing in with just the name ("mario") means the first domain
[ -z "$first" ] || set_ini login default_domain "\"$first\""

# The family apps from an email (plugins/quokka-extras): installed and turned on at every start, so an update of the
# image brings its new version; Wombat's address and key reach PHP through php-fpm (which hides the environment)
secret=${QUOKKA_SECRET:-}
[ -z "${QUOKKA_OIDC_ISSUER:-}" ] || [ ${#secret} -ge 32 ] || echo "[WARN] Quokka: QUOKKA_SECRET must be at least 32 characters: Pocket ID sign-in is off"
# the name before 2026-11 (doTrack) still works
QUOKKA_KOOKA_URL=${QUOKKA_KOOKA_URL:-${QUOKKA_DOTRACK_URL:-}}
export QUOKKA_KOOKA_URL
hubkey=${QUOKKA_HUB_KEY:-}
if [ -n "${QUOKKA_HUB_URL:-}" ] && [ ${#hubkey} -ge 24 ] && [ -n "${QUOKKA_OIDC_ISSUER:-}" ]; then
    echo "[INFO] Quokka: family apps through Wombat (${QUOKKA_HUB_URL}), for who signs in with Pocket ID"
elif [ -n "${QUOKKA_HUB_URL:-}" ]; then
    echo "[WARN] Quokka: QUOKKA_HUB_URL needs QUOKKA_HUB_KEY (24+ characters) and Pocket ID (QUOKKA_OIDC_*): family apps are off"
fi
[ -z "${QUOKKA_PELICAN_URL:-}${QUOKKA_PATRACK_URL:-}" ] || echo "[INFO] Quokka: QUOKKA_PELICAN_URL is no longer used (Pelican is reached through Wombat)"
mkdir -p "$DATA/plugins"
# Pocket ID links kept before login-oidc (the server's key alone): gone; each person links each device again, once
if [ -d "$DATA/quokka-sso" ]; then
    rm -rf "$DATA/quokka-sso"
    echo "[INFO] Quokka: the old Pocket ID links were deleted: the mailbox password is asked once more on each device"
fi
for plugin in login-oidc quokka-extras quokka-sso quokka-security avatars push-notifications simple-rules auto-categories snooze send-later; do
    rm -rf "$DATA/plugins/$plugin"
    cp -r "/quokka/plugins/$plugin" "$DATA/plugins/$plugin"
done
chown -R www-data:www-data "$DATA/plugins"
# SnappyMail keys its caches (CSS, JS, translations, templates) by version numbers only, not by content: a new image
# with the same version would keep serving the old files. A fingerprint of the plugins and the theme: when it changes,
# the cache is emptied and [cache] index changes, which also changes the addresses (no stale copy in the browser)
SUM=$(find /quokka/plugins /snappymail/snappymail/v/*/themes/Quokka -type f | sort | xargs md5sum | md5sum | cut -c1-12)
if ! grep -q "^index = \"$SUM\"" "$INI"; then
    rm -rf "$DATA/cache"
    set_ini cache index "\"$SUM\""
    echo "[INFO] Quokka: plugins or theme changed, cache emptied"
fi
# which plugins are on: set once, at the first start (a mark in the data volume); after that the admin panel decides
# (QUOKKA_ADMIN_PANEL=On), and a plugin added by a later image is turned on there by hand
if [ ! -f "$DATA/configs/.quokka-plugins-set" ]; then
    set_ini plugins enable 'On'
    set_ini plugins enabled_list '"login-oidc,quokka-extras,quokka-sso,quokka-security,avatars,push-notifications,simple-rules,auto-categories,snooze,send-later"'
    touch "$DATA/configs/.quokka-plugins-set"
    echo "[INFO] Quokka: plugins turned on (first start; from now on the admin panel decides)"
fi
# the senders' pictures (list, email, notifications): the contact's photo, the brand's logo (BIMI) and the site's
# icon, only for emails whose domain signed them (DKIM); not Gravatar (it would tell a third party who writes to us)
cat > "$DATA/configs/plugin-avatars.json" <<'JSON'
{"plugin": {"delay": true, "contacts": true, "bimi": true, "favicon": true, "gravatar": false, "identicon": "", "service": true}}
JSON
chown www-data:www-data "$DATA/configs/plugin-avatars.json"
FPM=/usr/local/etc/php-fpm.d/php-fpm.conf
sed -i '/^env\[QUOKKA_/d; /^env\[TZ\]/d; /^env\[IMAP_MASTER_/d; /^env\[PUSH_NOTIFICATIONS_/d' "$FPM"
# (the Pocket ID settings and QUOKKA_SECRET too: they stay in the container, never in the data volume;
#  TZ: the times of the invitations in emails, as people read them)
for name in QUOKKA_KOOKA_URL QUOKKA_HUB_URL QUOKKA_HUB_KEY QUOKKA_OIDC_ISSUER QUOKKA_OIDC_CLIENT_ID QUOKKA_OIDC_CLIENT_SECRET QUOKKA_OIDC_TOKEN_DOMAINS QUOKKA_OIDC_MAILBOX_CLAIM PUSH_NOTIFICATIONS_SECRET \
            QUOKKA_PUBLIC_URL QUOKKA_SECRET QUOKKA_LANGUAGE IMAP_MASTER_USER IMAP_MASTER_PASSWORD TZ; do
    value=$(printenv "$name" | tr -d '"' || true)
    [ -z "$value" ] || printf 'env[%s] = "%s"\n' "$name" "$value" >> "$FPM"
done
# the timer (timer.sh, every minute: snooze, scheduled sending, reminders), with a key made new at each start
head -c 32 /dev/urandom | od -An -tx1 | tr -d ' \n' > /run/quokka-timer.key
chmod 600 /run/quokka-timer.key
printf 'env[QUOKKA_TIMER_KEY] = "%s"\n' "$(cat /run/quokka-timer.key)" >> "$FPM"
grep -q '^\[program:quokka-timer\]' /supervisor.conf || cat >> /supervisor.conf <<'CONF'

[program:quokka-timer]
command=/quokka/timer.sh
user=root
autostart=true
autorestart=true
startsecs=0
stdout_logfile=/dev/stdout
stdout_logfile_maxbytes=0
stderr_logfile=/dev/stderr
stderr_logfile_maxbytes=0
CONF
