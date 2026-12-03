#!/bin/sh
# The plugin into SnappyMail's data folder at each start (always this image's version), then SnappyMail's own start.
# Turn it on and set it up in the admin panel: Extensions → "Login OpenID Connect".
set -eu
DIR=/var/lib/snappymail/_data_/_default_/plugins
mkdir -p "$DIR"
rm -rf "$DIR/login-oidc"
cp -r /login-oidc "$DIR/login-oidc"
# PHP-FPM does not pass the environment on (clear_env): the server's half of the keys has to be named for it
FPM=/usr/local/etc/php-fpm.d/php-fpm.conf
sed -i '/^env\[LOGIN_OIDC_SECRET\]/d' "$FPM"
if [ -n "${LOGIN_OIDC_SECRET:-}" ]; then
    printf 'env[LOGIN_OIDC_SECRET] = "%s"\n' "$(printf %s "$LOGIN_OIDC_SECRET" | tr -d '"')" >> "$FPM"
fi
exec /entrypoint.sh "$@"
