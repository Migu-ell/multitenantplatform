#!/usr/bin/env bash
set -Eeuo pipefail

app_path="${SAAS_APP_PATH:-/srv/saas/app}"
[[ "$app_path" = /* && -d "$app_path" ]] || {
    echo 'Set SAAS_APP_PATH to the deployed or recovery checkout.' >&2
    exit 78
}
cd -- "$app_path"
export COMPOSE_FILE="${COMPOSE_FILE:-compose.production.yaml:compose.pilot.yaml}"
if [[ "${1:-}" != recovery ]]; then
    : "${APP_DOMAIN:?Set APP_DOMAIN in the deployment environment}"
    docker compose config --quiet
fi
case "${1:-}" in
    full) exec docker compose --profile backup run --rm backup-full ;;
    archive) exec docker compose --profile backup run --rm binlog-archive ;;
    recovery)
        [[ "${RECOVERY_DRILL_ALLOWED:-false}" == true ]] || {
            echo 'Run recovery on a separate recovery host and explicitly set RECOVERY_DRILL_ALLOWED=true.' >&2
            exit 78
        }
        exec bash docker/production/backup/run-recovery-drill.sh
        ;;
    *) echo 'Expected full, archive or recovery.' >&2; exit 64 ;;
esac
