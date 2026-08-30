#!/bin/sh
set -eu

password_file="${REDIS_PASSWORD_FILE:-/run/secrets/redis_password}"
if [ ! -r "$password_file" ]; then
    echo "Redis password secret is unavailable." >&2
    exit 78
fi

password="$(cat "$password_file")"
if ! printf '%s' "$password" | grep -Eq '^[A-Za-z0-9+/=]{32,128}$'; then
    echo "Redis password must be a 32-128 character base64 value." >&2
    exit 78
fi

umask 077
sed "s|@@REDIS_PASSWORD@@|$password|g" /usr/local/etc/redis/redis.production.conf \
    > /tmp/redis.conf

exec redis-server /tmp/redis.conf
