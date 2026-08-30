#!/bin/sh
set -eu

domain="${APP_DOMAIN:-}"
if [ "${#domain}" -gt 253 ] \
    || [ -z "$domain" ] \
    || ! printf '%s' "$domain" | grep -Eq '^[a-z0-9.-]+$'
then
    echo "APP_DOMAIN must be a valid lowercase DNS name." >&2
    exit 78
fi

old_ifs="$IFS"
IFS=.
set -- $domain
IFS="$old_ifs"
for label in "$@"; do
    if ! printf '%s' "$label" | grep -Eq '^([a-z0-9]|[a-z0-9][a-z0-9-]{0,61}[a-z0-9])$'; then
        echo "APP_DOMAIN must be a valid lowercase DNS name." >&2
        exit 78
    fi
done

sed "s|@@APP_DOMAIN@@|$domain|g" /etc/nginx/templates/saas.conf.template \
    > /tmp/saas.conf

exec nginx -c /tmp/saas.conf -g 'daemon off;'
