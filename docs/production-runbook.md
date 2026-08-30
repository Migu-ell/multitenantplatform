# Production runbook: one DigitalOcean Droplet

This deployment runs Nginx, PHP-FPM, MySQL 8.4, Redis, one normal queue worker,
one central-database provisioning worker, and one scheduler on one Droplet.
Only Nginx publishes host ports. MySQL, Redis, and PHP-FPM stay on Docker's
internal network.

Start with a 2 vCPU / 4 GB Droplet. Upgrade to 4 vCPU / 8 GB before running the
ML service locally. Use Ubuntu LTS, Docker Engine with the Compose plugin, and
the `production-ready` worktree. Never deploy the discarded UI or old
`db-migration` worktree.

## Filesystem and firewall

Create persistent paths:

```bash
sudo install -d -m 0750 /srv/saas
sudo install -d -o 999 -g 999 -m 0700 /srv/saas/mysql
sudo groupadd --gid 2100 saas-secrets
sudo groupadd --gid 2200 saas-storage
sudo install -d -o 999 -g 999 -m 0700 /srv/saas/redis
sudo install -d -o root -g saas-storage -m 2770 /srv/saas/storage
sudo install -d -o root -g saas-storage -m 2770 /srv/saas/storage/app
sudo install -d -o root -g saas-storage -m 2770 /srv/saas/storage/app/public
sudo install -d -o root -g saas-storage -m 2770 /srv/saas/storage/logs
sudo install -d -o root -g root -m 0700 /srv/saas/backups
```

Before the first `up`, choose an unused RFC1918 `/24` for the internal backend.
The default is `10.248.0.0/24`; set only its three-octet prefix, which keeps
the Compose subnet, fixed MySQL/Redis addresses, MySQL account host netmask,
and tenant runtime account host in one contract. Do not reuse a subnet that
overlaps any existing Docker network:

```bash
docker network inspect $(docker network ls -q) \
  --format '{{.Name}} {{range .IPAM.Config}}{{.Subnet}} {{end}}'
export SAAS_BACKEND_NETWORK_PREFIX=10.248.0
```

If the selected `/24` is covered by an existing `/16` (or any other existing
range), choose another private prefix before starting services. Never change
this value while the MySQL volume exists: account hosts and runtime credentials
must be rotated through the reviewed migration procedure instead.

DigitalOcean Cloud Firewall is mandatory; UFW alone does not control Docker
DNAT. Allow SSH only from operator IPs and port 443 only from Cloudflare's
published IPv4 and IPv6 ranges. Apply the same restriction in `DOCKER-USER`
using `docker/production/update-cloudflare-firewall.sh`.
Do not publish or allow 3306, 6379, or 9000.

```bash
sudo ufw default deny incoming
sudo ufw default allow outgoing
sudo ufw allow from OPERATOR_IP to any port 22 proto tcp
for range in $(curl --fail --silent https://www.cloudflare.com/ips-v4); do
  sudo ufw allow from "$range" to any port 443 proto tcp
done
for range in $(curl --fail --silent https://www.cloudflare.com/ips-v6); do
  sudo ufw allow from "$range" to any port 443 proto tcp
done
sudo ufw enable
sudo docker/production/update-cloudflare-firewall.sh
```

Review Cloudflare's range list during every firewall maintenance. Keep an
existing SSH session open while testing a firewall change.

## DNS and TLS

Create proxied Cloudflare DNS records:

- Apex `A` record to the Droplet public IPv4.
- Wildcard `A` record (`*`) to the same address.

Set SSL/TLS mode to **Full (strict)**. Create one Cloudflare Origin Certificate
covering both the apex and wildcard names. Save certificate and private key as
`docker/production/secrets/cloudflare_origin.crt` and
`docker/production/secrets/cloudflare_origin.key`.

Quick Tunnels are testing tools only. Production must not depend on
`trycloudflare.com` URLs or a `cloudflared` process.

## Runtime configuration and secrets

From repository root:

```bash
cp docker/production/runtime.env.example docker/production/runtime.env
cp docker/production/central-migration.env.example docker/production/central-migration.env
cp docker/production/provisioning.env.example docker/production/provisioning.env
cp docker/production/tenant-migration.env.example docker/production/tenant-migration.env
cp docker/production/legacy-copy.env.example docker/production/legacy-copy.env
cp docker/production/tenant-lifecycle-lock.env.example docker/production/tenant-lifecycle-lock.env
chmod 0600 docker/production/*.env
```

Replace every `.invalid` hostname and configure the signed cutover evidence
keys. Keep `SESSION_DOMAIN=` empty. MySQL and Redis passwords do not belong in
these env files.

Create every file listed in
`docker/production/secrets/README.md`. Generate each password independently:

```bash
umask 077
openssl rand -base64 48 | tr -d '\n' > docker/production/secrets/mysql_root_password
openssl rand -base64 48 | tr -d '\n' > docker/production/secrets/redis_password
# Repeat for every account password listed in secrets/README.md.
printf 'base64:%s' "$(openssl rand -base64 32 | tr -d '\n')" \
  > docker/production/secrets/app_key
sudo chown root:saas-secrets docker/production/secrets/*
sudo chmod 0440 docker/production/secrets/*
```

Never paste secrets into Compose, shell history, Git, logs, or issue reports.
Root is used only by MySQL initialization, grant reconciliation, and emergency
recovery. Web, normal workers, and scheduler receive only the central runtime
and Redis secrets.

Record the numeric IDs of the two groups created above in the deployment
environment. The Compose services join these groups without running as root
(including Redis and the MySQL bootstrap hook). The application storage root
must remain group-writable because Stancl creates each tenant beside `app` and
`logs` as `/srv/saas/storage/tenant{tenant-id}`:

```bash
sudo install -d -o root -g saas-storage -m 2770 \
  /srv/saas/storage /srv/saas/storage/app \
  /srv/saas/storage/app/public /srv/saas/storage/logs
export SAAS_SECRET_GID=2100
export SAAS_STORAGE_GID=2200
```

`saas-secrets` is only for Compose service identities; do not add human login
accounts to it. PHP-FPM, workers, and tenant lifecycle tools mount this storage
root, while `storage/framework` remains an in-memory mount. Nginx mounts only
the central `storage/app/public` directory read-only; tenant public files are
resolved through the tenant-domain route, and tenant private files are never
mounted into Nginx. Re-run the ownership setup after restoring data from
another host.

## First deployment

Set an immutable image tag and apex domain for every Compose invocation:

```bash
export APP_IMAGE=registry.example.invalid/saas/app:GIT_SHA
export NGINX_IMAGE=registry.example.invalid/saas/nginx:GIT_SHA
export APP_DOMAIN=your-domain.example
docker compose -f compose.production.yaml build php web
```

Start dependencies first. MySQL's first-boot hook creates accounts and grants
the central deployer temporary schema access. Application services remain
stopped until migrations and final grant reconciliation pass.

```bash
docker compose -f compose.production.yaml up -d mysql redis
docker compose -f compose.production.yaml ps
docker compose -f compose.production.yaml \
  --profile central-migration run --rm central-migrator
docker compose -f compose.production.yaml \
  --profile grant-reconciliation run --rm mysql-grant-reconciler
```

Grant reconciliation revokes bootstrap privileges and applies final
object-specific privileges. It is idempotent. Run it after central migrations
that add or remove privileged objects.

Start the complete default topology:

```bash
docker compose -f compose.production.yaml up -d
docker compose -f compose.production.yaml ps
```

Default `up` must show exactly one scheduler and both queue workers. The
provisioning worker is not profile-gated. It consumes the encrypted
`central_database` queue with `retry_after=960`, job timeout `900`, and lease
`930`.

## Health and host checks

`/up` is dependency-free Laravel liveness. `/ready` checks central MySQL, Redis,
and the durable provisioning queue table. It returns generic component state,
never DSNs, SQL, credentials, or exception messages.

```bash
curl --fail https://your-domain.example/up
curl --fail https://your-domain.example/ready
curl --resolve invalid.example:443:DROPLET_IP https://invalid.example/ --insecure
```

The invalid host request must be rejected. Stop Redis or MySQL only during an
approved maintenance drill; `/up` stays healthy while `/ready` returns 503.

Only Nginx may publish ports:

```bash
docker compose -f compose.production.yaml config --format json
docker compose -f compose.production.yaml ps
sudo ss -lntp
```

The only expected public listener is 443. There must be no host listener for
80, 3306, 6379, or 9000.

## Tenant schema deployment

Run tenant DDL only during maintenance:

```bash
docker compose -f compose.production.yaml exec php php artisan down
docker compose -f compose.production.yaml stop worker central-provisioning-worker scheduler
docker compose -f compose.production.yaml \
  --profile tenant-migration run --rm tenant-migrator \
  php artisan tenancy:deploy-schema --all
docker compose -f compose.production.yaml up -d worker central-provisioning-worker scheduler
docker compose -f compose.production.yaml exec php php artisan up
```

The migrator and lifecycle-lock credentials exist only in this one-shot and the
isolated provisioning/cutover services. Never add them to runtime env.

## Legacy cutover

Legacy cutover requires maintenance mode, frozen central source data, verified
backup, and explicit tenant selection. A bare profile invocation displays help
and performs no mutation:

```bash
docker compose -f compose.production.yaml \
  --profile legacy-cutover run --rm legacy-cutover
```

The cutover account has object-specific source reads and control-table writes.
On `tenant_cutover_evidences`, runtime has `SELECT`; cutover has
`SELECT, INSERT`; neither account has `UPDATE` or `DELETE`. Provisioning has no
read access to central legacy business tables.

## Restart, deploy, and rollback

All default long-running services use `restart: unless-stopped`. Validate one
reboot before release:

```bash
sudo reboot
# Reconnect:
docker compose -f compose.production.yaml ps
curl --fail https://your-domain.example/ready
```

For application deploys, build immutable images, run central migration and
grant reconciliation, enter maintenance, run tenant schema deployment, then
recreate default services. Never reuse `latest`.

Rollback application images only after confirming database migrations are
backward compatible. Never roll back by deleting MySQL files or tenant
databases.

## Logs and monitoring

Compose rotates JSON logs at five 10 MB files per service. Alert on:

- `/ready` failure while `/up` remains healthy.
- MySQL/Redis container health.
- disk, memory, CPU, and MySQL connections.
- Redis/default queue delay and central provisioning queue depth.
- failed jobs and scheduler heartbeat.

Use `docker compose logs --since 15m SERVICE`; redact tenant credentials,
connection strings, and exception data before sharing.

`/srv/saas/backups` is reserved for encrypted local staging. Database backup,
off-Droplet upload, PITR, and restore-drill procedures are separate release
gates; Droplet snapshots are supplemental only.
