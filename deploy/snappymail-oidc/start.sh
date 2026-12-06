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
# SnappyMail keys its caches by version numbers only (app, plugins), not by content: the same numbers with new files
# would keep serving the old CSS/JS. A fingerprint of this image's files: when it changes, the server's cache is
# emptied and [cache] index changes, which also changes the plugins' JS link (no stale copy in the browser)
SUM=$(find /plugins /snappymail/snappymail/v/*/themes/Quokka -type f | sort | xargs md5sum | md5sum | cut -c1-12)
DATA=/var/lib/snappymail/_data_/_default_
INI=$DATA/configs/application.ini
if [ -f "$INI" ] && ! grep -q "^index = \"$SUM\"" "$INI"; then
    rm -rf "$DATA/cache"
    sed -i "/^\[cache\]/,/^\[/ s/^index = .*/index = \"$SUM\"/" "$INI"
fi
# PHP-FPM does not pass the environment on (clear_env): the server's half of the keys has to be named for it
FPM=/usr/local/etc/php-fpm.d/php-fpm.conf
sed -i '/^env\[LOGIN_OIDC_SECRET\]/d' "$FPM"
if [ -n "${LOGIN_OIDC_SECRET:-}" ]; then
    printf 'env[LOGIN_OIDC_SECRET] = "%s"\n' "$(printf %s "$LOGIN_OIDC_SECRET" | tr -d '"')" >> "$FPM"
fi
exec /entrypoint.sh "$@"
