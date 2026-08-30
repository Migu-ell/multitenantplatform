#!/bin/sh
set -eu

repository="$(CDPATH= cd -- "$(dirname -- "$0")/../.." && pwd)"
entrypoint="$repository/docker/production/app-entrypoint.sh"
secrets_dir="$(mktemp -d)"

cleanup() {
    rm -rf "$secrets_dir"
}
trap cleanup EXIT HUP INT TERM

valid_key_file="$secrets_dir/valid-app-key"
invalid_key_file="$secrets_dir/invalid-app-key"
printf 'base64:' >"$valid_key_file"
openssl rand -base64 32 | tr -d '\n' >>"$valid_key_file"
printf 'base64:' >"$invalid_key_file"
head -c 32 /dev/zero | base64 | tr -d '\n' | sed 's/A=$/B=/' >>"$invalid_key_file"

SAAS_REQUIRED_FILE_SECRETS=APP_KEY \
APP_KEY_FILE="$valid_key_file" \
"$entrypoint" /bin/true

if invalid_output="$(SAAS_REQUIRED_FILE_SECRETS=APP_KEY APP_KEY_FILE="$invalid_key_file" "$entrypoint" /bin/true 2>&1)"; then
    echo 'Invalid APP_KEY unexpectedly passed validation.' >&2
    exit 1
else
    status=$?
fi

[ "$status" -eq 78 ] || { echo "Noncanonical APP_KEY exited with $status instead of 78." >&2; exit 1; }
case "$invalid_output" in
    *"$(cat "$invalid_key_file")"*)
        echo 'APP_KEY validation exposed secret content.' >&2
        exit 1
        ;;
esac

echo 'APP_KEY validation accepts canonical 32-byte Laravel keys and rejects noncanonical keys safely.'
