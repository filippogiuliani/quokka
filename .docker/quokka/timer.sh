#!/bin/sh
# Quokka's timer: every minute it asks Quokka for what is due (snoozed emails back, scheduled ones sent, the due-day
# reminders of "Da fare": plugins/quokka-extras/Later.php). Run by supervisor; the key is made by setup.sh at each start.
KEY=$(cat /run/quokka-timer.key 2>/dev/null)
sleep 30
while true; do
    wget -q -T 280 -O /dev/null --header "X-Quokka-Timer: $KEY" 'http://127.0.0.1:8888/?QuokkaTimer' 2>/dev/null || true
    sleep 60
done
