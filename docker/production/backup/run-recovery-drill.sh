#!/bin/bash
set -Eeuo pipefail

readonly COMPOSE_FILE="${COMPOSE_FILE:-compose.production.yaml}"
readonly MYSQL_VOLUME="${RECOVERY_MYSQL_VOLUME_NAME:-saas_recovery_mysql_data}"
readonly WORK_VOLUME="${RECOVERY_DRILL_WORK_VOLUME_NAME:-saas_recovery_drill_work}"

validate_volume_name() {
    [[ "$1" =~ ^saas_recovery_[a-z0-9_]+$ ]] || {
        echo "Refusing unexpected recovery volume name: $1" >&2
        exit 78
    }
}

remove_exact_volume() {
    local volume="$1"
    docker volume inspect "$volume" >/dev/null 2>&1 || return 0
    [[ -z "$(docker ps -aq --filter "volume=${volume}")" ]] || {
        echo "Recovery volume is still attached: ${volume}" >&2
        return 1
    }
    docker volume rm "$volume"
}

cleanup_stack() {
    local cleanup_status=0
    docker compose -f "$COMPOSE_FILE" --profile recovery-drill rm -sf \
        recovery-drill recovery-tenant-drill recovery-mysql >/dev/null 2>&1 || true
    remove_exact_volume "$MYSQL_VOLUME" || cleanup_status=1
    remove_exact_volume "$WORK_VOLUME" || cleanup_status=1
    return "$cleanup_status"
}

cleanup() {
    local status=$?
    trap - EXIT
    cleanup_stack || status=1
    exit "$status"
}
trap cleanup EXIT

validate_volume_name "$MYSQL_VOLUME"
validate_volume_name "$WORK_VOLUME"
remove_exact_volume "$MYSQL_VOLUME"
remove_exact_volume "$WORK_VOLUME"

docker compose -f "$COMPOSE_FILE" --profile recovery-drill up \
    --abort-on-container-exit --exit-code-from recovery-drill recovery-mysql recovery-drill
cleanup_stack

docker compose -f "$COMPOSE_FILE" --profile recovery-drill up \
    --abort-on-container-exit --exit-code-from recovery-tenant-drill recovery-mysql recovery-tenant-drill
