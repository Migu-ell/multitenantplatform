#!/bin/bash
set -Eeuo pipefail

readonly TEST_ID="saas-independent-$RANDOM-$$"
readonly TEST_ROOT="$(mktemp -d "/tmp/${TEST_ID}.XXXXXX")"
readonly NETWORK="$TEST_ID"
readonly SOURCE="${TEST_ID}-source"
readonly ARCHIVE="${TEST_ID}-archive"
readonly HARD_CRASH="${TEST_ID}-hard-crash"
readonly RECOVERY_BOUNDARY="${TEST_ID}-recovery-boundary"
readonly RECOVERY="${TEST_ID}-recovery"
readonly RECOVERY_SINGLE="${TEST_ID}-recovery-single"
readonly IMAGE="${BACKUP_TEST_IMAGE:-saas-capstone-backup:r1-test}"
readonly ROOT_PASSWORD='pitr-test-root-password'

cleanup() {
    local status=$?
    trap - EXIT
    docker rm -f -v "$SOURCE" "$ARCHIVE" "$HARD_CRASH" "$RECOVERY_BOUNDARY" "$RECOVERY" "$RECOVERY_SINGLE" >/dev/null 2>&1 || true
    docker network rm "$NETWORK" "$TEST_ID-runner"_recovery "$TEST_ID-runner"_outbound >/dev/null 2>&1 || true
    if (( status != 0 )) && [[ "${PITR_KEEP_FAILED:-0}" == 1 ]]; then
        echo "Preserved failed PITR fixture: $TEST_ROOT" >&2
        exit "$status"
    fi
    if [[ "$TEST_ROOT" == /tmp/saas-independent-* && -d "$TEST_ROOT" ]]; then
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
CREATE TABLE tenant_alpha.products (id BIGINT PRIMARY KEY, stock INT);
CREATE TABLE tenant_alpha.sales (id BIGINT PRIMARY KEY, total INT);
INSERT INTO tenant_alpha.products VALUES (1,10);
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

common_args=(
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


# The failed promoted object has no completion proof and cannot be selected.
if docker run "${common_args[@]}" -e BACKUP_TEST_FAILPOINT=after_snapshot_promotion "$IMAGE" full; then exit 1; fi
docker run "${common_args[@]}" "$IMAGE" full
docker exec "$SOURCE" mysql -uroot -p"$ROOT_PASSWORD" --execute="
    INSERT INTO tenant_alpha.users VALUES (2,'after-full');
    INSERT INTO tenant_alpha.orders VALUES (2,2);
    INSERT INTO tenant_alpha.sales VALUES (1,12500);
    UPDATE tenant_alpha.products SET stock=7 WHERE id=1;"
sleep 2
if docker run "${common_args[@]}" -e BACKUP_TEST_FAILPOINT=before_completion_upload "$IMAGE" binlogs; then
    echo 'Failed completion upload unexpectedly committed.' >&2; exit 1
fi
[[ ! -e "$TEST_ROOT/work/status/binlog-state.json" ]]
sleep 2
docker run "${common_args[@]}" "$IMAGE" binlogs
# Loss of source and all local staging/metadata credentials. Each recovery run
# receives an empty, independently mounted work directory and no source network.
docker rm -f -v "$SOURCE" >/dev/null
rm "$TEST_ROOT/secrets/metadata"
recovery_args=(--rm --network "$NETWORK" -v "$TEST_ROOT/repository:/repository"
    -v "$TEST_ROOT/secrets:/secrets:ro" -e MYSQL_METADATA_HOST=source-is-gone
    -e BACKUP_METADATA_PASSWORD_FILE=/missing-source-secret
    -e RECOVERY_MYSQL_ROOT_PASSWORD_FILE=/secrets/recovery-root
    -e RESTIC_PASSWORD_FILE=/secrets/restic -e AWS_ACCESS_KEY_ID_FILE=/secrets/aws-id
    -e AWS_SECRET_ACCESS_KEY_FILE=/secrets/aws-key -e RESTIC_REPOSITORY=/repository)
start_target() {
    docker run -d --name "$1" --network "$NETWORK" --network-alias "$2" \
        -e MYSQL_ROOT_PASSWORD="$ROOT_PASSWORD" mysql:8.4 >/dev/null
}
start_target "$RECOVERY" recovery
mkdir "$TEST_ROOT/fresh-full"
docker run "${recovery_args[@]}" -v "$TEST_ROOT/fresh-full:/work" -e MYSQL_HOST=recovery "$IMAGE" restore-drill
[[ "$(docker exec "$RECOVERY" mysql -uroot -p"$ROOT_PASSWORD" --batch --skip-column-names \
    --execute='SELECT stock FROM tenant_alpha.products WHERE id=1')" == 7 ]]
[[ "$(docker exec "$RECOVERY" mysql -uroot -p"$ROOT_PASSWORD" --batch --skip-column-names \
    --execute='SELECT total FROM tenant_alpha.sales WHERE id=1')" == 12500 ]]
[[ "$(docker exec "$RECOVERY" mysql -uroot -p"$ROOT_PASSWORD" --batch --skip-column-names \
    --execute="SELECT CONCAT(tenant_id,':',database_name) FROM tenant_alpha.tenant_database_metadata")" == alpha:tenant_alpha ]]
[[ "$(docker run "${recovery_args[@]}" -v "$TEST_ROOT/fresh-full:/work" --entrypoint jq "$IMAGE" -r .state /work/status/restore-drill-evidence.json)" == complete ]]
start_target "$RECOVERY_SINGLE" recovery-single
mkdir "$TEST_ROOT/fresh-single"
docker run "${recovery_args[@]}" -v "$TEST_ROOT/fresh-single:/work" -e MYSQL_HOST=recovery-single \
    -e RECOVERY_TENANT_ID=alpha "$IMAGE" restore-tenant-drill
[[ "$(docker exec "$RECOVERY_SINGLE" mysql -uroot -p"$ROOT_PASSWORD" --batch --skip-column-names \
    --execute='SELECT stock FROM tenant_alpha.products WHERE id=1')" == 10 ]]
[[ "$(docker exec "$RECOVERY_SINGLE" mysql -uroot -p"$ROOT_PASSWORD" --batch --skip-column-names \
    --execute="SELECT COUNT(*) FROM information_schema.schemata WHERE schema_name='central'")" == 0 ]]
# Local repo ownership must match the cap-dropped root backup process; production
# uses offsite S3 and does not require a local repository bind.
docker run "${recovery_args[@]}" --entrypoint chown "$IMAGE" -R 0:0 /repository
# Exercise the actual standalone Compose runner with no application/source env.
cat >"$TEST_ROOT/recovery.env" <<EOF
RESTIC_REPOSITORY=/repository
EOF
cat >"$TEST_ROOT/repository-override.yaml" <<EOF
services:
  recovery-drill:
    volumes:
      - $TEST_ROOT/repository:/repository
  recovery-tenant-drill:
    volumes:
      - $TEST_ROOT/repository:/repository
EOF
COMPOSE_PROJECT_NAME="$TEST_ID-runner" BACKUP_IMAGE="$IMAGE" BACKUP_ENV_FILE="$TEST_ROOT/recovery.env" \
RECOVERY_COMPOSE_FILE="compose.recovery.yaml:$TEST_ROOT/repository-override.yaml" \
RECOVERY_MYSQL_VOLUME_NAME="saas_recovery_${RANDOM}_mysql" \
RECOVERY_DRILL_WORK_VOLUME_NAME="saas_recovery_${RANDOM}_work" \
RECOVERY_EVIDENCE_PATH="$TEST_ROOT/runner-evidence" \
RECOVERY_MYSQL_ROOT_PASSWORD_SECRET_FILE="$TEST_ROOT/secrets/recovery-root" \
RESTIC_PASSWORD_SECRET_FILE="$TEST_ROOT/secrets/restic" \
SPACES_ACCESS_KEY_ID_SECRET_FILE="$TEST_ROOT/secrets/aws-id" \
SPACES_SECRET_ACCESS_KEY_SECRET_FILE="$TEST_ROOT/secrets/aws-key" \
bash docker/production/backup/run-recovery-drill.sh
[[ -s "$TEST_ROOT/runner-evidence/restore-drill-evidence.json" && \
    -s "$TEST_ROOT/runner-evidence/restore-tenant-drill-evidence.json" ]]
docker network rm "$TEST_ID-runner"_recovery "$TEST_ID-runner"_outbound >/dev/null

# Missing completion proof: full snapshot tags alone are insufficient.
docker run "${recovery_args[@]}" --entrypoint sh "$IMAGE" -lc '
    export RESTIC_PASSWORD="$(cat /secrets/restic)"
    restic snapshots --tag type=completion,state=complete --json > /tmp/proofs.json
    jq -r ".[].id" /tmp/proofs.json | while read id; do restic forget "$id" >/dev/null; done
'
mkdir "$TEST_ROOT/missing-proof"
if docker run "${recovery_args[@]}" -v "$TEST_ROOT/missing-proof:/work" -e MYSQL_HOST=nonexistent-target "$IMAGE" restore-drill; then
    echo 'Missing completion proof unexpectedly accepted.' >&2; exit 1
fi
# Authenticated but incomplete/corrupt artifact inventory must also fail closed.
# Use disposable repository copies; no production objects or source writes.
docker run "${recovery_args[@]}" -v "$TEST_ROOT/fresh-full:/fixture" --entrypoint bash "$IMAGE" -lc '
    export RESTIC_PASSWORD="$(cat /secrets/restic)"
    proof=$(find /fixture -path "*/completed-proofs/full-*.json" -print -quit)
    mkdir -p /work/completions/corrupt
    jq ".files |= map(if .path==\"snapshot.sql.zst\" then .sha256=(\"0\"*64) else . end)" "$proof" > /work/completions/corrupt/completion.json
    restic backup --tag type=completion --tag state=complete /work/completions/corrupt/completion.json >/dev/null
    binproof=$(find /fixture -path "*/completed-proofs/binlog-*.json" -print -quit)
    cp "$binproof" /work/completions/corrupt/completion.json
    restic backup --tag type=completion --tag state=complete /work/completions/corrupt/completion.json >/dev/null
'
mkdir "$TEST_ROOT/corrupt-proof"
if docker run "${recovery_args[@]}" -v "$TEST_ROOT/corrupt-proof:/work" -e MYSQL_HOST=nonexistent-target "$IMAGE" restore-drill; then
    echo 'Corrupt artifact digest unexpectedly accepted.' >&2; exit 1
fi
# Replace the corrupt proof with a valid bound proof that requires an absent
# file. Authentication alone cannot make missing artifacts recoverable.
docker run "${recovery_args[@]}" -v "$TEST_ROOT/fresh-full:/fixture" --entrypoint bash "$IMAGE" -lc '
    export RESTIC_PASSWORD="$(cat /secrets/restic)"
    restic snapshots --tag type=completion,state=complete --json | jq -r ".[].id" |
        while read id; do restic forget "$id" >/dev/null; done
    mkdir -p /work/completions/missing
    proof=$(find /fixture -path "*/completed-proofs/full-*.json" -print -quit)
    jq ".files += [{path:\"missing.sql.zst\",size:1,sha256:(\"0\"*64)}]" "$proof" > /work/completions/missing/completion.json
    restic backup --tag type=completion --tag state=complete /work/completions/missing/completion.json >/dev/null
    binproof=$(find /fixture -path "*/completed-proofs/binlog-*.json" -print -quit)
    cp "$binproof" /work/completions/missing/completion.json
    restic backup --tag type=completion --tag state=complete /work/completions/missing/completion.json >/dev/null
'
mkdir "$TEST_ROOT/missing-artifact"
if docker run "${recovery_args[@]}" -v "$TEST_ROOT/missing-artifact:/work" -e MYSQL_HOST=nonexistent-target "$IMAGE" restore-drill; then
    echo 'Missing bound artifact unexpectedly accepted.' >&2; exit 1
fi
echo 'Source-independent full PITR, tenant base restore and standalone runner passed; missing proof/artifact and corrupt artifact refused.'
