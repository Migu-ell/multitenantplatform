#!/usr/bin/env bash

set -euo pipefail

project_root="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
compose_file="${project_root}/tests/Browser/compose.yaml"
browser_env="${project_root}/.env.browser"

cd "${project_root}"

if [[ ! -f "${browser_env}" ]]; then
    cp "${project_root}/.env.browser.example" "${browser_env}"
fi

set -a
# shellcheck disable=SC1090
source "${browser_env}"
set +a

require_browser_value() {
    local name="$1"

    if [[ -z "${!name:-}" ]]; then
        echo "Browser harness requires ${name}." >&2
        exit 1
    fi
}

for browser_variable in \
    BROWSER_COMPOSE_PROJECT BROWSER_APP_IMAGE BROWSER_APP_PORT \
    BROWSER_MYSQL_VOLUME BROWSER_SUBNET BROWSER_APP_IP \
    BROWSER_MYSQL_IP BROWSER_REDIS_IP TENANT_RUNTIME_ACCOUNT_HOST \
    BROWSER_BASE_URL BROWSER_TENANT_URL; do
    require_browser_value "${browser_variable}"
done

if [[ ! "${BROWSER_COMPOSE_PROJECT}" =~ ^magjp(-[a-z0-9]+)*-browser$ \
    || "${BROWSER_APP_IMAGE}" != "${BROWSER_COMPOSE_PROJECT}-app" \
    || "${BROWSER_MYSQL_VOLUME}" != "${BROWSER_COMPOSE_PROJECT}-mysql" \
    || ! "${BROWSER_APP_PORT}" =~ ^[0-9]+$ \
    || "${BROWSER_APP_PORT}" -lt 1024 \
    || "${BROWSER_APP_PORT}" -gt 65535 \
    || ! "${BROWSER_SUBNET}" =~ ^172\.30\.([0-9]{1,3})\.0/24$ ]]; then
    echo 'Browser harness resource configuration is invalid.' >&2
    exit 1
fi

browser_subnet_octet="${BASH_REMATCH[1]}"
if [[ "${browser_subnet_octet}" -gt 254 \
    || "${BROWSER_APP_IP}" != "172.30.${browser_subnet_octet}.10" \
    || "${BROWSER_MYSQL_IP}" != "172.30.${browser_subnet_octet}.20" \
    || "${BROWSER_REDIS_IP}" != "172.30.${browser_subnet_octet}.30" \
    || "${TENANT_RUNTIME_ACCOUNT_HOST}" != "${BROWSER_APP_IP}" \
    || "${BROWSER_BASE_URL}" != "http://localhost:${BROWSER_APP_PORT}" \
    || "${BROWSER_TENANT_URL}" != "http://browser-e2e.localhost:${BROWSER_APP_PORT}" ]]; then
    echo 'Browser harness network configuration is invalid.' >&2
    exit 1
fi

if [[ "${BROWSER_COMPOSE_PROJECT}" != 'magjp-browser' \
    && ( "${BROWSER_SUPERVISOR_PHP_COMMAND:-}" != *'artisan serve'* \
        || "${BROWSER_SUPERVISOR_PHP_COMMAND}" != *'--no-reload'* ) ]]; then
    echo 'Non-default browser harnesses require an injected no-reload Artisan server command.' >&2
    exit 1
fi

compose=(docker compose --env-file "${browser_env}" -f "${compose_file}")

"${compose[@]}" up -d --build --wait laravel.test mysql redis
"${compose[@]}" exec -T -u sail laravel.test npm ci
"${compose[@]}" exec -T -u sail laravel.test npm run build
"${compose[@]}" exec -T laravel.test php artisan browser-fixture prepare --no-interaction
"${compose[@]}" exec -T -u sail laravel.test npx playwright install chromium
"${compose[@]}" exec -T -u sail laravel.test env \
    BROWSER_BASE_URL=http://localhost \
    BROWSER_TENANT_URL=http://browser-e2e.localhost \
    BROWSER_DOCKER_HOST_RULES=false \
    npm run test:browser
