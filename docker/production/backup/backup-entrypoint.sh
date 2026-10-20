#!/bin/bash
set -Eeuo pipefail
umask 077

readonly GLOBAL_LOCK_NAME='saas:lifecycle:global:v1'
readonly WORK_ROOT="${BACKUP_WORK_ROOT:-/work}"
readonly MYSQL_HOST="${MYSQL_HOST:-mysql}"
readonly MYSQL_PORT="${MYSQL_PORT:-3306}"
readonly MYSQL_METADATA_HOST="${MYSQL_METADATA_HOST:-$MYSQL_HOST}"
readonly BACKUP_READER_USER="${MYSQL_BACKUP_READER_USERNAME:-backup_reader}"
readonly BINLOG_ARCHIVER_USER="${MYSQL_BINLOG_ARCHIVER_USERNAME:-binlog_archiver}"
readonly METADATA_USER="${MYSQL_BACKUP_METADATA_USERNAME:-backup_metadata_writer}"
readonly LIFECYCLE_LOCK_USER="${MYSQL_LIFECYCLE_LOCK_USERNAME:-lifecycle_lock}"

require_file_secret() {
    local variable="$1"
    local file_variable="${variable}_FILE"
    local file_path="${!file_variable:-}"
    [[ -n "$file_path" && -r "$file_path" ]] || { echo "Missing file secret: ${variable}" >&2; exit 78; }
    printf -v "$variable" '%s' "$(<"$file_path")"
    [[ -n "${!variable}" ]] || { echo "Empty file secret: ${variable}" >&2; exit 78; }
}

mode="${1:-}"
readonly RECOVERY_METADATA_MODE="${RECOVERY_METADATA_MODE:-independent}"
[[ "$RECOVERY_METADATA_MODE" == independent || "$RECOVERY_METADATA_MODE" == connected ]] || exit 78
independent_recovery() { [[ "$mode" == restore* && "$RECOVERY_METADATA_MODE" == independent ]]; }
case "$mode" in
    full) required_secrets=(BACKUP_READER_PASSWORD BACKUP_METADATA_PASSWORD LIFECYCLE_LOCK_PASSWORD RESTIC_PASSWORD AWS_ACCESS_KEY_ID AWS_SECRET_ACCESS_KEY) ;;
    binlogs) required_secrets=(BINLOG_ARCHIVER_PASSWORD BACKUP_METADATA_PASSWORD LIFECYCLE_LOCK_PASSWORD RESTIC_PASSWORD AWS_ACCESS_KEY_ID AWS_SECRET_ACCESS_KEY) ;;
    restore-drill|restore-tenant-drill) required_secrets=(RECOVERY_MYSQL_ROOT_PASSWORD BACKUP_METADATA_PASSWORD RESTIC_PASSWORD AWS_ACCESS_KEY_ID AWS_SECRET_ACCESS_KEY) ;;
    *) echo 'Usage: saas-backup {full|binlogs|restore-drill|restore-tenant-drill}' >&2; exit 64 ;;
esac
if independent_recovery; then
    required_secrets=(RECOVERY_MYSQL_ROOT_PASSWORD RESTIC_PASSWORD AWS_ACCESS_KEY_ID AWS_SECRET_ACCESS_KEY)
fi
for secret in "${required_secrets[@]}"; do
    require_file_secret "$secret"
done
export RESTIC_PASSWORD AWS_ACCESS_KEY_ID AWS_SECRET_ACCESS_KEY
export RESTIC_CACHE_DIR="${RESTIC_CACHE_DIR:-$WORK_ROOT/cache}"
mkdir -p "$RESTIC_CACHE_DIR"
chmod 0700 "$RESTIC_CACHE_DIR"

mkdir -p "$WORK_ROOT/runs" "$WORK_ROOT/binlogs" "$WORK_ROOT/status"
chmod 0700 "$WORK_ROOT" "$WORK_ROOT/runs" "$WORK_ROOT/binlogs" "$WORK_ROOT/status"

defaults_file="$(mktemp)"
lock_output=""
lock_pid=""
rotation_output=""
rotation_pid=""
rotation_boundary=""
current_run_id=""
current_run_kind=""
current_manifest_digest=""
current_drill_id=""
current_repository_snapshot=""
run_finalized=0
cleanup() {
    local status=$?
    trap - EXIT
    if (( status != 0 && run_finalized == 0 )) && [[ -n "$current_run_id" ]]; then
        json_status "$current_run_kind" failed "$current_run_id" "exit_${status}" || true
        record_run_state "$current_run_id" "$current_run_kind" failed "$current_manifest_digest" || true
        if [[ -n "$current_drill_id" ]]; then
            record_drill_state "$current_drill_id" failed \
                "$(jq -cn --arg error "exit_${status}" '{error:$error}')" || true
        fi
        local failed_snapshot="$current_repository_snapshot"
        local demoted_snapshot=""
        if demoted_snapshot="$(demote_failed_repository_snapshot \
            "$current_run_id" "$current_run_kind" "$failed_snapshot")"; then
            failed_snapshot="$demoted_snapshot"
        fi
        normalize_failed_artifacts "$current_run_id" "$failed_snapshot" || true
    fi
    [[ -n "$lock_pid" ]] && kill "$lock_pid" 2>/dev/null || true
    [[ -n "$lock_pid" ]] && wait "$lock_pid" 2>/dev/null || true
    [[ -n "$rotation_pid" ]] && kill "$rotation_pid" 2>/dev/null || true
    [[ -n "$rotation_pid" ]] && wait "$rotation_pid" 2>/dev/null || true
    rm -f "$defaults_file" "${lock_output:-}" "${rotation_output:-}"
    exit "$status"
}
trap cleanup EXIT
trap 'echo "Backup operation failed near line ${LINENO}." >&2' ERR
trap 'exit 143' TERM
trap 'exit 130' INT
trap 'exit 129' HUP

write_defaults() {
    local user="$1" password="$2" host="${3:-$MYSQL_HOST}"
    cat >"$defaults_file" <<EOF
[client]
host=${host}
port=${MYSQL_PORT}
user=${user}
password=${password}
protocol=tcp
EOF
    chmod 0600 "$defaults_file"
}

mysql_reader() { write_defaults "$BACKUP_READER_USER" "$BACKUP_READER_PASSWORD"; mysql --defaults-extra-file="$defaults_file" "$@"; }
mysql_archiver() { write_defaults "$BINLOG_ARCHIVER_USER" "$BINLOG_ARCHIVER_PASSWORD"; mysql --defaults-extra-file="$defaults_file" "$@"; }
mysql_metadata() { if independent_recovery; then return 0; fi; write_defaults "$METADATA_USER" "$BACKUP_METADATA_PASSWORD" "$MYSQL_METADATA_HOST"; mysql --defaults-extra-file="$defaults_file" "$@"; }

json_status() {
    local kind="$1" state="$2" run_id="$3" detail="${4:-}"
    jq -cn --arg kind "$kind" --arg state "$state" --arg run_id "$run_id" --arg detail "$detail" \
        '{kind:$kind,state:$state,run_id:$run_id,at:(now|todateiso8601),detail:$detail}' \
        >"$WORK_ROOT/status/${kind}.json.tmp"
    mv -f "$WORK_ROOT/status/${kind}.json.tmp" "$WORK_ROOT/status/${kind}.json"
}

assert_disk_headroom() {
    local available
    available="$(df -Pk "$WORK_ROOT" | awk 'NR == 2 { print $4 }')"
    [[ "$available" =~ ^[0-9]+$ ]] && (( available >= ${BACKUP_MIN_FREE_KB:-10485760} )) || {
        echo 'Insufficient backup staging disk headroom.' >&2
        return 1
    }
}

acquire_global_lock() {
    local timeout="${BACKUP_GLOBAL_LOCK_TIMEOUT:-60}"
    [[ "$timeout" =~ ^[0-9]+$ ]] || { echo 'Invalid BACKUP_GLOBAL_LOCK_TIMEOUT.' >&2; return 1; }
    lock_output="$(mktemp)"
    write_defaults "$LIFECYCLE_LOCK_USER" "$LIFECYCLE_LOCK_PASSWORD"
    mysql --defaults-extra-file="$defaults_file" --batch --skip-column-names --unbuffered \
        --execute="SELECT GET_LOCK('${GLOBAL_LOCK_NAME}', ${timeout}); SELECT SLEEP(86400);" \
        >"$lock_output" 2>&1 &
    lock_pid=$!
    local deadline=$((SECONDS + timeout + 5))
    while (( SECONDS < deadline )); do
        if [[ -s "$lock_output" ]]; then
            [[ "$(head -n 1 "$lock_output")" == '1' ]] || { cat "$lock_output" >&2; return 1; }
            return 0
        fi
        kill -0 "$lock_pid" 2>/dev/null || { cat "$lock_output" >&2; return 1; }
        sleep 1
    done
    echo 'Timed out waiting for lifecycle lock result.' >&2
    return 1
}

assert_global_lock_alive() {
    [[ -n "$lock_pid" ]] && kill -0 "$lock_pid" 2>/dev/null || {
        echo 'Lifecycle lock holder exited.' >&2
        return 1
    }
    [[ "$(head -n 1 "$lock_output" 2>/dev/null)" == '1' ]] || {
        echo 'Lifecycle lock was not acquired.' >&2
        return 1
    }
}

rotate_binlog_at_quiescent_boundary() {
    local hold_seconds="${BACKUP_ROTATION_TEST_HOLD_SECONDS:-0}"
    [[ "$hold_seconds" =~ ^[0-9]+$ ]] && (( hold_seconds <= 30 )) || {
        echo 'Invalid BACKUP_ROTATION_TEST_HOLD_SECONDS.' >&2
        return 1
    }
    rotation_output="$(mktemp)"
    write_defaults "$BINLOG_ARCHIVER_USER" "$BINLOG_ARCHIVER_PASSWORD"
    mysql --defaults-extra-file="$defaults_file" --batch --skip-column-names --unbuffered --execute="
        FLUSH TABLES WITH READ LOCK;
        SET @recovery_boundary = UTC_TIMESTAMP();
        SELECT DATE_FORMAT(@recovery_boundary, '%Y-%m-%dT%H:%i:%sZ');
        FLUSH BINARY LOGS;
        DO SLEEP(GREATEST(0, 1.05 - (MICROSECOND(UTC_TIMESTAMP(6)) / 1000000)));
        DO SLEEP(${hold_seconds});
        UNLOCK TABLES;" >"$rotation_output" 2>&1 &
    rotation_pid=$!

    local deadline=$((SECONDS + 30)) boundary
    while (( SECONDS < deadline )); do
        if [[ -s "$rotation_output" ]]; then
            boundary="$(head -n1 "$rotation_output")"
            [[ "$boundary" =~ ^[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2}Z$ ]] || {
                cat "$rotation_output" >&2
                return 1
            }
            printf 'ROTATION_BOUNDARY=%s\n' "$boundary" >&2
            break
        fi
        kill -0 "$rotation_pid" 2>/dev/null || { cat "$rotation_output" >&2; return 1; }
        sleep 0.05
    done
    [[ -n "${boundary:-}" ]] || { echo 'Timed out waiting for server rotation boundary.' >&2; return 1; }
    kill -0 "$rotation_pid" 2>/dev/null || { cat "$rotation_output" >&2; return 1; }
    wait "$rotation_pid" || { cat "$rotation_output" >&2; return 1; }
    rotation_pid=""
    rm -f "$rotation_output"
    rotation_output=""
    rotation_boundary="$boundary"
}

audit_grants() {
    local role="$1" directory="$2"
    independent_recovery && [[ "$role" == metadata ]] && return 0
    local actual="$directory/${role}.grants.actual"
    local expected="$directory/${role}.grants.expected"
    : >"$actual"
    : >"$expected"
    case "$role" in
        reader)
            mysql_reader --batch --skip-column-names --raw --execute="
                SELECT CONCAT('GLOBAL:', privilege_type) FROM information_schema.user_privileges
                 WHERE grantee = CONCAT(QUOTE(SUBSTRING_INDEX(CURRENT_USER(), '@', 1)), '@', QUOTE(SUBSTRING_INDEX(CURRENT_USER(), '@', -1))) AND privilege_type <> 'USAGE'
                UNION ALL
                SELECT CONCAT('SCHEMA:', table_schema, ':', privilege_type) FROM information_schema.schema_privileges
                 WHERE grantee = CONCAT(QUOTE(SUBSTRING_INDEX(CURRENT_USER(), '@', 1)), '@', QUOTE(SUBSTRING_INDEX(CURRENT_USER(), '@', -1)))
                UNION ALL
                SELECT CONCAT('TABLE:', table_schema, '.', table_name, ':', privilege_type) FROM information_schema.table_privileges
                 WHERE grantee = CONCAT(QUOTE(SUBSTRING_INDEX(CURRENT_USER(), '@', 1)), '@', QUOTE(SUBSTRING_INDEX(CURRENT_USER(), '@', -1)))
                ORDER BY 1" >"$actual"
            printf '%s\n' 'GLOBAL:RELOAD' 'GLOBAL:REPLICATION CLIENT' 'GLOBAL:SHOW DATABASES' 'GLOBAL:SHOW_ROUTINE' >>"$expected"
            while IFS= read -r database; do
                for privilege in EVENT SELECT 'SHOW VIEW' TRIGGER; do
                    printf 'SCHEMA:%s:%s\n' "$database" "$privilege" >>"$expected"
                done
            done < <(printf 'central\n'; jq -r '.[]' "$directory/schemas.json")
            ;;
        archiver)
            mysql_archiver --batch --skip-column-names --raw --execute="
                SELECT CONCAT('GLOBAL:', privilege_type) FROM information_schema.user_privileges
                 WHERE grantee = CONCAT(QUOTE(SUBSTRING_INDEX(CURRENT_USER(), '@', 1)), '@', QUOTE(SUBSTRING_INDEX(CURRENT_USER(), '@', -1))) AND privilege_type <> 'USAGE'
                UNION ALL
                SELECT CONCAT('SCHEMA:', table_schema, ':', privilege_type) FROM information_schema.schema_privileges
                 WHERE grantee = CONCAT(QUOTE(SUBSTRING_INDEX(CURRENT_USER(), '@', 1)), '@', QUOTE(SUBSTRING_INDEX(CURRENT_USER(), '@', -1)))
                UNION ALL
                SELECT CONCAT('TABLE:', table_schema, '.', table_name, ':', privilege_type) FROM information_schema.table_privileges
                 WHERE grantee = CONCAT(QUOTE(SUBSTRING_INDEX(CURRENT_USER(), '@', 1)), '@', QUOTE(SUBSTRING_INDEX(CURRENT_USER(), '@', -1)))
                ORDER BY 1" >"$actual"
            printf '%s\n' 'GLOBAL:RELOAD' 'GLOBAL:REPLICATION CLIENT' 'GLOBAL:REPLICATION SLAVE' >>"$expected"
            ;;
        metadata)
            mysql_metadata --batch --skip-column-names --raw --execute="
                SELECT CONCAT('GLOBAL:', privilege_type) FROM information_schema.user_privileges
                 WHERE grantee = CONCAT(QUOTE(SUBSTRING_INDEX(CURRENT_USER(), '@', 1)), '@', QUOTE(SUBSTRING_INDEX(CURRENT_USER(), '@', -1))) AND privilege_type <> 'USAGE'
                UNION ALL
                SELECT CONCAT('SCHEMA:', table_schema, ':', privilege_type) FROM information_schema.schema_privileges
                 WHERE grantee = CONCAT(QUOTE(SUBSTRING_INDEX(CURRENT_USER(), '@', 1)), '@', QUOTE(SUBSTRING_INDEX(CURRENT_USER(), '@', -1)))
                UNION ALL
                SELECT CONCAT('TABLE:', table_schema, '.', table_name, ':', privilege_type) FROM information_schema.table_privileges
                 WHERE grantee = CONCAT(QUOTE(SUBSTRING_INDEX(CURRENT_USER(), '@', 1)), '@', QUOTE(SUBSTRING_INDEX(CURRENT_USER(), '@', -1)))
                ORDER BY 1" >"$actual"
            for table in backup_artifacts backup_runs restore_drills; do
                for privilege in INSERT SELECT UPDATE; do
                    printf 'TABLE:central.%s:%s\n' "$table" "$privilege" >>"$expected"
                done
            done
            ;;
        *) return 64 ;;
    esac
    LC_ALL=C sort -o "$actual" "$actual"
    LC_ALL=C sort -o "$expected" "$expected"
    [[ "$(<"$expected")" == "$(<"$actual")" ]] || {
        echo "Expected grants:" >&2
        sed 's/^/  /' "$expected" >&2
        echo "Actual grants:" >&2
        sed 's/^/  /' "$actual" >&2
        echo "Fail-closed grant audit failed for ${role}." >&2
        return 1
    }
}

validate_database_name() { [[ "$1" =~ ^tenant_[a-z0-9][a-z0-9_-]*$ && ${#1} -le 64 ]]; }

inventory() {
    local directory="$1"
    local tenants_file="$directory/tenants.tsv"
    local schemas_file="$directory/schemas.txt"
    mysql_reader --batch --skip-column-names --raw --execute="
        SELECT t.id, t.status, COALESCE(a.database_created_at, '')
        FROM central.tenants t
        LEFT JOIN central.tenant_provisioning_attempts a ON a.id = t.current_provisioning_attempt_id
        ORDER BY t.id" >"$tenants_file"
    mysql_reader --batch --skip-column-names --raw --execute="
        SELECT schema_name FROM information_schema.schemata
        WHERE schema_name LIKE 'tenant\\_%' ESCAPE '\\\\' ORDER BY schema_name" >"$schemas_file"

    declare -A expected=()
    local id status created database
    while IFS=$'\t' read -r id status created; do
        [[ -n "$id" ]] || continue
        database="tenant_${id}"
        validate_database_name "$database" || { echo "Invalid canonical tenant id in registry." >&2; return 1; }
        if [[ "$status" == 'active' || "$status" == 'inactive' ]]; then
            [[ -n "$created" ]] || { echo "Lifecycle tenant lacks database_created state: ${id}" >&2; return 1; }
            expected["$database"]="$id"
        elif [[ -n "$created" ]]; then
            # A created but not active/inactive tenant is mutable lifecycle work.
            echo "Nonterminal tenant has created database: ${id}" >&2
            return 1
        fi
    done <"$tenants_file"

    local schema marker
    while IFS= read -r schema; do
        [[ -n "$schema" ]] || continue
        validate_database_name "$schema" || { echo 'Unknown tenant-like schema.' >&2; return 1; }
        [[ -n "${expected[$schema]:-}" ]] || { echo "Unknown or unmarked tenant schema: ${schema}" >&2; return 1; }
        marker="$(mysql_reader --batch --skip-column-names --raw --execute="SELECT CONCAT(tenant_id, CHAR(9), database_name) FROM \`${schema}\`.tenant_database_metadata WHERE singleton_id = 1")"
        [[ "$marker" == "${expected[$schema]}"$'\t'"$schema" ]] || { echo "Tenant marker mismatch: ${schema}" >&2; return 1; }
    done <"$schemas_file"

    (( ${#expected[@]} == $(grep -c . "$schemas_file" || true) )) || { echo 'Required tenant schema is missing.' >&2; return 1; }
    jq -Rn '[inputs | split("\t") | {id:.[0], status:.[1], database_created_at:.[2]}]' <"$tenants_file" >"$directory/registry.json"
    jq -Rn '[inputs]' <"$schemas_file" >"$directory/schemas.json"
    jq -n -S -c --slurpfile registry "$directory/registry.json" --slurpfile schemas "$directory/schemas.json" \
        '{registry:$registry[0],schemas:$schemas[0]}' >"$directory/inventory.json"
    sha256sum "$directory/inventory.json" | awk '{print $1}' >"$directory/inventory.sha256"
}

dump_snapshot() {
    local directory="$1"
    local output="$directory/snapshot.sql.zst"
    local partial="${output}.partial"
    local databases=(central)
    while IFS= read -r database; do databases+=("$database"); done < <(jq -r '.[]' "$directory/schemas.json")
    write_defaults "$BACKUP_READER_USER" "$BACKUP_READER_PASSWORD"
    mysqldump --defaults-extra-file="$defaults_file" --single-transaction --source-data=2 --skip-lock-tables \
        --routines --events --triggers --hex-blob --no-tablespaces --set-gtid-purged=OFF --tz-utc \
        --databases "${databases[@]}" | zstd -T0 -q -o "$partial"
    zstd -tq "$partial"
    mv -f "$partial" "$output"
    sha256sum "$output" | awk '{print $1}' >"$directory/snapshot.sha256"
    local coordinate
    coordinate="$(set +o pipefail; zstd -dc "$output" | grep -m1 -E '^-- CHANGE REPLICATION SOURCE TO SOURCE_LOG_FILE=' || true)"
    [[ "$coordinate" =~ SOURCE_LOG_FILE=\'([A-Za-z0-9_-]+\.[0-9]{6})\',\ SOURCE_LOG_POS=([0-9]+) ]] || {
        echo 'Atomic dump is missing a valid source coordinate.' >&2
        return 1
    }
    (( 10#${BASH_REMATCH[2]} > 0 )) || { echo 'Invalid source log position.' >&2; return 1; }
    jq -n --arg file "${BASH_REMATCH[1]}" --argjson position "${BASH_REMATCH[2]}" \
        '{file:$file,position:$position}' >"$directory/source-coordinate.json"
}

record_run_state() {
    local run_id="$1" kind="$2" state="$3" manifest_digest="${4:-}"
    local digest_sql='NULL' finished_sql='NULL'
    [[ -z "$manifest_digest" ]] || digest_sql="'${manifest_digest}'"
    [[ "$state" == running ]] || finished_sql='UTC_TIMESTAMP()'
    mysql_metadata --execute="INSERT INTO central.backup_runs (id, kind, state, manifest_sha256, started_at, finished_at, created_at, updated_at) VALUES ('${run_id}', '${kind}', '${state}', ${digest_sql}, UTC_TIMESTAMP(), ${finished_sql}, UTC_TIMESTAMP(), UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE state=VALUES(state), manifest_sha256=VALUES(manifest_sha256), finished_at=VALUES(finished_at), updated_at=VALUES(updated_at)"
}

record_artifact() {
    local run_id="$1" kind="$2" snapshot="$3" path="$4" size="$5" digest="$6"
    mysql_metadata --execute="INSERT INTO central.backup_artifacts (backup_run_id, kind, repository_snapshot_id, path, size_bytes, sha256, created_at, updated_at) VALUES ('${run_id}', '${kind}', '${snapshot}', '${path}', ${size}, '${digest}', UTC_TIMESTAMP(), UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE repository_snapshot_id=VALUES(repository_snapshot_id), size_bytes=VALUES(size_bytes), sha256=VALUES(sha256), updated_at=VALUES(updated_at)"
}

record_drill_state() {
    local drill_id="$1" state="$2" verification="$3"
    mysql_metadata --execute="UPDATE central.restore_drills SET state='${state}', verification='${verification}', finished_at=UTC_TIMESTAMP(), updated_at=UTC_TIMESTAMP() WHERE id=${drill_id}"
}

normalize_failed_artifacts() {
    local run_id="$1" snapshot="${2:-}"
    [[ "$run_id" =~ ^(full|binlog)-[0-9]{8}T[0-9]{6}Z(-[0-9a-f]{8})?$ ]] || return 0
    [[ "$snapshot" =~ ^[0-9a-f]{64}$ ]] || return 0
    mysql_metadata --execute="
        UPDATE central.backup_artifacts
        SET repository_snapshot_id='${snapshot}', updated_at=UTC_TIMESTAMP()
        WHERE backup_run_id='${run_id}'"
}

demote_failed_repository_snapshot() {
    local run_id="$1" kind="$2" snapshot="${3:-}"
    [[ "$run_id" =~ ^(full|binlog)-[0-9]{8}T[0-9]{6}Z(-[0-9a-f]{8})?$ ]] || return 1
    [[ "$kind" == full || "$kind" == binlog ]] || return 1
    [[ "$snapshot" =~ ^[0-9a-f]{64}$ ]] || return 1
    restic tag --set "type=${kind}" --set state=failed --set "run=${run_id}" "$snapshot" >/dev/null
    restic snapshots --tag "type=${kind},state=failed,run=${run_id}" --json |
        jq -er 'sort_by(.time) | last.id'
}

inject_backup_failure() {
    local stage="$1"
    [[ "${BACKUP_TEST_FAILPOINT:-}" != "$stage" ]] || {
        echo "Injected backup failure: ${stage}" >&2
        case "${BACKUP_TEST_FAILPOINT_MODE:-error}" in
            error) ;;
            signal) kill -TERM "$$" ;;
            pause)
                echo "BACKUP_FAILPOINT_PAUSED=${stage}" >&2
                while :; do sleep 1; done
                ;;
            *)
                echo 'Invalid backup failpoint mode.' >&2
                return 64
                ;;
        esac
        return 86
    }
}

promote_repository_snapshot() {
    local pending_snapshot="$1" type="$2" run_id="$3"
    restic tag --set "type=${type}" --set state=complete --set "run=${run_id}" "$pending_snapshot" >/dev/null
    local completed_snapshot
    completed_snapshot="$(restic snapshots --tag "type=${type},state=complete,run=${run_id}" --json |
        jq -er 'sort_by(.time) | last.id')"
    [[ "$completed_snapshot" =~ ^[0-9a-f]{64}$ ]] || {
        echo 'Restic snapshot promotion did not yield a completed snapshot id.' >&2
        return 1
    }
    printf '%s\n' "$completed_snapshot"
}

snapshot_is_completed_and_bound() {
    local run_id="$1" kind="$2" snapshot="$3" artifact_kind="$4"
    if independent_recovery; then
        completion_is_bound "$run_id" "$kind" "$snapshot"
        return
    fi
    [[ "$run_id" =~ ^(full|binlog)-[0-9]{8}T[0-9]{6}Z(-[0-9a-f]{8})?$ ]] || return 1
    [[ "$snapshot" =~ ^[0-9a-f]{64}$ ]] || return 1
    [[ "$kind" == full || "$kind" == binlog ]] || return 1
    [[ "$artifact_kind" == database_snapshot || "$artifact_kind" == manifest ]] || return 1
    [[ "$(mysql_metadata --batch --skip-column-names --execute="
        SELECT COUNT(*)
        FROM central.backup_runs r
        JOIN central.backup_artifacts a ON a.backup_run_id = r.id
        WHERE r.id='${run_id}' AND r.kind='${kind}' AND r.state='complete'
          AND r.finished_at IS NOT NULL AND a.kind='${artifact_kind}'
          AND a.repository_snapshot_id='${snapshot}'")" == 1 ]]
}


# Proof is written only after every promoted artifact binding and the central
# completion transaction succeeded. Restic authenticates and encrypts it.
publish_completion() {
    local run_id="$1" kind="$2" snapshot="$3" directory="$4"
    local proof_directory="$WORK_ROOT/completions/$run_id"
    mkdir -p "$proof_directory"
    local file files="$proof_directory/files.jsonl"
    : >"$files"
    while IFS= read -r file; do
        jq -cn --arg path "$(basename "$file")" --arg sha256 "$(sha256sum "$file" | awk '{print $1}')" \
            --argjson size "$(stat -c %s "$file")" '{path:$path,sha256:$sha256,size:$size}' >>"$files"
    done < <(find "$directory" -maxdepth 1 -type f | sort)
    jq -n --arg run_id "$run_id" --arg kind "$kind" --arg snapshot "$snapshot" \
        --arg manifest_sha256 "$(sha256sum "$directory/manifest.json" | awk '{print $1}')" \
        --slurpfile files "$files" \
        '{version:1,state:"complete",run_id:$run_id,kind:$kind,snapshot:$snapshot,
          manifest_sha256:$manifest_sha256,files:$files,completed_at:(now|todateiso8601)}' \
        >"$proof_directory/completion.json"
    inject_backup_failure before_completion_upload
    restic backup --tag type=completion --tag state=complete --tag "run=$run_id" "$proof_directory/completion.json" >/dev/null
    run_finalized=1
    cleanup_completion_retention
}

# Proofs live exactly as long as their retained artifact snapshot. Full retention
# runs before publishing the next proof; existing binlog retention is unchanged.
cleanup_completion_retention() {
    local snapshots="$WORK_ROOT/status/retained-snapshots.json" bindings="$WORK_ROOT/status/completion-bindings.tsv"
    local proof snapshot proof_id path
    restic snapshots --json >"$snapshots"
    : >"$bindings"
    # Finish shared-lock reads before exclusive forget calls.
    while IFS=$'\t' read -r proof_id path; do
        proof="$(restic dump "$proof_id" "$path")" || return 1
        snapshot="$(jq -er .snapshot <<<"$proof")" || return 1
        [[ "$proof_id" =~ ^[0-9a-f]{64}$ && "$snapshot" =~ ^[0-9a-f]{64}$ ]] || return 1
        printf '%s\t%s\n' "$proof_id" "$snapshot" >>"$bindings"
    done < <(jq -r '.[] | select((.tags // []) | index("type=completion")) | [.id,.paths[0]] | @tsv' "$snapshots")
    while IFS=$'\t' read -r proof_id snapshot; do
        if ! jq -e --arg id "$snapshot" 'any(.[]; .id == $id)' "$snapshots" >/dev/null; then
            restic forget "$proof_id" >/dev/null
        fi
    done <"$bindings"
}

load_completions() {
    independent_recovery || return 0
    local root="$1" snapshots="$1/completion-snapshots.json" snapshot path proof run
    completion_root="$root/completed-proofs"
    mkdir -p "$completion_root"
    restic snapshots --tag type=completion,state=complete --json >"$snapshots"
    while IFS=$'\t' read -r snapshot path; do
        [[ "$snapshot" =~ ^[0-9a-f]{64}$ ]] || return 1
        proof="$(restic dump "$snapshot" "$path")" || return 1
        jq -e '.version==1 and .state=="complete" and
            (.kind=="full" or .kind=="binlog") and
            (.snapshot|test("^[0-9a-f]{64}$")) and
            (.manifest_sha256|test("^[0-9a-f]{64}$")) and
            (.files|type=="array" and length>0) and
            all(.files[]; (.path|test("^[A-Za-z0-9_.-]+$")) and
                (.sha256|test("^[0-9a-f]{64}$")) and (.size|type=="number" and .>0))' \
            <<<"$proof" >/dev/null || { echo 'Malformed repository completion proof.' >&2; return 1; }
        run="$(jq -er .run_id <<<"$proof")"
        [[ "$run" =~ ^(full|binlog)-[0-9]{8}T[0-9]{6}Z(-[0-9a-f]{8})?$ ]] || return 1
        if [[ -f "$completion_root/$run.json" ]]; then
            [[ "$(jq -cS . "$completion_root/$run.json")" == "$(jq -cS . <<<"$proof")" ]] || return 1
        fi
        printf '%s\n' "$proof" >"$completion_root/$run.json"
    done < <(jq -r '.[] | [.id,.paths[0]] | @tsv' "$snapshots")
}

completion_is_bound() {
    local run="$1" kind="$2" snapshot="$3"
    [[ -f "$completion_root/$run.json" ]] || return 1
    jq -e --arg run "$run" --arg kind "$kind" --arg snapshot "$snapshot" \
        '.run_id==$run and .kind==$kind and .snapshot==$snapshot' "$completion_root/$run.json" >/dev/null
}

verify_completion_files() {
    local run="$1" directory="$2" proof="$completion_root/$1.json" path size digest
    [[ -f "$proof" && -s "$directory/manifest.json" ]] || return 1
    [[ "$(sha256sum "$directory/manifest.json" | awk '{print $1}')" == "$(jq -er .manifest_sha256 "$proof")" ]] || {
        echo 'Repository-bound manifest digest mismatch.' >&2; return 1;
    }
    while IFS=$'\t' read -r path size digest; do
        [[ -s "$directory/$path" && "$(stat -c %s "$directory/$path")" == "$size" &&
            "$(sha256sum "$directory/$path" | awk '{print $1}')" == "$digest" ]] || {
            echo 'Repository-bound artifact missing or corrupt.' >&2; return 1;
        }
    done < <(jq -r '.files[] | [.path,.size,.sha256] | @tsv' "$proof")
}

# Tag-filter only proof-bound completed runs. A newer promoted orphan must not
# displace a recoverable base in a daily/weekly/monthly retention bucket. Legacy
# proofless backups are left for separately verified operator retention.
retain_committed_full_snapshots() {
    local catalog="$WORK_ROOT/status/full-retention-snapshots.json" id path proof run snapshot
    local filters=()
    restic snapshots --json >"$catalog"
    while IFS=$'\t' read -r id path; do
        proof="$(restic dump "$id" "$path")" || return 1
        [[ "$(jq -er .kind <<<"$proof")" == full ]] || continue
        run="$(jq -er .run_id <<<"$proof")"
        snapshot="$(jq -er .snapshot <<<"$proof")"
        [[ "$run" =~ ^full-[0-9]{8}T[0-9]{6}Z-[0-9a-f]{8}$ && "$snapshot" =~ ^[0-9a-f]{64}$ ]] || return 1
        jq -e --arg id "$snapshot" --arg run "run=$run" \
            'any(.[]; .id==$id and ((.tags//[])|index("type=full"))!=null and
              ((.tags//[])|index("state=complete"))!=null and ((.tags//[])|index($run))!=null)' \
            "$catalog" >/dev/null || continue
        filters+=(--tag "type=full,state=complete,run=$run")
    done < <(jq -r '.[] | select((.tags//[])|index("type=completion")) |
        select((.tags//[])|index("state=complete")) | [.id,.paths[0]] | @tsv' "$catalog")
    (( ${#filters[@]} > 0 )) || return 0
    restic forget --group-by '' "${filters[@]}" --keep-daily 7 --keep-weekly 4 --keep-monthly 6 --prune
}

full_backup() {
    local run_id="full-$(date -u +%Y%m%dT%H%M%SZ)-$(od -An -N4 -tx1 /dev/urandom | tr -d ' \n')"
    local pending="$WORK_ROOT/runs/${run_id}.pending"
    local final="$WORK_ROOT/runs/${run_id}"
    current_run_id="$run_id"
    current_run_kind=full
    json_status full running "$run_id"
    assert_disk_headroom && acquire_global_lock || { json_status full failed "$run_id" 'preflight'; return 1; }
    mkdir -p "$pending"
    inventory "$pending"
    audit_grants reader "$pending"
    audit_grants metadata "$pending"
    record_run_state "$run_id" full running ''
    assert_global_lock_alive
    dump_snapshot "$pending"
    assert_global_lock_alive
    local backup_reader_account
    backup_reader_account="$(mysql_reader --batch --skip-column-names --execute='SELECT CURRENT_USER()')"
    [[ "$backup_reader_account" == "${BACKUP_READER_USER}@"* ]] || { echo 'Unexpected backup reader account identity.' >&2; return 1; }
    jq -n --arg run_id "$run_id" --slurpfile inventory "$pending/inventory.json" --slurpfile coordinate "$pending/source-coordinate.json" \
        --arg inventory_sha256 "$(<"$pending/inventory.sha256")" --arg generated_at "$(date -u +%FT%TZ)" \
        --arg mysqldump "$(mysqldump --version)" --arg restic "$(restic version)" --arg zstd "$(zstd --version | head -n1)" \
        --arg snapshot_sha256 "$(<"$pending/snapshot.sha256")" --arg backup_reader_account "$backup_reader_account" \
        '{run_id:$run_id,generated_at:$generated_at,inventory_sha256:$inventory_sha256,inventory:$inventory[0],
          source_coordinate:$coordinate[0],artifacts:{snapshot_sql_zst:{sha256:$snapshot_sha256}},
          backup_reader_account:$backup_reader_account,
          tools:{mysqldump:$mysqldump,restic:$restic,zstd:$zstd}}' >"$pending/manifest.json"
    sha256sum "$pending/manifest.json" | awk '{print $1}' >"$pending/manifest.sha256"
    current_manifest_digest="$(<"$pending/manifest.sha256")"
    assert_global_lock_alive
    local restic_output="$WORK_ROOT/status/${run_id}.restic.jsonl" snapshot
    retain_committed_full_snapshots
    restic backup --json --tag type=full --tag state=pending --tag "run=${run_id}" "$pending" | tee "$restic_output"
    snapshot="$(jq -er 'select(.message_type == "summary") | .snapshot_id' "$restic_output" | tail -n1)"
    [[ "$snapshot" =~ ^[0-9a-f]{64}$ ]] || { echo 'Restic did not return a full snapshot id.' >&2; return 1; }
    assert_global_lock_alive
    mv "$pending" "$final"
    record_artifact "$run_id" database_snapshot "$snapshot" snapshot.sql.zst \
        "$(stat -c %s "$final/snapshot.sql.zst")" "$(<"$final/snapshot.sha256")"
    record_artifact "$run_id" manifest "$snapshot" manifest.json \
        "$(stat -c %s "$final/manifest.json")" "$(<"$final/manifest.sha256")"
    snapshot="$(promote_repository_snapshot "$snapshot" full "$run_id")"
    current_repository_snapshot="$snapshot"
    inject_backup_failure after_snapshot_promotion
    record_artifact "$run_id" database_snapshot "$snapshot" snapshot.sql.zst \
        "$(stat -c %s "$final/snapshot.sql.zst")" "$(<"$final/snapshot.sha256")"
    inject_backup_failure after_database_snapshot_rebind
    record_artifact "$run_id" manifest "$snapshot" manifest.json \
        "$(stat -c %s "$final/manifest.json")" "$(<"$final/manifest.sha256")"
    inject_backup_failure after_manifest_rebind
    json_status full complete "$run_id"
    record_run_state "$run_id" full complete "$(<"$final/manifest.sha256")"
    publish_completion "$run_id" full "$snapshot" "$final"
    run_finalized=1
}

binlog_archive() {
    local run_id="binlog-$(date -u +%Y%m%dT%H%M%SZ)"
    local directory="$WORK_ROOT/binlogs/$run_id"
    local state_file="$WORK_ROOT/status/binlog-state.json" last_archived=''
    current_run_id="$run_id"
    current_run_kind=binlog
    json_status binlog running "$run_id"
    acquire_global_lock || { json_status binlog failed "$run_id" 'lifecycle_lock'; return 1; }
    mkdir -p "$directory"
    audit_grants archiver "$directory"
    audit_grants metadata "$directory"
    record_run_state "$run_id" binlog running ''
    assert_global_lock_alive
    local coverage_through_utc
    rotate_binlog_at_quiescent_boundary
    coverage_through_utc="$rotation_boundary"
    assert_global_lock_alive
    [[ -f "$state_file" ]] && last_archived="$(jq -r '.last_archived // empty' "$state_file")"
    [[ -z "$last_archived" || "$last_archived" =~ ^[a-zA-Z0-9_-]+\.[0-9]{6}$ ]] || {
        echo 'Invalid binlog archive state.' >&2; return 1;
    }
    local logs current log previous="$last_archived" count=0
    logs="$(mysql_archiver --batch --skip-column-names --execute='SHOW BINARY LOGS' | awk '{print $1}')"
    current="$(printf '%s\n' "$logs" | tail -n1)"
    while IFS= read -r log; do
        [[ -n "$log" && "$log" != "$current" ]] || continue
        [[ "$log" =~ ^[a-zA-Z0-9_-]+\.[0-9]{6}$ ]] || { echo 'Unexpected binary log name.' >&2; return 1; }
        [[ -z "$previous" || "${log%.*}" == "${previous%.*}" ]] || { echo 'Binary log prefix changed.' >&2; return 1; }
        [[ -z "$last_archived" || $((10#${log##*.})) -gt $((10#${last_archived##*.})) ]] || continue
        if [[ -n "$previous" ]] && (( 10#${log##*.} != 10#${previous##*.} + 1 )); then
            echo 'Binary log sequence gap detected.' >&2; return 1
        fi
        previous="$log"
        mysqlbinlog --defaults-extra-file="$defaults_file" --read-from-remote-server --raw --result-file="$directory/" "$log"
        [[ -s "$directory/$log" ]] || { echo 'Empty archived binary log.' >&2; return 1; }
        mysqlbinlog --verify-binlog-checksum "$directory/$log" >/dev/null
        sha256sum "$directory/$log" >>"$directory/SHA256SUMS"
        ((count += 1))
    done <<<"$logs"
    jq -n --arg run_id "$run_id" --arg current "$current" --arg first "$(find "$directory" -maxdepth 1 -type f -name '*.[0-9][0-9][0-9][0-9][0-9][0-9]' -printf '%f\n' | sort | head -n1)" \
        --arg last "$previous" --arg coverage_through_utc "$coverage_through_utc" --argjson files "$count" \
        '{run_id:$run_id,current_open_binlog:$current,first_archived_binlog:$first,last_archived_binlog:$last,
          archived_files:$files,coverage_through_utc:$coverage_through_utc,archived_at:(now|todateiso8601)}' >"$directory/manifest.json"
    sha256sum "$directory/manifest.json" | awk '{print $1}' >"$directory/manifest.sha256"
    current_manifest_digest="$(<"$directory/manifest.sha256")"
    assert_global_lock_alive
    local restic_output="$WORK_ROOT/status/${run_id}.restic.jsonl" snapshot
    restic backup --json --tag type=binlog --tag state=pending --tag "run=${run_id}" "$directory" | tee "$restic_output"
    snapshot="$(jq -er 'select(.message_type == "summary") | .snapshot_id' "$restic_output" | tail -n1)"
    [[ "$snapshot" =~ ^[0-9a-f]{64}$ ]] || { echo 'Restic did not return a binlog snapshot id.' >&2; return 1; }
    assert_global_lock_alive
    local archived_file
    while IFS= read -r archived_file; do
        record_artifact "$run_id" binlog "$snapshot" "$(basename "$archived_file")" \
            "$(stat -c %s "$archived_file")" "$(sha256sum "$archived_file" | awk '{print $1}')"
    done < <(find "$directory" -maxdepth 1 -type f -name '*.[0-9][0-9][0-9][0-9][0-9][0-9]' | sort)
    record_artifact "$run_id" manifest "$snapshot" manifest.json \
        "$(stat -c %s "$directory/manifest.json")" "$(<"$directory/manifest.sha256")"
    jq -n --arg last_archived "$previous" --arg run_id "$run_id" \
        '{last_archived:$last_archived,run_id:$run_id,updated_at:(now|todateiso8601)}' \
        >"${state_file}.tmp"
    snapshot="$(promote_repository_snapshot "$snapshot" binlog "$run_id")"
    current_repository_snapshot="$snapshot"
    inject_backup_failure after_snapshot_promotion
    local rebind_index=0
    while IFS= read -r archived_file; do
        record_artifact "$run_id" binlog "$snapshot" "$(basename "$archived_file")" \
            "$(stat -c %s "$archived_file")" "$(sha256sum "$archived_file" | awk '{print $1}')"
        ((rebind_index += 1))
        inject_backup_failure "after_binlog_artifact_rebind_${rebind_index}"
    done < <(find "$directory" -maxdepth 1 -type f -name '*.[0-9][0-9][0-9][0-9][0-9][0-9]' | sort)
    record_artifact "$run_id" manifest "$snapshot" manifest.json \
        "$(stat -c %s "$directory/manifest.json")" "$(<"$directory/manifest.sha256")"
    inject_backup_failure after_manifest_rebind
    find "$WORK_ROOT/binlogs" -mindepth 1 -maxdepth 1 -type d -mtime +"${BACKUP_BINLOG_LOCAL_RETENTION_DAYS:-7}" -exec rm -rf -- {} +
    json_status binlog complete "$run_id"
    record_run_state "$run_id" binlog complete "$(<"$directory/manifest.sha256")"
    publish_completion "$run_id" binlog "$snapshot" "$directory"
    mv -f "${state_file}.tmp" "$state_file"
    run_finalized=1
}

# Restore only the artifact subtree, not staging-parent ownership/attributes
# from the old host. Per-run artifact directories are created by this root
# backup process; no recovery capability expansion is needed.
restore_artifact_snapshot() {
    local snapshot="$1" kind="$2" run="$3" root="$4" path destination
    path="$(restic snapshots "$snapshot" --json | jq -er 'select(length==1) | .[0].paths | select(length==1) | .[0]')" || return 1
    if [[ "$kind" == full ]]; then
        [[ "$path" == */runs/"$run" || "$path" == */runs/"$run".pending ]] || return 1
        destination="$root/runs/$run"
    else
        [[ "$path" == */binlogs/"$run" ]] || return 1
        destination="$root/binlogs/$run"
    fi
    mkdir -p "$destination"
    restic restore "$snapshot:$path" --target "$destination"
}

restore_bound_binlog_archives() {
    local restore_root="$1"
    local snapshots_file="$restore_root/binlog-snapshots.json"
    local selected_file="$restore_root/selected-binlog-snapshots.tsv"
    local binlog_restore="$restore_root/binlog-restore"
    restic snapshots --tag type=binlog,state=complete --json >"$snapshots_file"
    : >"$selected_file"
    mkdir -p "$binlog_restore"

    local snapshot run_id
    while IFS=$'\t' read -r snapshot run_id; do
        [[ -n "$snapshot" && -n "$run_id" ]] || continue
        snapshot_is_completed_and_bound "$run_id" binlog "$snapshot" manifest || continue
        printf '%s\t%s\n' "$snapshot" "$run_id" >>"$selected_file"
        restore_artifact_snapshot "$snapshot" binlog "$run_id" "$binlog_restore"
    done < <(jq -r 'sort_by(.time)[] |
        [.id, ((.tags // []) | map(select(startswith("run="))) | first // "" | sub("^run=";""))] | @tsv' \
        "$snapshots_file")
    [[ -s "$selected_file" ]] || { echo 'No completed bound binlog archive exists.' >&2; return 1; }

    if independent_recovery; then
        local archive_manifest
        while IFS= read -r archive_manifest; do
            verify_completion_files "$(jq -er .run_id "$archive_manifest")" "$(dirname "$archive_manifest")" || return 1
        done < <(find "$binlog_restore" -name manifest.json -type f)
    fi
    local checksum_file checksum_dir
    while IFS= read -r checksum_file; do
        checksum_dir="$(dirname "$checksum_file")"
        local expected_checksum archived_path
        while read -r expected_checksum archived_path; do
            archived_path="$(basename "$archived_path")"
            [[ "$expected_checksum" =~ ^[0-9a-f]{64}$ && "$archived_path" =~ ^[A-Za-z0-9_-]+\.[0-9]{6}$ ]] || return 1
            [[ -s "$checksum_dir/$archived_path" &&
                "$(sha256sum "$checksum_dir/$archived_path" | awk '{print $1}')" == "$expected_checksum" ]] || return 1
        done <"$checksum_file"
    done < <(find "$binlog_restore" -name SHA256SUMS -type f | sort)
}

derive_recovery_target() {
    local restore_root="$1" requested="${2:-}"
    local coverage_file="$restore_root/binlog-coverages.txt"
    find "$restore_root/binlog-restore" -path '*/binlogs/binlog-*/manifest.json' -type f -print0 |
        xargs -0 -r -n1 jq -er '.coverage_through_utc' | sort >"$coverage_file"
    [[ -s "$coverage_file" ]] || { echo 'Archived binlogs lack a coverage boundary.' >&2; return 1; }
    local coverage target
    coverage="$(tail -n1 "$coverage_file")"
    date -u -d "$coverage" +%FT%TZ >/dev/null || { echo 'Invalid archived coverage boundary.' >&2; return 1; }
    target="${requested:-$coverage}"
    target="$(date -u -d "$target" +%FT%TZ)" || { echo 'Invalid RECOVERY_TARGET_UTC.' >&2; return 1; }
    (( $(date -u -d "$target" +%s) <= $(date -u -d "$coverage" +%s) )) || {
        echo 'Archived binlogs do not cover RECOVERY_TARGET_UTC.' >&2
        return 1
    }
    printf '%s\n' "$target"
}

select_completed_full_snapshot() {
    local target_utc="$1" output_file="$2"
    local snapshots_file="${output_file}.snapshots.json"
    restic snapshots --tag type=full,state=complete --json >"$snapshots_file"
    local target_epoch snapshot snapshot_time run_id snapshot_epoch
    target_epoch="$(date -u -d "$target_utc" +%s)"
    : >"$output_file"
    while IFS=$'\t' read -r snapshot snapshot_time run_id; do
        [[ -n "$snapshot" && -n "$snapshot_time" && -n "$run_id" ]] || continue
        snapshot_epoch="$(date -u -d "$snapshot_time" +%s)" || continue
        (( snapshot_epoch <= target_epoch )) || continue
        snapshot_is_completed_and_bound "$run_id" full "$snapshot" database_snapshot || continue
        printf '%s\t%s\t%s\n' "$snapshot" "$snapshot_time" "$run_id" >"$output_file"
        return 0
    done < <(jq -r 'sort_by(.time) | reverse[] |
        [.id, .time, ((.tags // []) | map(select(startswith("run="))) | first // "" | sub("^run=";""))] | @tsv' \
        "$snapshots_file")
    if jq -e 'length > 0' "$snapshots_file" >/dev/null; then
        echo 'RECOVERY_TARGET_UTC predates every eligible completed full snapshot.' >&2
    else
        echo 'No completed full snapshot exists.' >&2
    fi
    return 1
}

restore_drill() {
    local run_id="drill-$(date -u +%Y%m%dT%H%M%SZ)"
    local restore_root="$WORK_ROOT/restore-$run_id"
    local requested_target="${RECOVERY_TARGET_UTC:-}" target_utc
    [[ -z "$requested_target" ]] || date -u -d "$requested_target" +%FT%TZ >/dev/null || {
        echo 'Invalid RECOVERY_TARGET_UTC.' >&2; return 1;
    }
    current_run_id="$run_id"
    current_run_kind=restore_drill
    json_status restore_drill running "$run_id"
    mkdir -p "$restore_root"
    audit_grants metadata "$restore_root"
    record_run_state "$run_id" restore_drill running ''
    if ! independent_recovery; then
    current_drill_id="$(mysql_metadata --batch --skip-column-names --execute="
        INSERT INTO central.restore_drills (backup_run_id, state, target_utc, started_at, created_at, updated_at)
        VALUES (NULL, 'running', NULL, UTC_TIMESTAMP(), UTC_TIMESTAMP(), UTC_TIMESTAMP());
        SELECT LAST_INSERT_ID();")"
    [[ "$current_drill_id" =~ ^[0-9]+$ ]] || { echo 'Could not record restore drill.' >&2; return 1; }
    fi
    load_completions "$restore_root"
    restore_bound_binlog_archives "$restore_root"
    target_utc="$(derive_recovery_target "$restore_root" "$requested_target")"
    mysql_metadata --execute="UPDATE central.restore_drills SET target_utc='$(date -u -d "$target_utc" '+%F %T')', updated_at=UTC_TIMESTAMP() WHERE id=${current_drill_id}"
    local selection_file="$restore_root/selected-full.tsv" snapshot snapshot_time selected_full_run
    select_completed_full_snapshot "$target_utc" "$selection_file"
    IFS=$'\t' read -r snapshot snapshot_time selected_full_run <"$selection_file"
    restore_artifact_snapshot "$snapshot" full "$selected_full_run" "$restore_root"
    local manifest snapshot_dump full_run_id
    manifest="$(find "$restore_root" -path '*/runs/full-*/manifest.json' -type f -print -quit)"
    [[ -n "$manifest" ]] || { json_status restore_drill failed "$run_id" 'manifest_missing'; return 1; }
    if independent_recovery; then
        verify_completion_files "$(jq -er .run_id "$manifest")" "$(dirname "$manifest")" || return 1
    fi
    snapshot_dump="$(dirname "$manifest")/snapshot.sql.zst"
    [[ -s "$snapshot_dump" ]] || { json_status restore_drill failed "$run_id" 'snapshot_dump_missing'; return 1; }
    [[ "$(sha256sum "$snapshot_dump" | awk '{print $1}')" == "$(jq -r '.artifacts.snapshot_sql_zst.sha256' "$manifest")" ]] || {
        echo 'Snapshot dump digest mismatch.' >&2; return 1;
    }
    [[ "$(sha256sum "$(dirname "$manifest")/inventory.json" | awk '{print $1}')" == "$(jq -r '.inventory_sha256' "$manifest")" ]] || {
        echo 'Inventory digest mismatch.' >&2; return 1;
    }
    jq -e --slurpfile expected "$(dirname "$manifest")/inventory.json" \
        '.inventory == $expected[0]
         and (.inventory.schemas | type == "array")
         and (.inventory.registry | type == "array")
         and all(.inventory.registry[]; (.id | type == "string") and (.status | type == "string"))' \
        "$manifest" >/dev/null || { echo 'Manifest inventory is malformed or inconsistent.' >&2; return 1; }
    full_run_id="$(jq -er '.run_id' "$manifest")"
    [[ "$full_run_id" =~ ^full-[0-9]{8}T[0-9]{6}Z-[0-9a-f]{8}$ ]] || {
        echo 'Invalid full backup run id in manifest.' >&2
        return 1
    }
    [[ "$full_run_id" == "$selected_full_run" ]] || { echo 'Selected snapshot manifest run id mismatch.' >&2; return 1; }
    if ! independent_recovery; then
    [[ "$(mysql_metadata --batch --skip-column-names --execute="
        SELECT COUNT(*) FROM central.backup_runs
        WHERE id='${full_run_id}' AND state='complete'
          AND manifest_sha256='$(sha256sum "$manifest" | awk '{print $1}')'")" == 1 ]] || {
        echo 'Full snapshot manifest is not bound to completed metadata.' >&2
        return 1
    }
    fi
    mysql_metadata --execute="UPDATE central.restore_drills SET backup_run_id='${full_run_id}', updated_at=UTC_TIMESTAMP() WHERE id=${current_drill_id}"
    local source_file source_position replay_dir="$restore_root/replay"
    source_file="$(jq -er '.source_coordinate.file' "$manifest")"
    source_position="$(jq -er '.source_coordinate.position' "$manifest")"
    [[ "$source_file" =~ ^[A-Za-z0-9_-]+\.[0-9]{6}$ && "$source_position" =~ ^[0-9]+$ ]] || {
        echo 'Invalid source coordinate in manifest.' >&2; return 1;
    }
    mkdir -p "$replay_dir"
    local binlog_file destination
    while IFS= read -r binlog_file; do
        destination="$replay_dir/$(basename "$binlog_file")"
        if [[ -e "$destination" ]]; then
            cmp -s "$binlog_file" "$destination" || { echo 'Conflicting archived binlog copies.' >&2; return 1; }
        else
            cp "$binlog_file" "$destination"
        fi
    done < <(find "$restore_root/binlog-restore" -type f -name '*.[0-9][0-9][0-9][0-9][0-9][0-9]' | sort)
    [[ -s "$replay_dir/$source_file" ]] || { echo 'PITR source binlog is not archived.' >&2; return 1; }

    local sequence_check=$((10#${source_file##*.})) chain_file
    while IFS= read -r chain_file; do
        (( 10#${chain_file##*.} >= sequence_check )) || continue
        [[ "${chain_file%.*}" == "${source_file%.*}" ]] && (( 10#${chain_file##*.} == sequence_check )) || {
            echo 'PITR binlog sequence gap or prefix mismatch.' >&2; return 1;
        }
        mysqlbinlog --verify-binlog-checksum "$replay_dir/$chain_file" >/dev/null
        ((sequence_check += 1))
    done < <(find "$replay_dir" -maxdepth 1 -type f -printf '%f\n' | sort)
    write_defaults root "$RECOVERY_MYSQL_ROOT_PASSWORD"
    local deadline=$((SECONDS + 90))
    until mysql --defaults-extra-file="$defaults_file" --execute='SELECT 1' >/dev/null 2>&1; do
        (( SECONDS < deadline )) || { json_status restore_drill failed "$run_id" 'mysql_not_ready'; return 1; }
        sleep 2
    done
    zstd -dc "$snapshot_dump" | mysql --defaults-extra-file="$defaults_file"
    local archived_reader_account archived_reader_user archived_reader_host placeholder_password
    archived_reader_account="$(jq -er '.backup_reader_account' "$manifest")"
    archived_reader_user="${archived_reader_account%%@*}"
    archived_reader_host="${archived_reader_account#*@}"
    [[ "$archived_reader_user" == "$BACKUP_READER_USER" &&
        "$archived_reader_host" =~ ^[A-Za-z0-9._%/-]+$ && ${#archived_reader_host} -le 255 ]] || {
        echo 'Invalid backup reader identity in full manifest.' >&2
        return 1
    }
    placeholder_password="$(od -An -N32 -tx1 /dev/urandom | tr -d ' \n')"
    mysql --defaults-extra-file="$defaults_file" --execute="
        CREATE USER IF NOT EXISTS '${archived_reader_user}'@'${archived_reader_host}'
        IDENTIFIED BY '${placeholder_password}' ACCOUNT LOCK"

    local expected_sequence=$((10#${source_file##*.})) replay_file stop_datetime
    stop_datetime="$(date -u -d "$target_utc" '+%F %T')"
    while IFS= read -r replay_file; do
        (( 10#${replay_file##*.} >= expected_sequence )) || continue
        (( 10#${replay_file##*.} == expected_sequence )) || { echo 'PITR binlog sequence gap.' >&2; return 1; }
        if (( expected_sequence == 10#${source_file##*.} )); then
            mysqlbinlog --verify-binlog-checksum --start-position="$source_position" --stop-datetime="$stop_datetime" \
                "$replay_dir/$replay_file" | mysql --defaults-extra-file="$defaults_file"
        else
            mysqlbinlog --verify-binlog-checksum --stop-datetime="$stop_datetime" \
                "$replay_dir/$replay_file" | mysql --defaults-extra-file="$defaults_file"
        fi
        ((expected_sequence += 1))
    done < <(find "$replay_dir" -maxdepth 1 -type f -printf '%f\n' | sort)

    local restored_registry="$restore_root/restored-registry.tsv"
    local expected_schemas="$restore_root/expected-schemas.tsv"
    local actual_schemas="$restore_root/actual-schemas.txt"
    mysql --defaults-extra-file="$defaults_file" --batch --skip-column-names --raw --execute="
        SELECT t.id, t.status, COALESCE(a.database_created_at, '')
        FROM central.tenants t
        LEFT JOIN central.tenant_provisioning_attempts a ON a.id=t.current_provisioning_attempt_id
        ORDER BY t.id" >"$restored_registry"
    mysql --defaults-extra-file="$defaults_file" --batch --skip-column-names --raw --execute="
        SELECT schema_name FROM information_schema.schemata
        WHERE schema_name LIKE 'tenant\\_%' ESCAPE '\\\\' ORDER BY schema_name" >"$actual_schemas"
    : >"$expected_schemas"
    local tenant_id tenant_status database_created tenant_database
    while IFS=$'\t' read -r tenant_id tenant_status database_created; do
        [[ -n "$tenant_id" ]] || continue
        tenant_database="tenant_${tenant_id}"
        validate_database_name "$tenant_database" || { echo 'Restored registry has an invalid tenant id.' >&2; return 1; }
        if [[ "$tenant_status" == active || "$tenant_status" == inactive ]]; then
            [[ -n "$database_created" ]] || { echo "Eligible restored tenant lacks database_created_at: ${tenant_id}" >&2; return 1; }
            printf '%s\t%s\n' "$tenant_database" "$tenant_id" >>"$expected_schemas"
        elif [[ -n "$database_created" ]]; then
            echo "Ineligible restored tenant has a created database: ${tenant_id}" >&2
            return 1
        fi
    done <"$restored_registry"
    LC_ALL=C sort -o "$expected_schemas" "$expected_schemas"
    [[ "$(cut -f1 "$expected_schemas")" == "$(<"$actual_schemas")" ]] || {
        echo 'Restored tenant schemas do not exactly match the replayed central registry.' >&2
        return 1
    }

    local schema_metrics="$restore_root/schema-metrics.tsv"
    local marker table_list table table_rows exact_rows table_count fk_count users_count marker_count=0
    : >"$schema_metrics"
    while IFS=$'\t' read -r tenant_database tenant_id; do
        marker="$(mysql --defaults-extra-file="$defaults_file" --batch --skip-column-names --raw --execute="
            SELECT CONCAT(tenant_id, CHAR(9), database_name) FROM \`${tenant_database}\`.tenant_database_metadata WHERE singleton_id=1")"
        [[ "$marker" == "${tenant_id}"$'\t'"${tenant_database}" ]] || {
            echo "Restored marker mismatch: ${tenant_database}" >&2
            return 1
        }
        table_list="$restore_root/${tenant_database}.tables"
        mysql --defaults-extra-file="$defaults_file" --batch --skip-column-names --raw --execute="
            SELECT table_name FROM information_schema.tables
            WHERE table_schema='${tenant_database}' AND table_type='BASE TABLE' ORDER BY table_name" >"$table_list"
        table_count="$(grep -c . "$table_list" || true)"
        (( table_count > 1 )) || { echo "Restored tenant has no meaningful table inventory: ${tenant_database}" >&2; return 1; }
        exact_rows=0
        while IFS= read -r table; do
            [[ "$table" =~ ^[A-Za-z0-9_]+$ ]] || { echo 'Invalid restored table identifier.' >&2; return 1; }
            table_rows="$(mysql --defaults-extra-file="$defaults_file" --batch --skip-column-names --execute="
                SELECT COUNT(*) FROM \`${tenant_database}\`.\`${table}\`")"
            (( exact_rows += table_rows ))
        done <"$table_list"
        fk_count="$(mysql --defaults-extra-file="$defaults_file" --batch --skip-column-names --execute="
            SELECT COUNT(*) FROM information_schema.referential_constraints WHERE constraint_schema='${tenant_database}'")"
        users_count="$(mysql --defaults-extra-file="$defaults_file" --batch --skip-column-names --execute="
            SELECT COUNT(*) FROM \`${tenant_database}\`.users")"
        (( exact_rows >= 2 && users_count > 0 && fk_count > 0 )) || {
            echo "Restored tenant row/FK verification failed: ${tenant_database}" >&2
            return 1
        }
        mysqlcheck --defaults-extra-file="$defaults_file" --databases "$tenant_database" --check >/dev/null
        printf '%s\t%s\t%s\t%s\t%s\n' "$tenant_database" "$table_count" "$exact_rows" "$users_count" "$fk_count" >>"$schema_metrics"
        ((marker_count += 1))
    done <"$expected_schemas"
    local registry_count schema_count table_count_total fk_count_total evidence
    registry_count="$(grep -c . "$restored_registry" || true)"
    schema_count="$(grep -c . "$expected_schemas" || true)"
    (( marker_count == schema_count && schema_count > 0 )) || { echo 'Restored marker count mismatch.' >&2; return 1; }
    table_count_total="$(awk -F'\t' '{sum += $2} END {print sum+0}' "$schema_metrics")"
    fk_count_total="$(awk -F'\t' '{sum += $5} END {print sum+0}' "$schema_metrics")"
    local schema_evidence
    schema_evidence="$(jq -Rn '[inputs | split("\t") | {
        database:.[0],tables:(.[1]|tonumber),exact_rows:(.[2]|tonumber),
        users:(.[3]|tonumber),foreign_keys:(.[4]|tonumber)}]' <"$schema_metrics")"
    evidence="$(jq -cn --arg run_id "$run_id" --arg snapshot "$snapshot" --arg target_utc "$target_utc" \
        --arg manifest_sha256 "$(sha256sum "$manifest" | awk '{print $1}')" --argjson registry_count "$registry_count" \
        --argjson schema_count "$schema_count" --argjson marker_count "$marker_count" --argjson table_count "$table_count_total" \
        --argjson foreign_key_count "$fk_count_total" --argjson schemas "$schema_evidence" \
        '{run_id:$run_id,snapshot:$snapshot,target_utc:$target_utc,manifest_sha256:$manifest_sha256,
          inventory_digest_verified:true,binlog_digests_verified:true,markers_verified:$marker_count,
          counts:{registry:$registry_count,schemas:$schema_count,tables:$table_count,foreign_keys:$foreign_key_count},
          schema_verification:$schemas,mysqlcheck:"passed",state:"complete",completed_at:(now|todateiso8601)}')"
    printf '%s\n' "$evidence" >"$WORK_ROOT/status/restore-drill-evidence.json"
    current_manifest_digest="$(sha256sum "$manifest" | awk '{print $1}')"
    record_drill_state "$current_drill_id" complete "$evidence"
    record_run_state "$run_id" restore_drill complete "$current_manifest_digest"
    json_status restore_drill complete "$run_id"
    run_finalized=1
}

restore_tenant_drill() {
    local run_id="tenant-drill-$(date -u +%Y%m%dT%H%M%SZ)"
    local restore_root="$WORK_ROOT/restore-$run_id"
    local requested_target="${RECOVERY_TARGET_UTC:-}" target_utc
    current_run_id="$run_id"
    current_run_kind=restore_drill
    json_status restore_tenant_drill running "$run_id"
    mkdir -p "$restore_root"
    audit_grants metadata "$restore_root"
    record_run_state "$run_id" restore_drill running ''
    if ! independent_recovery; then
    current_drill_id="$(mysql_metadata --batch --skip-column-names --execute="
        INSERT INTO central.restore_drills (backup_run_id, state, target_utc, started_at, created_at, updated_at)
        VALUES (NULL, 'running', NULL, UTC_TIMESTAMP(), UTC_TIMESTAMP(), UTC_TIMESTAMP());
        SELECT LAST_INSERT_ID();")"
    [[ "$current_drill_id" =~ ^[0-9]+$ ]] || return 1
    fi
    load_completions "$restore_root"
    restore_bound_binlog_archives "$restore_root"
    target_utc="$(derive_recovery_target "$restore_root" "$requested_target")"
    local selection_file="$restore_root/selected-full.tsv" snapshot snapshot_time full_run_id
    select_completed_full_snapshot "$target_utc" "$selection_file"
    IFS=$'\t' read -r snapshot snapshot_time full_run_id <"$selection_file"
    restore_artifact_snapshot "$snapshot" full "$full_run_id" "$restore_root"
    local manifest snapshot_dump inventory_file
    manifest="$(find "$restore_root" -path '*/runs/full-*/manifest.json' -type f -print -quit)"
    [[ -n "$manifest" && "$(jq -er '.run_id' "$manifest")" == "$full_run_id" ]] || {
        echo 'Single-tenant drill full manifest mismatch.' >&2
        return 1
    }
    if independent_recovery; then
        verify_completion_files "$(jq -er .run_id "$manifest")" "$(dirname "$manifest")" || return 1
    fi
    snapshot_dump="$(dirname "$manifest")/snapshot.sql.zst"
    inventory_file="$(dirname "$manifest")/inventory.json"
    [[ -s "$snapshot_dump" &&
        "$(sha256sum "$snapshot_dump" | awk '{print $1}')" == "$(jq -er '.artifacts.snapshot_sql_zst.sha256' "$manifest")" ]] || {
        echo 'Single-tenant drill snapshot digest mismatch.' >&2
        return 1
    }
    [[ -s "$inventory_file" &&
        "$(sha256sum "$inventory_file" | awk '{print $1}')" == "$(jq -er '.inventory_sha256' "$manifest")" ]] || {
        echo 'Single-tenant drill inventory digest mismatch.' >&2
        return 1
    }
    if ! independent_recovery; then
    [[ "$(mysql_metadata --batch --skip-column-names --execute="
        SELECT COUNT(*) FROM central.backup_runs
        WHERE id='${full_run_id}' AND state='complete'
          AND manifest_sha256='$(sha256sum "$manifest" | awk '{print $1}')'")" == 1 ]] || return 1
    fi
    local tenant_database="${RECOVERY_TENANT_ID:-}"
    if [[ -n "$tenant_database" && "$tenant_database" != tenant_* ]]; then
        tenant_database="tenant_${tenant_database}"
    fi
    [[ -n "$tenant_database" ]] || tenant_database="$(jq -er '.inventory.schemas | first' "$manifest")"
    validate_database_name "$tenant_database" || { echo 'Invalid single-tenant recovery target.' >&2; return 1; }
    jq -e --arg database "$tenant_database" '.inventory.schemas | index($database) != null' "$manifest" >/dev/null || {
        echo 'Single-tenant target is absent from the selected full snapshot.' >&2
        return 1
    }

    write_defaults root "$RECOVERY_MYSQL_ROOT_PASSWORD"
    local deadline=$((SECONDS + 90))
    until mysql --defaults-extra-file="$defaults_file" --execute='SELECT 1' >/dev/null 2>&1; do
        (( SECONDS < deadline )) || return 1
        sleep 2
    done
    local selected_sql="$restore_root/${tenant_database}.sql"
    zstd -dc "$snapshot_dump" | awk -v marker="-- Current Database: \`${tenant_database}\`" '
        /^-- Current Database: `/ {
            seen_database=1
            if (found && $0 != marker) exit
            printing=($0 == marker)
            if (printing) found=1
        }
        !seen_database { print; next }
        printing { print }
        END { if (!found) exit 42 }
    ' >"$selected_sql"
    [[ -s "$selected_sql" ]] || { echo 'Could not extract selected tenant from atomic dump.' >&2; return 1; }
    mysql --defaults-extra-file="$defaults_file" <"$selected_sql"

    local actual_schemas="$restore_root/actual-tenant-schemas.txt"
    mysql --defaults-extra-file="$defaults_file" --batch --skip-column-names --execute="
        SELECT schema_name FROM information_schema.schemata
        WHERE schema_name LIKE 'tenant\\_%' ESCAPE '\\\\' ORDER BY schema_name" >"$actual_schemas"
    [[ "$(<"$actual_schemas")" == "$tenant_database" ]] || {
        echo 'Single-tenant drill restored additional tenant schemas.' >&2
        return 1
    }
    [[ "$(mysql --defaults-extra-file="$defaults_file" --batch --skip-column-names --execute="
        SELECT COUNT(*) FROM information_schema.schemata WHERE schema_name='central'")" == 0 ]] || {
        echo 'Single-tenant drill unexpectedly restored central.' >&2
        return 1
    }
    local marker expected_tenant_id table_count users_count fk_count
    expected_tenant_id="${tenant_database#tenant_}"
    marker="$(mysql --defaults-extra-file="$defaults_file" --batch --skip-column-names --raw --execute="
        SELECT CONCAT(tenant_id, CHAR(9), database_name) FROM \`${tenant_database}\`.tenant_database_metadata WHERE singleton_id=1")"
    [[ "$marker" == "${expected_tenant_id}"$'\t'"${tenant_database}" ]] || return 1
    table_count="$(mysql --defaults-extra-file="$defaults_file" --batch --skip-column-names --execute="
        SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='${tenant_database}' AND table_type='BASE TABLE'")"
    users_count="$(mysql --defaults-extra-file="$defaults_file" --batch --skip-column-names --execute="
        SELECT COUNT(*) FROM \`${tenant_database}\`.users")"
    fk_count="$(mysql --defaults-extra-file="$defaults_file" --batch --skip-column-names --execute="
        SELECT COUNT(*) FROM information_schema.referential_constraints WHERE constraint_schema='${tenant_database}'")"
    (( table_count > 1 && users_count > 0 && fk_count > 0 )) || return 1
    mysqlcheck --defaults-extra-file="$defaults_file" --databases "$tenant_database" --check >/dev/null
    local evidence
    evidence="$(jq -cn --arg run_id "$run_id" --arg snapshot "$snapshot" --arg base_snapshot_utc "$snapshot_time" \
        --arg selection_cutoff_utc "$target_utc" \
        --arg database "$tenant_database" --argjson tables "$table_count" --argjson users "$users_count" --argjson fks "$fk_count" \
        '{run_id:$run_id,snapshot:$snapshot,base_snapshot_utc:$base_snapshot_utc,
          selection_cutoff_utc:$selection_cutoff_utc,database:$database,isolation_verified:true,
          counts:{tables:$tables,users:$users,foreign_keys:$fks},state:"complete"}')"
    mysql_metadata --execute="UPDATE central.restore_drills SET backup_run_id='${full_run_id}', target_utc='$(date -u -d "$snapshot_time" '+%F %T')', updated_at=UTC_TIMESTAMP() WHERE id=${current_drill_id}"
    record_drill_state "$current_drill_id" complete "$evidence"
    record_run_state "$run_id" restore_drill complete "$(sha256sum "$manifest" | awk '{print $1}')"
    printf '%s\n' "$evidence" >"$WORK_ROOT/status/restore-tenant-drill-evidence.json"
    json_status restore_tenant_drill complete "$run_id"
    run_finalized=1
}

case "$mode" in
    full) full_backup ;;
    binlogs) binlog_archive ;;
    restore-drill) restore_drill ;;
    restore-tenant-drill) restore_tenant_drill ;;
esac
