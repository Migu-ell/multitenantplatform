# Production runbook

This deployment targets one DigitalOcean Droplet running Docker Compose, with
DigitalOcean Managed MySQL and Managed Valkey on the same VPC. Only Nginx is
published. MySQL, Valkey, Mailpit, Vite, PHP-FPM, queues, and the scheduler have
no host ports.

## Security boundary

- `runtime.env` contains only the central application account and the tenant
  runtime account. Those accounts may read/write their existing databases but
  must not be able to alter schemas or create/drop databases or users.
- `central-migration.env` contains the separate central schema-migrator
  account. Compose loads it only into the one-off `central-migrator` service,
  which is disabled unless the `central-migration` profile is enabled. The
  service uses the same immutable app image, has no ports, never runs as a
  daemon, and inherits the read-only/capability-dropped runtime hardening.
  Its temporary `bootstrap/cache` prevents the runtime's cached DML credentials
  from overriding the migration environment and is destroyed after the run.
  Never add these credentials to `runtime.env` or a long-running service.
- `tenant-migration.env` contains the separate tenant schema-migrator account.
  Compose loads it only into the one-off `tenant-migrator` service, disabled
  unless the `tenant-migration` profile is enabled. A bare service run only
  prints command help; the operator must explicitly supply reviewed tenant IDs.
  Its temporary cache prevents optimized DML credentials from masking the
  migration override. It has no database/user provisioning or central DDL
  privileges.
- `provisioning.env` contains the separate, narrowly privileged database
  provisioner account. Compose loads it only into
  `central-provisioning-worker`, which is disabled unless the `provisioning`
  profile is enabled. Its isolated `bootstrap/cache` ensures the provisioning
  override cannot be masked by optimized runtime config. Never add these
  variables to `runtime.env`.
- Provisioning must be an explicitly queued, idempotent central operation on
  the `provisioning` queue. Web requests must never create/drop a database
  synchronously. A delete/deactivate request must not drop a tenant database.
- Keep the Droplet, MySQL, and Valkey in the same region/VPC. Restrict Managed
  Database trusted sources to the Droplet/VPC and restrict the Droplet firewall
  to SSH from operator IPs plus HTTPS from the load balancer or public clients.
- The containers use read-only root filesystems, drop Linux capabilities, and
  run PHP as `www-data`. Only `storage` and `bootstrap/cache` are writable.

## First-time setup

1. Copy `docker/production/runtime.env.example` to a server-only
   `docker/production/runtime.env`. Copy
   `docker/production/central-migration.env.example` to the server-only
   `docker/production/central-migration.env` only for a reviewed migration
   window. Likewise, copy `docker/production/tenant-migration.env.example` to
   `docker/production/tenant-migration.env` only for reviewed tenant migration
   batches, and copy
   `docker/production/provisioning.env.example` only if provisioning is ready.
   Set file mode `0600` and ownership to the deploy user. Do not commit any of
   these files.
2. Generate `APP_KEY` once with an ephemeral local/Sail command and store it in
   a password manager. Rotating it invalidates encrypted application data and
   sessions, so use a documented rotation procedure rather than replacing it
   during deploys.
3. Use distinct, randomly generated MySQL and Valkey credentials. Set
   `APP_DEBUG=false`, `APP_ENV=production`, HTTPS URLs, secure session cookies,
   and a real SMTP provider. Do not place secrets in Compose, Docker build args,
   image layers, Git, shell history, or CI logs.
4. Download the Managed MySQL CA from DigitalOcean and set
   `DO_CA_CERT_PATH` to its server path (the default is
   `docker/production/certs/ca-certificate.crt`). Both central and tenant
   connections use `/run/secrets/managed_mysql_ca`. Use the private Managed
   MySQL hostname. Use the private TLS Valkey URL in `REDIS_URL`; never disable
   certificate verification to make a connection work.
5. Create DNS `A`/`AAAA` records for the central domain and `*.<domain>`.
   Terminate TLS at a DigitalOcean Load Balancer or a maintained host reverse
   proxy. Wildcard ACME certificates require DNS-01 validation. Redirect HTTP
   to HTTPS, enable HSTS only after every tenant hostname is HTTPS, preserve the
   original `Host`, and pass `X-Forwarded-Proto=https`. Configure Laravel's
   trusted proxies to the actual proxy/LB addresses, not every source.
6. By default Nginx binds to `127.0.0.1:8080` for a host reverse proxy. If a
   DigitalOcean Load Balancer must reach the container directly, set
   `HTTP_BIND_ADDRESS=0.0.0.0` and use the Cloud Firewall to permit that port
   only from the load balancer. Use `/healthz` for Nginx liveness and `/up` for
   Laravel readiness.

## Mandatory single-to-multi-database cutover

This is a global maintenance cutover, not a rolling deployment. The legacy
central tenant-owned rows remain the source of record until every copy passes
the guard and the new release has been verified. Do not delete those source
columns/tables in this release.

1. Record the current immutable application/Nginx image tags. Confirm a recent
   Managed MySQL PITR point, then take and verify a logical backup of the
   central database. Record the backup ID, timestamp, and operator.
2. Build/pull the new immutable images while the old release still serves.
3. Enter maintenance mode, then stop every source writer: Nginx/PHP, tenant and
   central/provisioning workers, and the scheduler. Confirm the services are
   stopped before copying. No console or integration process may write during
   the freeze.
4. Run the forward central migration. Run the all-tenant copy from a one-off
   provisioning container so only that process receives `TENANT_DB_*` database
   creation credentials.
5. Run the mandatory copy-completion guard. It checks that every central tenant
   has a `completed` checkpoint, both verification/completion timestamps, and
   the expected destination database. Any non-zero result aborts cutover.
6. Only after the guard succeeds, rebuild caches and start the new runtime.
   Verify central and representative tenant hosts before ending maintenance.

```sh
docker compose -f compose.production.yaml exec php php artisan down --retry=60
docker compose -f compose.production.yaml stop web php tenant-worker scheduler central-provisioning-worker
docker compose -f compose.production.yaml ps

docker compose --profile central-migration -f compose.production.yaml run --rm central-migrator
docker compose --profile provisioning -f compose.production.yaml run --rm central-provisioning-worker \
  php artisan tenancy:copy-central-data --all
docker compose --profile provisioning -f compose.production.yaml run --rm central-provisioning-worker \
  php artisan tenancy:assert-copy-complete
```

If the copy or guard fails, keep maintenance mode active and all writers
stopped. Preserve the central source and copy checkpoints for investigation.
Fix and resume/force only under the reviewed operator procedure. If the cutover
cannot be completed, restore the previous immutable image tags; do not run
migration `down` or delete copied/source data automatically. Start the old
release only after confirming its central schema remains compatible. Restore
the verified backup/PITR point only when the reviewed recovery plan requires
it. Never run `artisan up` after an incomplete guard.

After a successful guard:

```sh
docker compose -f compose.production.yaml run --rm php php artisan optimize:clear
docker compose -f compose.production.yaml run --rm php php artisan optimize
docker compose --profile provisioning -f compose.production.yaml up -d --remove-orphans
docker compose -f compose.production.yaml exec php php artisan queue:restart
docker compose -f compose.production.yaml exec php php artisan up
docker compose -f compose.production.yaml ps
```

## Build and deploy

Use immutable tags (for example the Git SHA) rather than reusing `latest`:

```sh
export APP_IMAGE="registry.example/saas-app:${GIT_SHA:?set GIT_SHA}"
export NGINX_IMAGE="registry.example/saas-nginx:${GIT_SHA:?set GIT_SHA}"
export DO_CA_CERT_PATH=/opt/saas/secrets/mysql-ca.crt
docker compose -f compose.production.yaml build --pull
```

Before changing schema, verify a recent Managed MySQL backup/PITR point and
take any required per-tenant logical dumps. Review every migration for backward
compatibility. The deployment intentionally does not run migrations on start.

For normal post-cutover releases, run central migrations first:

```sh
docker compose --profile central-migration -f compose.production.yaml run --rm central-migrator
```

This is the only supported production path for central schema changes. Do not
run `migrate` through `php`, a worker, the scheduler, or an interactive runtime
shell: those services retain DML-only credentials and should fail any DDL.

Then migrate tenants in small operator-selected batches. Inspect the first
tenant, observe errors and database load, then continue. Repeat the command for
each reviewed tenant ID in the batch; do not use an unreviewed all-tenant loop:

```sh
docker compose --profile tenant-migration -f compose.production.yaml run --rm tenant-migrator \
  php artisan tenants:migrate --tenants="${TENANT_UUID:?set TENANT_UUID}"
```

Build environment-specific caches once in the shared cache volume, start the
runtime, and restart long-running workers so they load the release:

```sh
docker compose -f compose.production.yaml run --rm php php artisan optimize:clear
docker compose -f compose.production.yaml run --rm php php artisan optimize
docker compose -f compose.production.yaml up -d --remove-orphans
docker compose -f compose.production.yaml exec php php artisan queue:restart
docker compose -f compose.production.yaml ps
docker compose -f compose.production.yaml logs --since=10m php web tenant-worker scheduler
```

Start the provisioning worker only after least-privilege grants, idempotency,
audit logs, and recovery tests pass review:

```sh
docker compose --profile provisioning -f compose.production.yaml up -d central-provisioning-worker
```

## Database-account grants and credential lifecycle

- Grant the central runtime account only the exact DML operations the
  application needs on the central schema (normally `SELECT`, `INSERT`,
  `UPDATE`, and `DELETE`; add narrower object-specific rights only when code
  proves they are required). It must not have `ALTER`, `CREATE`, `DROP`,
  `INDEX`, `REFERENCES`, `TRIGGER`, `CREATE USER`, `GRANT OPTION`, or tenant
  database privileges.
- Grant `central_schema_migrator` only the central-schema DDL/DML required by
  reviewed forward migrations. Scope the grant to the central database, never
  `*.*`; do not grant account administration, `CREATE DATABASE`, `DROP
  DATABASE`, `FILE`, `PROCESS`, `SUPER`, replication, or `GRANT OPTION`.
- Grant `tenant_schema_migrator` only the DDL/DML required by reviewed forward
  tenant migrations and only on approved tenant schemas. It must not access the
  central schema or receive `CREATE DATABASE`, `DROP DATABASE`, account
  administration, replication, `FILE`, `PROCESS`, `SUPER`, or `GRANT OPTION`.
  Keep the tenant runtime account DML-only.
- Keep tenant database/user creation privileges only in the distinct
  provisioning account loaded by the `provisioning` profile. Neither schema
  migrator may receive database/user provisioning credentials.
- Prefer issuing the central migrator credential immediately before a reviewed
  migration window. After the migration and verification, first confirm
  `docker compose --profile central-migration -f compose.production.yaml ps -a`
  shows no migrator container left behind. Then remove the server-side
  `central-migration.env` and revoke/disable or rotate that account credential.
- Apply the same short-lived procedure to `tenant-migration.env`: inspect each
  selected tenant after its batch, confirm no one-off container remains, remove
  the server-side file, and revoke/disable or rotate the tenant migrator
  credential. Do not leave a schema-capable account in runtime or worker envs.
- Audit grants before every migration window and record the operator, image
  digest, migration list, start/end time, outcome, and credential
  revocation/rotation evidence. Never print credentials in logs or shell
  history.

Run exactly one scheduler replica. `schedule:work` replaces host cron here; do
not also add `schedule:run` to cron or scheduled work can execute twice.

## Queue separation and concurrency

- Tenant-aware jobs go to `tenant`; normal low-risk jobs may go to `default`.
  Jobs must carry the tenant identity and initialize tenancy before touching
  tenant models. Make jobs idempotent and set timeouts below `retry_after`.
- Database/user creation goes only to `provisioning`, handled only by the
  profile-gated worker. Use one provisioning worker unless the provisioning
  code has a database-backed per-tenant lock and safe retry semantics.
- Use `after_commit` or dispatch after the transaction commits when a job reads
  rows created by the request. Alert on failed jobs and queue age. Recycle
  workers during every release with `queue:restart`.
- A starting upper bound for MySQL connections is:

  `PHP replicas × 12 FPM children + tenant worker processes + provisioning workers + deploy/scheduler headroom`.

  Budget central and tenant connections together because Managed MySQL limits
  the cluster, not an individual tenant database. Keep at least 20% emergency
  headroom, measure real peak connections, and only then raise FPM or worker
  concurrency. Avoid persistent PHP database connections; a request touching
  both central and tenant contexts may temporarily use two connections.

## Backups and per-tenant restore

- Enable DigitalOcean automated backups/PITR and alert on backup failures.
  Regularly restore into a separate recovery cluster; an untested backup is not
  a recovery plan.
- Managed cluster PITR restores the cluster, not just one tenant database. For a
  single-tenant incident, restore/PITR to an isolated cluster, export only the
  affected `tenant_<uuid>` database with a TLS-enabled MySQL client, verify the
  dump, then restore during a tenant-specific maintenance window.
- Before overwriting an existing tenant database, disable only that tenant,
  stop its jobs, take a final logical backup, verify the target database name,
  and require a second operator approval. Never automate tenant database drops
  from an HTTP request or model deletion event.
- After restore, run integrity checks, confirm migration state, test with a
  non-owner account and the tenant's host name, re-enable jobs, then re-enable
  the tenant. Record timestamps, source recovery point, checksums, and approvers.

## Rollback

Keep the previous app and Nginx image tags. For an application rollback, set
`APP_IMAGE` and `NGINX_IMAGE` to the previous immutable tags, rebuild the
environment cache, recreate services, and restart queues. Do not run migration
`down` automatically: prefer expand/contract migrations so the previous and new
application versions can both use the schema. If a schema/data rollback is
unavoidable, enter maintenance mode, stop workers, take a backup, execute the
reviewed recovery plan, and verify central plus representative tenant data
before restoring traffic.

Useful checks:

```sh
docker compose -f compose.production.yaml ps
docker compose -f compose.production.yaml exec php php artisan about --only=environment
docker compose --profile central-migration -f compose.production.yaml run --rm central-migrator \
  php artisan migrate:status --database=central
docker compose --profile tenant-migration -f compose.production.yaml run --rm tenant-migrator \
  php artisan tenants:run migrate:status --tenants="${TENANT_UUID:?set TENANT_UUID}" \
  --option=database=tenant
curl --fail https://example.com/up
curl --fail https://known-tenant.example.com/up
```
