#!/usr/bin/env bash
set -e

repo_dir="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$repo_dir"

if [[ ! -f .env.browser ]]; then
    echo 'Missing .env.browser for the local browser stack.' >&2
    exit 1
fi

# Export the fixture's settings so both Sail and Compose use this checkout's stack.
unset BROWSER_COMPOSE_PROJECT BROWSER_MYSQL_VOLUME DB_DATABASE CENTRAL_DB_DATABASE COMPOSE_PROJECT_NAME
set -a
source .env.browser
set +a

if [[ ! "${BROWSER_COMPOSE_PROJECT:-}" =~ ^magjp(-[a-z0-9]+)*-browser$ ]]; then
    echo 'Invalid BROWSER_COMPOSE_PROJECT in .env.browser.' >&2
    exit 1
fi
if [[ "${BROWSER_MYSQL_VOLUME:-}" != "${BROWSER_COMPOSE_PROJECT}-mysql" ]]; then
    echo 'BROWSER_MYSQL_VOLUME must match the browser project name.' >&2
    exit 1
fi
if [[ "${DB_DATABASE:-}" != magjp_browser || "${CENTRAL_DB_DATABASE:-}" != magjp_browser ]]; then
    echo 'The browser stack must use the magjp_browser central database.' >&2
    exit 1
fi

export APP_ENV=browser
export SAIL_FILES=tests/Browser/compose.yaml
export COMPOSE_PROJECT_NAME="$BROWSER_COMPOSE_PROJECT"

if (( $# == 0 )); then
    set -- up -d
fi
exec ./vendor/bin/sail "$@"
