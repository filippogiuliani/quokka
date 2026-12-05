#!/bin/sh
# The plugins into SnappyMail's data folder at each start (always this image's version), then SnappyMail's own start.
# Turn them on in the admin panel: Extensions.
set -eu
DIR=/var/lib/snappymail/_data_/_default_/plugins
mkdir -p "$DIR"
for P in /plugins/*; do
    rm -rf "$DIR/${P##*/}"
    cp -r "$P" "$DIR/"
done
# PHP-FPM does not pass the environment on (clear_env): the server's half of the keys has to be named for it
FPM=/usr/local/etc/php-fpm.d/php-fpm.conf
sed -i '/^env\[LOGIN_OIDC_SECRET\]/d' "$FPM"
if [ -n "${LOGIN_OIDC_SECRET:-}" ]; then
    printf 'env[LOGIN_OIDC_SECRET] = "%s"\n' "$(printf %s "$LOGIN_OIDC_SECRET" | tr -d '"')" >> "$FPM"
fi
exec /entrypoint.sh "$@"
