#!/bin/bash
set -Eeuo pipefail

if [[ "${RECOVERY_METADATA_MODE:-independent}" == connected ]]; then
    export COMPOSE_FILE="${COMPOSE_FILE:-compose.production.yaml:compose.pilot.yaml}"
else
    export COMPOSE_FILE="${RECOVERY_COMPOSE_FILE:-compose.recovery.yaml}"
fi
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
    validate_volume_name "$volume"
    docker volume inspect "$volume" >/dev/null 2>&1 || return 0
    [[ -z "$(docker ps -aq --filter "volume=${volume}")" ]] || {
        echo "Recovery volume is still attached: ${volume}" >&2
        return 1
    }
    docker volume rm "$volume"
}

save_evidence() {
    local filename="$1" destination="${RECOVERY_EVIDENCE_PATH:-/srv/saas/recovery-evidence}"
    mkdir -p "$destination"
    chmod 0700 "$destination"
    docker compose --profile recovery-drill run --rm --no-deps \
        --entrypoint cat recovery-drill "/work/status/$filename" \
        >"$destination/$filename.tmp"
    chmod 0600 "$destination/$filename.tmp"
    mv "$destination/$filename.tmp" "$destination/$filename"
}

cleanup_stack() {
    local cleanup_status=0
    docker compose --profile recovery-drill rm -sf \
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
validate_volume_name "$MYSQL_VOLUME"
validate_volume_name "$WORK_VOLUME"
trap cleanup EXIT
remove_exact_volume "$MYSQL_VOLUME"
remove_exact_volume "$WORK_VOLUME"

docker compose --profile recovery-drill up \
    --abort-on-container-exit --exit-code-from recovery-drill recovery-mysql recovery-drill
save_evidence restore-drill-evidence.json
cleanup_stack

docker compose --profile recovery-drill up \
    --abort-on-container-exit --exit-code-from recovery-tenant-drill recovery-mysql recovery-tenant-drill

save_evidence restore-tenant-drill-evidence.json
