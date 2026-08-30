#!/bin/sh
set -eu

password="$(cat "${REDIS_PASSWORD_FILE:-/run/secrets/redis_password}")"
REDISCLI_AUTH="$password" redis-cli --no-auth-warning ping | grep -qx PONG
