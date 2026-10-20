#!/bin/bash
set -Eeuo pipefail

readonly TEST_ID="saas-pitr-$RANDOM-$$"
readonly TEST_ROOT="$(mktemp -d "/tmp/${TEST_ID}.XXXXXX")"
readonly NETWORK="$TEST_ID"
readonly SOURCE="${TEST_ID}-source"
readonly ARCHIVE="${TEST_ID}-archive"
readonly HARD_CRASH="${TEST_ID}-hard-crash"
readonly RECOVERY_BOUNDARY="${TEST_ID}-recovery-boundary"
readonly RECOVERY="${TEST_ID}-recovery"
readonly RECOVERY_SINGLE="${TEST_ID}-recovery-single"
readonly IMAGE="${BACKUP_TEST_IMAGE:-saas-capstone-backup:pitr-test}"
export RECOVERY_METADATA_MODE=connected
readonly ROOT_PASSWORD='pitr-test-root-password'

cleanup() {
    local status=$?
    trap - EXIT
    docker rm -f -v "$SOURCE" "$ARCHIVE" "$HARD_CRASH" "$RECOVERY_BOUNDARY" "$RECOVERY" "$RECOVERY_SINGLE" >/dev/null 2>&1 || true
    docker network rm "$NETWORK" >/dev/null 2>&1 || true
    if (( status != 0 )) && [[ "${PITR_KEEP_FAILED:-0}" == 1 ]]; then
        echo "Preserved failed PITR fixture: $TEST_ROOT" >&2
        exit "$status"
    fi
    if [[ "$TEST_ROOT" == /tmp/saas-pitr-* && -d "$TEST_ROOT" ]]; then
        docker run --rm -v "$TEST_ROOT:/cleanup" --entrypoint chmod alpine:3.20 \
            -R ugo+rwX /cleanup >/dev/null 2>&1 || true
        rm -rf -- "$TEST_ROOT"
    fi
    exit "$status"
}
trap cleanup EXIT

mkdir -p "$TEST_ROOT"/{work,repository,secrets}
chmod 0700 "$TEST_ROOT" "$TEST_ROOT"/{work,repository,secrets}
for secret in backup-reader metadata lifecycle archiver restic recovery-root aws-id aws-key; do
    printf '%s-test-secret\n' "$secret" >"$TEST_ROOT/secrets/$secret"
done
printf '%s\n' "$ROOT_PASSWORD" >"$TEST_ROOT/secrets/recovery-root"

docker network create "$NETWORK" >/dev/null
docker run -d --name "$SOURCE" --network "$NETWORK" --network-alias source \
    -e MYSQL_ROOT_PASSWORD="$ROOT_PASSWORD" mysql:8.4 \
    --server-id=41 --log-bin=binlog --binlog-format=ROW >/dev/null

for _ in $(seq 1 45); do
    docker exec "$SOURCE" mysql -uroot -p"$ROOT_PASSWORD" --execute='SELECT 1' >/dev/null 2>&1 && break
    sleep 1
done
docker exec "$SOURCE" mysql -uroot -p"$ROOT_PASSWORD" --execute='SELECT 1' >/dev/null

docker exec -i "$SOURCE" mysql -uroot -p"$ROOT_PASSWORD" <<'SQL'
CREATE DATABASE central;
CREATE DATABASE tenant_alpha;
CREATE TABLE central.tenants (
  id VARCHAR(64) PRIMARY KEY, status VARCHAR(20) NOT NULL,
  current_provisioning_attempt_id VARCHAR(64)
);
CREATE TABLE central.tenant_provisioning_attempts (
  id VARCHAR(64) PRIMARY KEY, database_created_at TIMESTAMP NULL
);
CREATE TABLE central.migrations (id BIGINT PRIMARY KEY AUTO_INCREMENT, migration VARCHAR(255));
CREATE TABLE central.backup_runs (
  id VARCHAR(80) PRIMARY KEY, kind ENUM('full','binlog','restore_drill') NOT NULL,
  state ENUM('running','complete','failed') NOT NULL, manifest_sha256 CHAR(64),
  started_at TIMESTAMP NOT NULL, finished_at TIMESTAMP NULL,
  created_at TIMESTAMP NULL, updated_at TIMESTAMP NULL
);
CREATE TABLE central.backup_artifacts (
  id BIGINT PRIMARY KEY AUTO_INCREMENT, backup_run_id VARCHAR(80) NOT NULL,
  kind VARCHAR(32), repository_snapshot_id VARCHAR(128), path VARCHAR(512),
  size_bytes BIGINT UNSIGNED, sha256 CHAR(64), created_at TIMESTAMP NULL, updated_at TIMESTAMP NULL,
  UNIQUE KEY artifact_path (backup_run_id, path)
);
CREATE TABLE central.restore_drills (
  id BIGINT PRIMARY KEY AUTO_INCREMENT, backup_run_id VARCHAR(80),
  state ENUM('running','complete','failed') NOT NULL, target_utc TIMESTAMP NULL,
  verification JSON, started_at TIMESTAMP NOT NULL, finished_at TIMESTAMP NULL,
  created_at TIMESTAMP NULL, updated_at TIMESTAMP NULL
);
CREATE TABLE tenant_alpha.tenant_database_metadata (
  singleton_id TINYINT PRIMARY KEY, tenant_id VARCHAR(64), database_name VARCHAR(64)
);
CREATE TABLE tenant_alpha.users (id BIGINT PRIMARY KEY, name VARCHAR(100));
CREATE TABLE tenant_alpha.orders (
  id BIGINT PRIMARY KEY, user_id BIGINT NOT NULL,
  CONSTRAINT orders_user_fk FOREIGN KEY (user_id) REFERENCES users(id)
);
INSERT INTO central.tenants VALUES ('alpha','active','attempt-alpha');
INSERT INTO central.tenant_provisioning_attempts VALUES ('attempt-alpha',UTC_TIMESTAMP());
INSERT INTO central.migrations(migration) VALUES ('fixture');
INSERT INTO tenant_alpha.tenant_database_metadata VALUES (1,'alpha','tenant_alpha');
INSERT INTO tenant_alpha.users VALUES (1,'before-backup');
INSERT INTO tenant_alpha.orders VALUES (1,1);

CREATE USER 'backup_reader'@'%' IDENTIFIED BY 'backup-reader-test-secret';
GRANT SELECT, SHOW VIEW, TRIGGER, EVENT ON central.* TO 'backup_reader'@'%';
GRANT SELECT, SHOW VIEW, TRIGGER, EVENT ON tenant_alpha.* TO 'backup_reader'@'%';
GRANT SHOW DATABASES, SHOW_ROUTINE, REPLICATION CLIENT, RELOAD ON *.* TO 'backup_reader'@'%';
CREATE USER 'binlog_archiver'@'%' IDENTIFIED BY 'archiver-test-secret';
GRANT RELOAD, REPLICATION CLIENT, REPLICATION SLAVE ON *.* TO 'binlog_archiver'@'%';
CREATE USER 'backup_metadata_writer'@'%' IDENTIFIED BY 'metadata-test-secret';
GRANT SELECT, INSERT, UPDATE ON central.backup_runs TO 'backup_metadata_writer'@'%';
GRANT SELECT, INSERT, UPDATE ON central.backup_artifacts TO 'backup_metadata_writer'@'%';
GRANT SELECT, INSERT, UPDATE ON central.restore_drills TO 'backup_metadata_writer'@'%';
CREATE USER 'lifecycle_lock'@'%' IDENTIFIED BY 'lifecycle-test-secret';
SQL

common_args=(-e RECOVERY_METADATA_MODE=connected
    --rm --network "$NETWORK"
    -v "$TEST_ROOT/work:/work"
    -v "$TEST_ROOT/repository:/repository"
    -v "$TEST_ROOT/secrets:/secrets:ro"
    -e MYSQL_HOST=source -e MYSQL_METADATA_HOST=source
    -e BACKUP_MIN_FREE_KB=1 -e BACKUP_GLOBAL_LOCK_TIMEOUT=5
    -e RESTIC_REPOSITORY=/repository
    -e BACKUP_READER_PASSWORD_FILE=/secrets/backup-reader
    -e BACKUP_METADATA_PASSWORD_FILE=/secrets/metadata
    -e LIFECYCLE_LOCK_PASSWORD_FILE=/secrets/lifecycle
    -e BINLOG_ARCHIVER_PASSWORD_FILE=/secrets/archiver
    -e RESTIC_PASSWORD_FILE=/secrets/restic
    -e AWS_ACCESS_KEY_ID_FILE=/secrets/aws-id
    -e AWS_SECRET_ACCESS_KEY_FILE=/secrets/aws-key
)

docker run "${common_args[@]}" --entrypoint sh "$IMAGE" -lc \
    'export RESTIC_PASSWORD="$(cat /secrets/restic)"; restic init'

for failpoint in after_snapshot_promotion after_database_snapshot_rebind after_manifest_rebind; do
    failpoint_mode=error
    [[ "$failpoint" == after_snapshot_promotion ]] && failpoint_mode=signal
    if docker run "${common_args[@]}" \
        -e BACKUP_TEST_FAILPOINT="$failpoint" -e BACKUP_TEST_FAILPOINT_MODE="$failpoint_mode" \
        "$IMAGE" full; then
        echo "Injected failpoint unexpectedly completed: ${failpoint}" >&2
        exit 1
    fi
done
[[ "$(docker exec "$SOURCE" mysql -uroot -p"$ROOT_PASSWORD" --batch --skip-column-names --execute="
    SELECT COUNT(*) FROM (
      SELECT r.id
      FROM central.backup_runs r
      JOIN central.backup_artifacts a ON a.backup_run_id=r.id
      WHERE r.kind='full' AND r.state='failed' AND r.finished_at IS NOT NULL
      GROUP BY r.id
      HAVING COUNT(*)=2 AND COUNT(DISTINCT a.repository_snapshot_id)=1
    ) failed_consistent_runs")" == 3 ]]
[[ "$(docker exec "$SOURCE" mysql -uroot -p"$ROOT_PASSWORD" --batch --skip-column-names \
    --execute="SELECT COUNT(*) FROM central.backup_runs WHERE kind='full' AND state='complete'")" == 0 ]]
[[ "$(docker run "${common_args[@]}" --entrypoint sh "$IMAGE" -lc '
    export RESTIC_PASSWORD="$(cat /secrets/restic)"
    restic snapshots --tag type=full,state=failed --json | jq "length"
')" == 3 ]]

docker run "${common_args[@]}" "$IMAGE" full

IFS=$'\t' read -r base_full_run_id base_snapshot_id < <(
    docker exec "$SOURCE" mysql -uroot -p"$ROOT_PASSWORD" --batch --skip-column-names --execute="
        SELECT r.id, MAX(CASE WHEN a.kind='database_snapshot' THEN a.repository_snapshot_id END)
        FROM central.backup_runs r
        JOIN central.backup_artifacts a ON a.backup_run_id=r.id
        WHERE r.kind='full' AND r.state='complete' AND r.finished_at IS NOT NULL
        GROUP BY r.id
        HAVING COUNT(*)=2 AND COUNT(DISTINCT a.repository_snapshot_id)=1
        ORDER BY MAX(r.finished_at) DESC
        LIMIT 1")
[[ "$base_full_run_id" =~ ^full-[0-9]{8}T[0-9]{6}Z-[0-9a-f]{8}$ ]]
[[ "$base_snapshot_id" =~ ^[0-9a-f]{64}$ ]]

# A process-level crash cannot run the EXIT trap. Freeze immediately after
# Restic promotion, SIGKILL the container, and retain the durable crash state.
hard_crash_log="$TEST_ROOT/hard-crash.log"
docker run "${common_args[@]}" --name "$HARD_CRASH" \
    -e BACKUP_TEST_FAILPOINT=after_snapshot_promotion \
    -e BACKUP_TEST_FAILPOINT_MODE=pause \
    "$IMAGE" full >"$hard_crash_log" 2>&1 &
hard_crash_pid=$!
for _ in $(seq 1 600); do
    grep -q '^BACKUP_FAILPOINT_PAUSED=after_snapshot_promotion$' "$hard_crash_log" 2>/dev/null && break
    kill -0 "$hard_crash_pid" 2>/dev/null || break
    sleep 0.1
done
grep -q '^BACKUP_FAILPOINT_PAUSED=after_snapshot_promotion$' "$hard_crash_log"
[[ "$(docker inspect --format '{{.State.Running}}' "$HARD_CRASH")" == true ]]

hard_crash_run_id="$(docker exec "$SOURCE" mysql -uroot -p"$ROOT_PASSWORD" --batch --skip-column-names \
    --execute="SELECT id FROM central.backup_runs
        WHERE kind='full' AND state='running'
        ORDER BY created_at DESC LIMIT 1")"
[[ "$hard_crash_run_id" =~ ^full-[0-9]{8}T[0-9]{6}Z-[0-9a-f]{8}$ ]]
hard_crash_artifact_snapshot="$(docker exec "$SOURCE" mysql -uroot -p"$ROOT_PASSWORD" --batch --skip-column-names \
    --execute="SELECT MIN(repository_snapshot_id)
        FROM central.backup_artifacts
        WHERE backup_run_id='${hard_crash_run_id}'")"
[[ "$hard_crash_artifact_snapshot" =~ ^[0-9a-f]{64}$ ]]
[[ "$(docker exec "$SOURCE" mysql -uroot -p"$ROOT_PASSWORD" --batch --skip-column-names \
    --execute="SELECT COUNT(*) FROM central.backup_artifacts
        WHERE backup_run_id='${hard_crash_run_id}'")" == 2 ]]
[[ "$(docker exec "$SOURCE" mysql -uroot -p"$ROOT_PASSWORD" --batch --skip-column-names \
    --execute="SELECT COUNT(DISTINCT repository_snapshot_id)
        FROM central.backup_artifacts
        WHERE backup_run_id='${hard_crash_run_id}'")" == 1 ]]
hard_crash_repository_snapshot="$(docker run "${common_args[@]}" \
    -e HARD_CRASH_RUN_ID="$hard_crash_run_id" --entrypoint sh "$IMAGE" -lc '
        export RESTIC_PASSWORD="$(cat /secrets/restic)"
        restic snapshots --tag "type=full,state=complete,run=${HARD_CRASH_RUN_ID}" --json |
            jq -er "sort_by(.time) | last.id"
    ')"
[[ "$hard_crash_repository_snapshot" =~ ^[0-9a-f]{64}$ ]]
[[ "$hard_crash_repository_snapshot" != "$hard_crash_artifact_snapshot" ]]

docker kill --signal KILL "$HARD_CRASH" >/dev/null
if wait "$hard_crash_pid"; then
    echo 'SIGKILLed backup container unexpectedly exited successfully.' >&2
    exit 1
fi
[[ "$(docker exec "$SOURCE" mysql -uroot -p"$ROOT_PASSWORD" --batch --skip-column-names \
    --execute="SELECT COUNT(*) FROM central.backup_runs
        WHERE id='${hard_crash_run_id}' AND state='running' AND finished_at IS NULL")" == 1 ]]
[[ "$(docker exec "$SOURCE" mysql -uroot -p"$ROOT_PASSWORD" --batch --skip-column-names \
    --execute="SELECT COUNT(*) FROM central.backup_artifacts
        WHERE backup_run_id='${hard_crash_run_id}'
          AND repository_snapshot_id='${hard_crash_artifact_snapshot}'")" == 2 ]]
[[ "$(docker run "${common_args[@]}" -e HARD_CRASH_RUN_ID="$hard_crash_run_id" \
    --entrypoint sh "$IMAGE" -lc '
        export RESTIC_PASSWORD="$(cat /secrets/restic)"
        restic snapshots --tag "type=full,state=complete,run=${HARD_CRASH_RUN_ID}" --json | jq "length"
    ')" == 1 ]]

# A newer repository object that never completed metadata finalization must
# never displace the completed base snapshot.
docker run "${common_args[@]}" --entrypoint sh "$IMAGE" -lc '
    export RESTIC_PASSWORD="$(cat /secrets/restic)"
    mkdir -p /work/pending-fixture
    printf "not-a-database-snapshot\n" >/work/pending-fixture/manifest.json
    restic backup --tag type=full --tag state=pending /work/pending-fixture >/dev/null
'

docker exec -i "$SOURCE" mysql -uroot -p"$ROOT_PASSWORD" <<'SQL'
INSERT INTO tenant_alpha.users VALUES (2,'after-backup');
INSERT INTO tenant_alpha.orders VALUES (2,2);
CREATE DATABASE tenant_beta;
CREATE TABLE tenant_beta.tenant_database_metadata (
  singleton_id TINYINT PRIMARY KEY, tenant_id VARCHAR(64), database_name VARCHAR(64)
);
CREATE TABLE tenant_beta.users (id BIGINT PRIMARY KEY, name VARCHAR(100));
CREATE TABLE tenant_beta.orders (
  id BIGINT PRIMARY KEY, user_id BIGINT NOT NULL,
  CONSTRAINT beta_orders_user_fk FOREIGN KEY (user_id) REFERENCES users(id)
);
INSERT INTO central.tenants VALUES ('beta','active','attempt-beta');
INSERT INTO central.tenant_provisioning_attempts VALUES ('attempt-beta',UTC_TIMESTAMP());
INSERT INTO tenant_beta.tenant_database_metadata VALUES (1,'beta','tenant_beta');
INSERT INTO tenant_beta.users VALUES (1,'created-after-full');
INSERT INTO tenant_beta.orders VALUES (1,1);
GRANT SELECT, SHOW VIEW, TRIGGER, EVENT ON tenant_beta.* TO 'backup_reader'@'%';
SQL

gate_log="$TEST_ROOT/gate.log"
transaction_log="$TEST_ROOT/transaction.log"
new_writer_log="$TEST_ROOT/new-writer.log"
archive_log="$TEST_ROOT/archive.log"
docker exec "$SOURCE" mysql -uroot -p"$ROOT_PASSWORD" --batch --skip-column-names --unbuffered --execute="
    SELECT CONNECTION_ID();
    SELECT GET_LOCK('pitr_test_gate', 0);
    SELECT SLEEP(60);" >"$gate_log" 2>&1 &
gate_exec_pid=$!
for _ in $(seq 1 100); do
    grep -qE '^[0-9]+$' "$gate_log" 2>/dev/null && break
    sleep 0.05
done
gate_connection_id="$(grep -E '^[0-9]+$' "$gate_log" | head -n1)"
[[ "$gate_connection_id" =~ ^[0-9]+$ ]]
[[ "$(docker exec "$SOURCE" mysql -uroot -p"$ROOT_PASSWORD" --batch --skip-column-names \
    --execute="SELECT IS_USED_LOCK('pitr_test_gate') IS NOT NULL")" == 1 ]]

docker exec "$SOURCE" mysql -uroot -p"$ROOT_PASSWORD" --batch --skip-column-names --unbuffered --execute="
    START TRANSACTION;
    SELECT CONNECTION_ID();
    INSERT INTO tenant_alpha.users VALUES (3,'committed-after-boundary');
    INSERT INTO tenant_alpha.orders VALUES (3,3);
    SELECT GET_LOCK('pitr_test_ready', 0);
    SELECT GET_LOCK('pitr_test_gate', 30);
    COMMIT;
    SELECT DATE_FORMAT(UTC_TIMESTAMP(), '%Y-%m-%dT%H:%i:%sZ');
    SELECT RELEASE_LOCK('pitr_test_ready');" >"$transaction_log" 2>&1 &
transaction_pid=$!
for _ in $(seq 1 100); do
    [[ "$(docker exec "$SOURCE" mysql -uroot -p"$ROOT_PASSWORD" --batch --skip-column-names \
        --execute="SELECT IS_USED_LOCK('pitr_test_ready') IS NOT NULL")" == 1 ]] && break
    sleep 0.05
done
[[ "$(docker exec "$SOURCE" mysql -uroot -p"$ROOT_PASSWORD" --batch --skip-column-names \
    --execute="SELECT IS_USED_LOCK('pitr_test_ready') IS NOT NULL")" == 1 ]]
transaction_connection_id="$(grep -E '^[0-9]+$' "$transaction_log" | head -n1)"
[[ "$transaction_connection_id" =~ ^[0-9]+$ ]]
[[ "$(docker exec "$SOURCE" mysql -uroot -p"$ROOT_PASSWORD" --batch --skip-column-names \
    --execute="SELECT COUNT(*) FROM information_schema.innodb_trx
        WHERE trx_mysql_thread_id=${transaction_connection_id}
          AND trx_state='RUNNING' AND trx_rows_modified=2")" == 1 ]]
[[ "$(docker exec "$SOURCE" mysql -uroot -p"$ROOT_PASSWORD" --batch --skip-column-names \
    --execute="SELECT COUNT(*) FROM tenant_alpha.users WHERE id=3")" == 0 ]]

docker run "${common_args[@]}" --name "$ARCHIVE" \
    -e BACKUP_ROTATION_TEST_HOLD_SECONDS=20 "$IMAGE" binlogs >"$archive_log" 2>&1 &
archive_pid=$!
for _ in $(seq 1 200); do
    grep -q '^ROTATION_BOUNDARY=' "$archive_log" 2>/dev/null && break
    kill -0 "$archive_pid" 2>/dev/null || break
    sleep 0.05
done
boundary_target="$(grep '^ROTATION_BOUNDARY=' "$archive_log" | tail -n1 | cut -d= -f2)"
[[ "$boundary_target" =~ ^[0-9]{4}-[0-9]{2}-[0-9]{2}T ]]

# A new autocommit writer must wait at the global read lock. The transaction
# already modified two rows before FTWRL; after its gate opens, COMMIT must
# wait at the commit barrier until the rotation session unlocks.
docker exec "$SOURCE" mysql -uroot -p"$ROOT_PASSWORD" --batch --skip-column-names --unbuffered --execute="
    SELECT CONNECTION_ID();
    INSERT INTO tenant_alpha.users VALUES (4,'started-during-boundary');
    INSERT INTO tenant_alpha.orders VALUES (4,4);
    SELECT DATE_FORMAT(UTC_TIMESTAMP(), '%Y-%m-%dT%H:%i:%sZ');" >"$new_writer_log" 2>&1 &
new_writer_pid=$!
for _ in $(seq 1 100); do
    grep -qE '^[0-9]+$' "$new_writer_log" 2>/dev/null && break
    sleep 0.05
done
new_writer_connection_id="$(grep -E '^[0-9]+$' "$new_writer_log" | head -n1)"
[[ "$new_writer_connection_id" =~ ^[0-9]+$ ]]

docker exec "$SOURCE" mysql -uroot -p"$ROOT_PASSWORD" --execute="KILL ${gate_connection_id}"
wait "$gate_exec_pid" || true
for _ in $(seq 1 100); do
    barrier_waiters="$(docker exec "$SOURCE" mysql -uroot -p"$ROOT_PASSWORD" --batch --skip-column-names \
        --execute="SELECT COUNT(*) FROM information_schema.processlist
            WHERE (id=${transaction_connection_id}
                    AND state='Waiting for commit lock' AND info='COMMIT')
               OR (id=${new_writer_connection_id}
                    AND state='Waiting for global read lock'
                    AND info LIKE 'INSERT INTO tenant_alpha.users%')")"
    [[ "$barrier_waiters" == 2 ]] && break
    sleep 0.05
done
[[ "$barrier_waiters" == 2 ]]
kill -0 "$transaction_pid" 2>/dev/null
kill -0 "$new_writer_pid" 2>/dev/null
wait "$archive_pid"
wait "$transaction_pid"
wait "$new_writer_pid"
commit_target="$(grep -E '^[0-9]{4}-[0-9]{2}-[0-9]{2}T' "$transaction_log" | tail -n1)"
writer_committed_at="$(grep -E '^[0-9]{4}-[0-9]{2}-[0-9]{2}T' "$new_writer_log" | tail -n1)"
[[ "$commit_target" > "$boundary_target" ]]
[[ "$writer_committed_at" > "$boundary_target" ]]

docker run -d --name "$RECOVERY_BOUNDARY" --network "$NETWORK" --network-alias recovery-boundary \
    -e MYSQL_ROOT_PASSWORD="$ROOT_PASSWORD" mysql:8.4 >/dev/null
for _ in $(seq 1 45); do
    docker exec "$RECOVERY_BOUNDARY" mysql -uroot -p"$ROOT_PASSWORD" --execute='SELECT 1' >/dev/null 2>&1 && break
    sleep 1
done
docker exec "$RECOVERY_BOUNDARY" mysql -uroot -p"$ROOT_PASSWORD" --execute='SELECT 1' >/dev/null
docker run "${common_args[@]}" \
    -e MYSQL_HOST=recovery-boundary \
    -e RECOVERY_MYSQL_ROOT_PASSWORD_FILE=/secrets/recovery-root \
    -e RECOVERY_TARGET_UTC="$boundary_target" \
    "$IMAGE" restore-drill
[[ "$(docker exec "$RECOVERY_BOUNDARY" mysql -uroot -p"$ROOT_PASSWORD" --batch --skip-column-names \
    --execute="SELECT COUNT(*) FROM tenant_alpha.users WHERE id=3")" == 0 ]]
[[ "$(docker exec "$RECOVERY_BOUNDARY" mysql -uroot -p"$ROOT_PASSWORD" --batch --skip-column-names \
    --execute="SELECT COUNT(*) FROM tenant_alpha.users WHERE id=4")" == 0 ]]
[[ "$(docker exec "$RECOVERY_BOUNDARY" mysql -uroot -p"$ROOT_PASSWORD" --batch --skip-column-names \
    --execute="SELECT COUNT(*) FROM tenant_alpha.users WHERE id=2")" == 1 ]]

# The promoted orphan is newer than the valid base, but the restore selector
# must require completed central metadata and matching artifact bindings.
selected_boundary_snapshot="$(docker run "${common_args[@]}" --entrypoint jq "$IMAGE" \
    -r '.snapshot' /work/status/restore-drill-evidence.json)"
selected_boundary_full_run="$(docker exec "$SOURCE" mysql -uroot -p"$ROOT_PASSWORD" \
    --batch --skip-column-names --execute="
        SELECT backup_run_id FROM central.restore_drills
        WHERE state='complete' ORDER BY id DESC LIMIT 1")"
[[ "$selected_boundary_snapshot" == "$base_snapshot_id" ]]
[[ "$selected_boundary_full_run" == "$base_full_run_id" ]]
[[ "$selected_boundary_snapshot" != "$hard_crash_repository_snapshot" ]]

# Preserve the central crash evidence. Operational recovery only removes the
# orphan's selectable repository tag after the selector behavior is proven.
docker run "${common_args[@]}" \
    -e HARD_CRASH_RUN_ID="$hard_crash_run_id" \
    -e HARD_CRASH_SNAPSHOT="$hard_crash_repository_snapshot" \
    --entrypoint sh "$IMAGE" -lc '
        export RESTIC_PASSWORD="$(cat /secrets/restic)"
        restic tag --set type=full --set state=failed \
            --set "run=${HARD_CRASH_RUN_ID}" "$HARD_CRASH_SNAPSHOT" >/dev/null
    '
[[ "$(docker run "${common_args[@]}" -e HARD_CRASH_RUN_ID="$hard_crash_run_id" \
    --entrypoint sh "$IMAGE" -lc '
        export RESTIC_PASSWORD="$(cat /secrets/restic)"
        restic snapshots --tag "type=full,state=complete,run=${HARD_CRASH_RUN_ID}" --json | jq "length"
    ')" == 0 ]]
[[ "$(docker run "${common_args[@]}" -e HARD_CRASH_RUN_ID="$hard_crash_run_id" \
    --entrypoint sh "$IMAGE" -lc '
        export RESTIC_PASSWORD="$(cat /secrets/restic)"
        restic snapshots --tag "type=full,state=failed,run=${HARD_CRASH_RUN_ID}" --json | jq "length"
    ')" == 1 ]]
[[ "$(docker exec "$SOURCE" mysql -uroot -p"$ROOT_PASSWORD" --batch --skip-column-names \
    --execute="SELECT COUNT(*) FROM central.backup_runs
        WHERE id='${hard_crash_run_id}' AND state='running' AND finished_at IS NULL")" == 1 ]]
docker rm -f "$RECOVERY_BOUNDARY" >/dev/null

# A later quiescent archive closes the log containing the blocked transaction.
docker run "${common_args[@]}" "$IMAGE" binlogs

if docker run "${common_args[@]}" \
    -e MYSQL_HOST=unused-recovery \
    -e RECOVERY_MYSQL_ROOT_PASSWORD_FILE=/secrets/recovery-root \
    -e RECOVERY_TARGET_UTC=2000-01-01T00:00:00Z \
    "$IMAGE" restore-drill; then
    echo 'Target predating the completed full snapshot unexpectedly passed.' >&2
    exit 1
fi
if docker run "${common_args[@]}" \
    -e MYSQL_HOST=unused-recovery \
    -e RECOVERY_MYSQL_ROOT_PASSWORD_FILE=/secrets/recovery-root \
    -e RECOVERY_TARGET_UTC=2100-01-01T00:00:00Z \
    "$IMAGE" restore-drill; then
    echo 'Target beyond archived-binlog coverage unexpectedly passed.' >&2
    exit 1
fi

docker run -d --name "$RECOVERY" --network "$NETWORK" --network-alias recovery \
    -e MYSQL_ROOT_PASSWORD="$ROOT_PASSWORD" mysql:8.4 >/dev/null
for _ in $(seq 1 45); do
    docker exec "$RECOVERY" mysql -uroot -p"$ROOT_PASSWORD" --execute='SELECT 1' >/dev/null 2>&1 && break
    sleep 1
done
docker exec "$RECOVERY" mysql -uroot -p"$ROOT_PASSWORD" --execute='SELECT 1' >/dev/null

docker run "${common_args[@]}" \
    -e MYSQL_HOST=recovery \
    -e RECOVERY_MYSQL_ROOT_PASSWORD_FILE=/secrets/recovery-root \
    "$IMAGE" restore-drill

completed_full_id="$(docker run "${common_args[@]}" --entrypoint sh "$IMAGE" -lc '
    export RESTIC_PASSWORD="$(cat /secrets/restic)"
    restic snapshots --tag type=full,state=complete --json | jq -r "sort_by(.time) | last.id"
')"
bound_full_id="$(docker exec "$SOURCE" mysql -uroot -p"$ROOT_PASSWORD" --batch --skip-column-names \
    --execute="SELECT a.repository_snapshot_id
        FROM central.backup_artifacts a
        JOIN central.backup_runs r ON r.id=a.backup_run_id
        WHERE a.kind='database_snapshot' AND r.kind='full'
          AND r.state='complete' AND r.finished_at IS NOT NULL
        ORDER BY a.id DESC LIMIT 1")"
[[ "$completed_full_id" == "$bound_full_id" ]]
[[ "$(docker run "${common_args[@]}" --entrypoint sh "$IMAGE" -lc '
    export RESTIC_PASSWORD="$(cat /secrets/restic)"
    restic snapshots --tag type=full,state=pending --json | jq "length"
')" -ge 1 ]]
derived_target="$(docker run "${common_args[@]}" --entrypoint jq "$IMAGE" -r '.target_utc' /work/status/restore-drill-evidence.json)"
coverage_target="$(docker run "${common_args[@]}" --entrypoint sh "$IMAGE" -lc \
    'find /work/binlogs -name manifest.json -print0 | xargs -0 -n1 jq -r .coverage_through_utc | sort | tail -n1')"
[[ "$derived_target" == "$coverage_target" ]]

[[ "$(docker exec "$RECOVERY" mysql -uroot -p"$ROOT_PASSWORD" --batch --skip-column-names \
    --execute='SELECT COUNT(*) FROM tenant_alpha.users WHERE id=2')" == 1 ]]
[[ "$(docker exec "$RECOVERY" mysql -uroot -p"$ROOT_PASSWORD" --batch --skip-column-names \
    --execute="SELECT COUNT(*) FROM tenant_alpha.users WHERE id=3 AND name='committed-after-boundary'")" == 1 ]]
[[ "$(docker exec "$RECOVERY" mysql -uroot -p"$ROOT_PASSWORD" --batch --skip-column-names \
    --execute="SELECT COUNT(*) FROM tenant_alpha.users WHERE id=4 AND name='started-during-boundary'")" == 1 ]]
[[ "$(docker exec "$RECOVERY" mysql -uroot -p"$ROOT_PASSWORD" --batch --skip-column-names \
    --execute="SELECT COUNT(*) FROM tenant_beta.users WHERE name='created-after-full'")" == 1 ]]
[[ "$(docker exec "$RECOVERY" mysql -uroot -p"$ROOT_PASSWORD" --batch --skip-column-names \
    --execute="SELECT GROUP_CONCAT(schema_name ORDER BY schema_name) FROM information_schema.schemata WHERE schema_name LIKE 'tenant\\_%'")" \
    == 'tenant_alpha,tenant_beta' ]]
[[ "$(docker exec "$SOURCE" mysql -uroot -p"$ROOT_PASSWORD" --batch --skip-column-names \
    --execute="SELECT COUNT(*) FROM central.backup_artifacts")" -ge 4 ]]
[[ "$(docker exec "$SOURCE" mysql -uroot -p"$ROOT_PASSWORD" --batch --skip-column-names \
    --execute="SELECT COUNT(*) FROM central.restore_drills WHERE state='complete'")" == 2 ]]
[[ "$(docker exec "$SOURCE" mysql -uroot -p"$ROOT_PASSWORD" --batch --skip-column-names \
    --execute="SELECT COUNT(*) FROM central.restore_drills WHERE state='failed'")" -ge 2 ]]

docker run -d --name "$RECOVERY_SINGLE" --network "$NETWORK" --network-alias recovery-single \
    -e MYSQL_ROOT_PASSWORD="$ROOT_PASSWORD" mysql:8.4 >/dev/null
for _ in $(seq 1 45); do
    docker exec "$RECOVERY_SINGLE" mysql -uroot -p"$ROOT_PASSWORD" --execute='SELECT 1' >/dev/null 2>&1 && break
    sleep 1
done
docker exec "$RECOVERY_SINGLE" mysql -uroot -p"$ROOT_PASSWORD" --execute='SELECT 1' >/dev/null
docker run "${common_args[@]}" \
    -e MYSQL_HOST=recovery-single \
    -e RECOVERY_MYSQL_ROOT_PASSWORD_FILE=/secrets/recovery-root \
    -e RECOVERY_TENANT_ID=alpha \
    "$IMAGE" restore-tenant-drill
[[ "$(docker exec "$RECOVERY_SINGLE" mysql -uroot -p"$ROOT_PASSWORD" --batch --skip-column-names \
    --execute="SELECT GROUP_CONCAT(schema_name ORDER BY schema_name) FROM information_schema.schemata WHERE schema_name LIKE 'tenant\\_%'")" \
    == 'tenant_alpha' ]]
[[ "$(docker exec "$RECOVERY_SINGLE" mysql -uroot -p"$ROOT_PASSWORD" --batch --skip-column-names \
    --execute="SELECT COUNT(*) FROM information_schema.schemata WHERE schema_name IN ('central','tenant_beta')")" == 0 ]]
[[ "$(docker exec "$RECOVERY_SINGLE" mysql -uroot -p"$ROOT_PASSWORD" --batch --skip-column-names \
    --execute='SELECT COUNT(*) FROM tenant_alpha.users')" == 1 ]]

docker exec "$SOURCE" mysql -uroot -p"$ROOT_PASSWORD" \
    --execute="GRANT INSERT ON central.* TO 'backup_reader'@'%'"
if docker run "${common_args[@]}" "$IMAGE" full; then
    echo 'Over-privileged backup reader unexpectedly passed its startup audit.' >&2
    exit 1
fi
docker exec "$SOURCE" mysql -uroot -p"$ROOT_PASSWORD" \
    --execute="REVOKE INSERT ON central.* FROM 'backup_reader'@'%'"
[[ "$(docker exec "$SOURCE" mysql -uroot -p"$ROOT_PASSWORD" --batch --skip-column-names \
    --execute="SELECT COUNT(*) FROM central.backup_runs WHERE kind='full' AND state='failed'")" -ge 1 ]]

echo 'Real full-backup + archived-binlog PITR drill passed.'
