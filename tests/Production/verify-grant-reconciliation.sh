#!/bin/sh
set -eu

repository="$(CDPATH= cd -- "$(dirname -- "$0")/../.." && pwd)"
project="saas-grant-reconciliation-test-$$"
secrets_dir="$(mktemp -d)"
storage_dir="$secrets_dir/storage"
compose="docker compose --project-name $project --project-directory $repository -f $repository/compose.production.yaml -f $repository/docker/production/compose.grant-reconciliation.test.yaml"
network_prefix="${SAAS_BACKEND_NETWORK_PREFIX:-10.248.0}"

cleanup() {
    status=$?
    $compose down --volumes --remove-orphans >/dev/null 2>&1 || true
    if [ -d "$storage_dir" ]; then
        docker run --rm --volume "$storage_dir:/storage" alpine:3.22 \
            chown -R "$(id -u):$(id -g)" /storage >/dev/null 2>&1 || true
    fi
    rm -rf "$secrets_dir"
    leftovers="$(docker ps --all --filter "label=com.docker.compose.project=$project" --format '{{.Names}}')$(docker network ls --filter "label=com.docker.compose.project=$project" --format '{{.Name}}')$(docker volume ls --filter "label=com.docker.compose.project=$project" --format '{{.Name}}')"
    if [ -n "$leftovers" ]; then
        echo "Disposable Compose resources remain: $leftovers" >&2
        [ "$status" -eq 0 ] && status=1
    fi
    exit "$status"
}
trap cleanup EXIT HUP INT TERM

make_secret() {
    name="$1"
    openssl rand -base64 48 | tr -d '\n' >"$secrets_dir/$name"
}

make_app_key() {
    printf 'base64:' >"$secrets_dir/app_key"
    openssl rand -base64 32 | tr -d '\n' >>"$secrets_dir/app_key"
}

for name in \
    cutover_evidence_key mysql_root_password redis_password central_web_password \
    central_provisioning_password central_cutover_password \
    legacy_copy_reader_password central_deployer_password \
    grant_reconciler_password tenant_provisioner_password \
    tenant_session_reaper_password tenant_migrator_password \
    tenant_lifecycle_lock_password backup_reader_password
do
    make_secret "$name"
done
make_app_key

export SAAS_BACKEND_NETWORK_PREFIX="$network_prefix"
export APP_DOMAIN=grant-reconciliation.test
export APP_KEY_SECRET_FILE="$secrets_dir/app_key"
export MYSQL_ROOT_PASSWORD_SECRET_FILE="$secrets_dir/mysql_root_password"
export REDIS_PASSWORD_SECRET_FILE="$secrets_dir/redis_password"
export CENTRAL_WEB_PASSWORD_SECRET_FILE="$secrets_dir/central_web_password"
export CENTRAL_PROVISIONING_PASSWORD_SECRET_FILE="$secrets_dir/central_provisioning_password"
export CENTRAL_CUTOVER_PASSWORD_SECRET_FILE="$secrets_dir/central_cutover_password"
export LEGACY_COPY_READER_PASSWORD_SECRET_FILE="$secrets_dir/legacy_copy_reader_password"
export CENTRAL_DEPLOYER_PASSWORD_SECRET_FILE="$secrets_dir/central_deployer_password"
export GRANT_RECONCILER_PASSWORD_SECRET_FILE="$secrets_dir/grant_reconciler_password"
export TENANT_PROVISIONER_PASSWORD_SECRET_FILE="$secrets_dir/tenant_provisioner_password"
export TENANT_SESSION_REAPER_PASSWORD_SECRET_FILE="$secrets_dir/tenant_session_reaper_password"
export TENANT_MIGRATOR_PASSWORD_SECRET_FILE="$secrets_dir/tenant_migrator_password"
export TENANT_LIFECYCLE_LOCK_PASSWORD_SECRET_FILE="$secrets_dir/tenant_lifecycle_lock_password"
export BACKUP_READER_PASSWORD_SECRET_FILE="$secrets_dir/backup_reader_password"
mkdir -p "$storage_dir/app/public" "$storage_dir/logs"
docker run --rm --volume "$storage_dir:/storage" alpine:3.22 \
    sh -ec 'chown -R 33:2200 /storage/app /storage/logs && chmod 0755 /storage && chmod 0770 /storage/app /storage/app/public /storage/logs'
export SAAS_STORAGE_PATH="$storage_dir"

cat >"$secrets_dir/runtime.env" <<'ENV'
APP_ENV=production
APP_DEBUG=false
APP_URL=https://grant-reconciliation.test
CENTRAL_DB_DRIVER=mysql
CENTRAL_DB_HOST=mysql
CENTRAL_DB_PORT=3306
CENTRAL_DB_DATABASE=central
CENTRAL_DB_USERNAME=central_web
TENANCY_CENTRAL_CONNECTION=central
TENANCY_TEMPLATE_CONNECTION=tenant_template
TENANCY_DATABASE_PREFIX=tenant_
REDIS_CLIENT=phpredis
REDIS_HOST=redis
REDIS_PORT=6379
CACHE_STORE=redis
SESSION_DRIVER=redis
QUEUE_CONNECTION=redis
ENV
printf 'TENANT_CUTOVER_EVIDENCE_CURRENT_KEY_ID=test-key\nTENANT_CUTOVER_EVIDENCE_CURRENT_KEY=%s\n' \
    "$(cat "$secrets_dir/cutover_evidence_key")" >>"$secrets_dir/runtime.env"
cat >"$secrets_dir/central-migration.env" <<'ENV'
CENTRAL_DB_USERNAME=central_deployer
ENV
export RUNTIME_ENV_FILE="$secrets_dir/runtime.env"
export CENTRAL_MIGRATION_ENV_FILE="$secrets_dir/central-migration.env"

$compose up --detach mysql redis

deadline=$(( $(date +%s) + 60 ))
while [ "$(date +%s)" -lt "$deadline" ]; do
    mysql_state="$($compose ps --format json mysql | sed -n 's/.*"Health":"\([^"]*\)".*/\1/p')"
    redis_state="$($compose ps --format json redis | sed -n 's/.*"Health":"\([^"]*\)".*/\1/p')"
    [ "$mysql_state" = healthy ] && [ "$redis_state" = healthy ] && break
    sleep 2
done

[ "${mysql_state:-}" = healthy ] || { echo "MySQL did not become healthy within 60 seconds." >&2; exit 1; }
[ "${redis_state:-}" = healthy ] || { echo "Redis did not become healthy within 60 seconds." >&2; exit 1; }

root_password="$(cat "$secrets_dir/mysql_root_password")"
expected_host="$network_prefix.0/255.255.255.0"
$compose exec --no-TTY mysql mysql --protocol=socket -uroot "-p$root_password" --batch --skip-column-names \
    --execute="SELECT User, Host, plugin, account_locked, LENGTH(authentication_string) FROM mysql.user WHERE User = 'grant_reconciler';" \
    | grep -F "grant_reconciler	$expected_host	caching_sha2_password	N	" >/dev/null

source_identity="$($compose run --rm --no-deps mysql-auth-probe | tail -n 1)"
case "$source_identity" in
    "grant_reconciler@$network_prefix".*) ;;
    *) echo "Grant reconciler TCP source did not use configured backend subnet: $source_identity" >&2; exit 1 ;;
esac

if reconciliation_error="$($compose run --rm mysql-grant-reconciler 2>&1)"; then
    echo "Grant reconciliation unexpectedly succeeded before central migrations." >&2
    exit 1
fi
printf '%s\n' "$reconciliation_error" | grep -F "Central migrations must complete before grant reconciliation; missing tables:" >/dev/null

$compose --profile central-migration run --rm central-migrator

$compose run --rm mysql-grant-reconciler

$compose up --detach php
deadline=$(( $(date +%s) + 60 ))
while [ "$(date +%s)" -lt "$deadline" ]; do
    php_state="$($compose ps --format json php | sed -n 's/.*"Health":"\([^"]*\)".*/\1/p')"
    [ "$php_state" = healthy ] && break
    sleep 2
done
[ "${php_state:-}" = healthy ] || { echo "PHP-FPM did not become healthy within 60 seconds." >&2; exit 1; }
$compose exec --no-TTY php sh -ec 'test "$(id -u)" = 33; printf storage-ok > storage/app/runtime-write-probe; test -r storage/app/runtime-write-probe'
$compose exec --no-TTY php sh -ec 'test "$(cat storage/app/runtime-write-probe)" = storage-ok'

redis_user="$($compose exec --no-TTY redis id -un)"
redis_uid="$($compose exec --no-TTY redis id -u)"
[ "$redis_user" = redis ] && [ "$redis_uid" -ne 0 ] \
    || { echo "Redis did not run as its dedicated non-root user: $redis_user/$redis_uid" >&2; exit 1; }

$compose exec --no-TTY mysql mysql --protocol=socket -uroot "-p$root_password" --batch --skip-column-names \
    --execute="SHOW GRANTS FOR 'grant_reconciler'@'$expected_host';" \
    >/dev/null

echo "Grant reconciler TCP source: $source_identity."
echo "Fresh MySQL/Redis bootstrap, TCP grant reconciliation, and grant audit passed."
