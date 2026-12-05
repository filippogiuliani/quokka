#!/bin/sh
# Only a relay: what Dovecot hands over (the emails people send, the automatic replies) goes to the provider, signed
# in as the sender's own mailbox there (sasl_passwd). Accepts only from the Docker networks; delivers nothing locally.
set -e
postconf -e "myhostname=${POSTFIX_HOSTNAME:-postfix.example.com}" "mydestination=" "inet_protocols=ipv4" \
  "mynetworks=127.0.0.0/8 ${POSTFIX_NETWORKS:-172.16.0.0/12}" "smtpd_relay_restrictions=permit_mynetworks, reject" \
  "relayhost=${RELAY_HOST:?the provider's SMTP server, e.g. [smtps.example.com]:465}" \
  "smtp_sender_dependent_authentication=yes" "smtp_sasl_auth_enable=yes" \
  "smtp_sasl_password_maps=lmdb:/etc/postfix/sasl_passwd" "smtp_sasl_security_options=noanonymous" \
  "smtp_tls_security_level=${RELAY_TLS:-encrypt}" "smtp_tls_wrappermode=${RELAY_WRAPPER:-yes}" \
  "smtp_tls_CAfile=/etc/ssl/certs/ca-certificates.crt" \
  "alias_maps=" "alias_database=" "maillog_file=/dev/stdout"
# the mounted file stays read-only; the map is built here
cp /run/secrets/sasl_passwd /etc/postfix/sasl_passwd && chmod 600 /etc/postfix/sasl_passwd
postmap lmdb:/etc/postfix/sasl_passwd
exec postfix start-fg
