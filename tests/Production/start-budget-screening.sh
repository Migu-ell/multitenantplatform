#!/usr/bin/env bash
set -Eeuo pipefail

# Starts only a new, disposable saas-budget-* project. The private state path
# printed at the end is needed by the matching observer and cleanup scripts.
repo="$(cd "$(dirname "$0")/../.." && pwd)"
python3 - <<'PY'
import ipaddress, json, socket, subprocess
ids = subprocess.check_output(['docker','network','ls','-q'], text=True).split()
networks = json.loads(subprocess.check_output(['docker','network','inspect',*ids], text=True)) if ids else []
reserved = [ipaddress.ip_network(x) for x in ['10.249.53.0/24','10.249.54.0/24','172.31.80.0/24']]
for n in networks:
    for item in n.get('IPAM',{}).get('Config',[]) or []:
        subnet = item.get('Subnet')
        if subnet and any(ipaddress.ip_network(subnet).overlaps(r) for r in reserved):
            raise SystemExit('Refused: budget subnet overlaps an existing Docker network.')
with socket.socket() as probe:
    probe.bind(('127.0.0.1',18443))
PY
state="$(mktemp -d /tmp/saas-budget-screen.XXXXXXXX)"
project="saas-budget-$(basename "$state" | cut -d. -f2 | tr '[:upper:]' '[:lower:]')"
case "$state:$project" in
  /tmp/saas-budget-screen.*:saas-budget-*) ;;
  *) echo 'Unsafe budget state name.' >&2; exit 1 ;;
esac
umask 077
mkdir -p "$state/secrets" "$state/storage/app/public" "$state/storage/logs" \
    "$state/mysql" "$state/redis" "$state/backup/repository"
printf '%s\n' "$project" >"$state/project"
printf '%s\n' "$repo" >"$state/repository"
printf '%s\n' 'budget-screening-v1' >"$state/owner-marker"

failed() {
  code=$?
  trap - EXIT
  if (( code != 0 )); then
    echo "Budget startup failed; state retained at $state for inspection. Run stop-budget-screening.sh with that exact path when done." >&2
  fi
  exit "$code"
}
trap failed EXIT

for name in mysql_root_password redis_password central_web_password \
    central_provisioning_password central_cutover_password legacy_copy_reader_password \
    central_deployer_password grant_reconciler_password tenant_provisioner_password \
    tenant_session_reaper_password tenant_migrator_password tenant_lifecycle_lock_password \
    backup_reader_password binlog_archiver_password backup_metadata_password \
    restic_password spaces_access_key_id spaces_secret_access_key \
    recovery_mysql_root_password ml_forecasting_key; do
  openssl rand -hex 32 >"$state/secrets/$name"
done
printf 'base64:' >"$state/secrets/app_key"
openssl rand -base64 32 | tr -d '\n' >>"$state/secrets/app_key"
openssl req -x509 -newkey rsa:2048 -nodes -days 2 \
    -subj '/CN=budget.invalid' -keyout "$state/secrets/cloudflare_origin.key" \
    -out "$state/secrets/cloudflare_origin.crt" >/dev/null 2>&1
# Keep an operator-readable public CA for HTTPS probes; private keys stay restricted.
cp "$state/secrets/cloudflare_origin.crt" "$state/ca.pem"
docker run --rm --volume "$state:/state" alpine:3.22 sh -ec '
  chown -R 0:2100 /state/secrets && chmod 0750 /state/secrets && chmod 0440 /state/secrets/*
  # MySQL gosu drops supplementary groups; own shared file secrets by mysql.
  chown 999:2100 /state/secrets/*
  chown -R 33:2200 /state/storage && chmod 0755 /state/storage
  chmod 0770 /state/storage/app /state/storage/app/public /state/storage/logs
  chown -R 999:1000 /state/redis
' >/dev/null

cat >"$state/runtime.env" <<'ENV'
APP_NAME="Budget Synthetic Rehearsal"
APP_ENV=production
APP_DEBUG=false
APP_URL=https://budget.invalid
APP_CANONICAL_HOST=budget.invalid
CENTRAL_DOMAIN=budget.invalid
TENANCY_CENTRAL_DOMAINS=budget.invalid
TRUSTED_HOSTS=budget.invalid,.budget.invalid
TRUSTED_PROXIES=172.31.80.2
TRUSTED_PROXY_HEADERS=26
LOG_CHANNEL=stderr
LOG_LEVEL=warning
CENTRAL_DB_DRIVER=mysql
CENTRAL_DB_HOST=mysql
CENTRAL_DB_PORT=3306
CENTRAL_DB_DATABASE=central
CENTRAL_DB_USERNAME=central_web
DB_CONNECT_TIMEOUT=3
TENANCY_CENTRAL_CONNECTION=central
TENANCY_TEMPLATE_CONNECTION=tenant_template
TENANCY_DATABASE_PREFIX=tenant_
TENANT_RUNTIME_DB_DRIVER=mysql
TENANT_RUNTIME_DB_HOST=mysql
TENANT_RUNTIME_DB_PORT=3306
TENANT_RUNTIME_ACCOUNT_HOST=10.249.53.0/255.255.255.0
TENANT_RUNTIME_ACCOUNT_MIN_PREFIX_LENGTH=24
TENANT_RUNTIME_ACCOUNT_REQUIRE_SSL=false
REDIS_CLIENT=phpredis
REDIS_HOST=redis
REDIS_PORT=6379
REDIS_DB=0
REDIS_CACHE_DB=1
REDIS_QUEUE_CONNECTION=default
REDIS_QUEUE=default
REDIS_QUEUE_RETRY_AFTER=960
REDIS_CONNECT_TIMEOUT=2
REDIS_READ_TIMEOUT=2
CACHE_STORE=redis
SESSION_DRIVER=redis
QUEUE_CONNECTION=redis
SESSION_SECURE_COOKIE=true
SESSION_HTTP_ONLY=true
SESSION_SAME_SITE=lax
ENV
printf 'TENANT_CUTOVER_EVIDENCE_CURRENT_KEY_ID=budget-test\nTENANT_CUTOVER_EVIDENCE_CURRENT_KEY=%s\n' \
    "$(openssl rand -hex 32)" >>"$state/runtime.env"
cp "$repo/docker/production/provisioning.env.example" "$state/provisioning.env"
cp "$repo/docker/production/central-migration.env.example" "$state/central-migration.env"
cp "$repo/docker/production/tenant-migration.env.example" "$state/tenant-migration.env"
cp "$repo/docker/production/tenant-lifecycle-lock.env.example" "$state/tenant-lifecycle-lock.env"
cat >"$state/backup.env" <<'ENV'
MYSQL_HOST=mysql
MYSQL_METADATA_HOST=mysql
MYSQL_PORT=3306
MYSQL_BACKUP_READER_USERNAME=backup_reader
MYSQL_BINLOG_ARCHIVER_USERNAME=binlog_archiver
MYSQL_BACKUP_METADATA_USERNAME=backup_metadata_writer
MYSQL_LIFECYCLE_LOCK_USERNAME=lifecycle_lock
BACKUP_WORK_ROOT=/work
BACKUP_MIN_FREE_KB=1024
BACKUP_GLOBAL_LOCK_TIMEOUT=15
RESTIC_REPOSITORY=/work/repository
ENV

{
  printf 'COMPOSE_PROJECT_NAME=%s\n' "$project"
  printf 'APP_DOMAIN=budget.invalid\n'
  printf 'APP_IMAGE=%s\n' "${BUDGET_APP_IMAGE:-saas-capstone-app:r1-r3-20261005}"
  printf 'NGINX_IMAGE=saas-capstone-nginx:r1-r3-20261005\n'
  printf 'BACKUP_IMAGE=saas-capstone-backup:r1-r3-20261005\n'
  printf 'ML_IMAGE=capstone-forecast:r1-r3-20261005\n'
  printf 'SAAS_BACKEND_NETWORK_PREFIX=10.249.53\n'
  printf 'SAAS_BUDGET_EDGE_PREFIX=172.31.80\n'
  printf 'SAAS_BUDGET_PORT=18443\n'
  printf 'SAAS_SECRET_GID=2100\nSAAS_STORAGE_GID=2200\n'
  for name in RUNTIME PROVISIONING CENTRAL_MIGRATION TENANT_MIGRATION TENANT_LIFECYCLE_LOCK BACKUP; do
    lower="$(printf '%s' "$name" | tr '[:upper:]' '[:lower:]' | tr _ -)"
    printf '%s_ENV_FILE=%s/%s.env\n' "$name" "$state" "$lower"
  done
  printf 'SAAS_STORAGE_PATH=%s/storage\n' "$state"
  printf 'SAAS_MYSQL_PATH=%s/mysql\n' "$state"
  printf 'SAAS_REDIS_PATH=%s/redis\n' "$state"
  printf 'SAAS_BACKUP_PATH=%s/backup\n' "$state"
  for name in app_key mysql_root_password redis_password central_web_password \
      central_provisioning_password central_cutover_password legacy_copy_reader_password \
      central_deployer_password grant_reconciler_password tenant_provisioner_password \
      tenant_session_reaper_password tenant_migrator_password tenant_lifecycle_lock_password \
      backup_reader_password binlog_archiver_password backup_metadata_password \
      restic_password spaces_access_key_id spaces_secret_access_key \
      recovery_mysql_root_password ml_forecasting_key; do
    key="$(printf '%s' "$name" | tr '[:lower:]' '[:upper:]')"
    printf '%s_SECRET_FILE=%s/secrets/%s\n' "$key" "$state" "$name"
  done
  printf 'CLOUDFLARE_ORIGIN_CERT_FILE=%s/secrets/cloudflare_origin.crt\n' "$state"
  printf 'CLOUDFLARE_ORIGIN_KEY_FILE=%s/secrets/cloudflare_origin.key\n' "$state"
} >"$state/compose.env"

compose=(docker compose --project-name "$project" --project-directory "$repo" \
  --env-file "$state/compose.env" -f "$repo/compose.production.yaml" \
  -f "$repo/compose.pilot.yaml" -f "$repo/compose.forecasting.yaml" \
  -f "$repo/tests/Production/compose.budget-screening.yaml")
"${compose[@]}" config --format json >"$state/resolved-config.json"
python3 - "$state/resolved-config.json" <<'PY'
import json, sys
c = json.load(open(sys.argv[1]))
s = c['services']
expected = {'mysql':512,'redis':144,'php':288,'web':48,'worker':144,
            'central-provisioning-worker':176,'scheduler':128,'ml':256}
assert {k for k,v in s.items() if not v.get('profiles')} == set(expected)
for name, mib in expected.items():
    assert s[name]['cpuset'] == '0', name
    assert int(s[name]['mem_limit']) == mib * 1024 * 1024, name
assert len(s['web']['ports']) == 1
p = s['web']['ports'][0]
assert p['host_ip'] == '127.0.0.1' and p['published'] == '18443'
assert {x['subnet'] for x in c['networks']['edge']['ipam']['config']} == {'172.31.80.0/24'}
assert sum(expected.values()) == 1696
print('Resolved profile: eight default services, 1,696 MiB service ceilings, common CPU 0, loopback TLS 18443.')
PY

"${compose[@]}" up --detach mysql redis
"${compose[@]}" --profile central-migration run --rm central-migrator
"${compose[@]}" --profile grant-reconciliation run --rm mysql-grant-reconciler
"${compose[@]}" up --detach
python3 - "$project" <<'PY'
import json, subprocess, sys, time
project = sys.argv[1]
deadline = time.monotonic() + 90
while time.monotonic() < deadline:
    ids = subprocess.check_output(['docker','ps','-aq','--filter','label=com.docker.compose.project='+project], text=True).split()
    containers = json.loads(subprocess.check_output(['docker','inspect',*ids], text=True))
    states = {c['Config']['Labels']['com.docker.compose.service']: c for c in containers}
    if any(c['RestartCount'] > 0 or c['State']['OOMKilled'] for c in containers):
        raise SystemExit('Budget startup refused: a service restarted or was OOM-killed. Inspect the retained owned stack; no workload ran.')
    if len(states) == 8 and all(c['State'].get('Health',{}).get('Status') == 'healthy' for c in containers):
        break
    time.sleep(2)
else:
    raise SystemExit('Budget startup refused: eight healthy services not reached within 90 seconds.')
PY
"${compose[@]}" ps
echo "BUDGET_STATE=$state"
echo "BUDGET_PROJECT=$project"
