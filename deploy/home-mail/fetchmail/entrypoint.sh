#!/bin/sh
# fetchmail wants its file private and its own: a copy of the mounted one
cp /run/secrets/fetchmailrc /home/fetch/.fetchmailrc && chmod 600 /home/fetch/.fetchmailrc
exec fetchmail --nodetach --nosyslog -d "${FETCH_EVERY:-60}" -f /home/fetch/.fetchmailrc
