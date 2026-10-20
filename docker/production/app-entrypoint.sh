#!/bin/sh
set -eu

load_secret() {
    variable="$1"
    file_variable="${variable}_FILE"
    eval "file_path=\${$file_variable:-}"

    if [ -z "$file_path" ] || [ ! -r "$file_path" ]; then
        echo "Required secret file for ${variable} is unavailable." >&2
        exit 78
    fi

    value="$(cat "$file_path")"
    if [ -z "$value" ]; then
        echo "Required secret ${variable} is empty." >&2
        exit 78
    fi

    export "$variable=$value"
    unset "$file_variable"
}

validate_app_key() {
    app_key="${APP_KEY:-}"
    prefix='base64:'

    case "$app_key" in
        "$prefix"*) encoded_key="${app_key#"$prefix"}" ;;
        *)
            echo 'APP_KEY must use Laravel base64: encoding.' >&2
            exit 78
            ;;
    esac

    if [ "${#encoded_key}" -ne 44 ] || [ "${encoded_key#*=}" = "$encoded_key" ]; then
        echo 'APP_KEY must decode to exactly 32 bytes.' >&2
        exit 78
    fi

    case "$encoded_key" in
        *[!ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789+/=]*)
            echo 'APP_KEY must use canonical base64 encoding.' >&2
            exit 78
            ;;
    esac

    if ! printf '%s' "$encoded_key" | base64 --decode >/dev/null 2>&1; then
        echo 'APP_KEY must use canonical base64 encoding.' >&2
        exit 78
    fi

    canonical_key="$(printf '%s' "$encoded_key" | base64 --decode 2>/dev/null | base64 | tr -d '\n')"
    if [ "$encoded_key" != "$canonical_key" ]; then
        echo 'APP_KEY must use canonical base64 encoding.' >&2
        exit 78
    fi

    decoded_length="$(printf '%s' "$encoded_key" | base64 --decode 2>/dev/null | wc -c | tr -d '[:space:]')"
    if [ "$decoded_length" -ne 32 ]; then
        echo 'APP_KEY must decode to exactly 32 bytes.' >&2
        exit 78
    fi
}

for variable in ${SAAS_REQUIRED_FILE_SECRETS:-APP_KEY CENTRAL_DB_PASSWORD REDIS_PASSWORD}; do
    load_secret "$variable"
done

if [ "${ML_FORECASTING_ENABLED:-false}" = "true" ]; then
    load_secret ML_FORECASTING_KEY
fi

validate_app_key

# The framework tmpfs starts empty on every container start.
mkdir -p /var/www/html/storage/framework/cache/data \
    /var/www/html/storage/framework/sessions \
    /var/www/html/storage/framework/views

if [ "${SAAS_VERIFY_GRANTS:-false}" = "true" ]; then
    php artisan production:verify-database-grants --profile="${SAAS_GRANT_PROFILE:?}" --quiet
fi

exec "$@"
