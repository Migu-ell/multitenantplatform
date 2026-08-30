# Backup, PITR, and recovery drill

The backup profile is isolated from application services. It has no Docker
socket, no app image inheritance, no APP_KEY, and no published port. It uses
official MySQL 8.4 client tools plus Restic `0.19.1`; the Dockerfile verifies
the upstream linux/amd64 binary SHA-256 before installation. Review Restic's
signed `SHA256SUMS` and update both version and checksum together during the
quarterly dependency review.

## Installation

Create `/srv/saas/backups` as `root:saas-secrets`, mode `0700`, then copy
`docker/production/backup/backup.env.example` to `/etc/saas/backup.env` with
mode `0600`. Configure a private DigitalOcean Spaces repository and initialize
it once from the backup image using the backup-only Restic secret. Do not put
credentials in environment files, shell history, or Compose.

Install the six systemd unit files from `docker/production/backup/systemd/`,
then run `systemctl daemon-reload` and enable all three timers. Timers use host
`flock`; no application service receives the Docker socket. Test unit syntax
with `systemd-analyze verify FILE` before enabling.

Nightly full backup holds `saas:lifecycle:global:v1` while inventory and the
single multi-database transaction-consistent dump complete. It accepts only
terminal active/inactive registry tenants with `database_created_at`, an actual
canonical schema, and the matching singleton ownership marker. Unknown,
unmarked, nonterminal-created, or missing required schemas fail the run.
Compressed dumps are integrity-tested before atomic local promotion. Restic
uploads are tagged `state=pending`; only after local and central metadata
finalization succeeds are they retagged `state=complete` and rebound to the new
snapshot ID. The manifest records SHA-256, inventory digest, tool versions,
backup-reader identity, and source-binlog coordinates. The database never
exposes a plaintext dump on disk.

The hourly job rotates MySQL binary logs, archives closed logs only, validates
name continuity, size, checksum, and upload, then retains seven local days.
Restic keeps full snapshots for 7 daily, 4 weekly, and 6 monthly recovery
points. Configure bucket lifecycle/versioning so offsite artifacts remain for
at least 210 days.

## Monthly drill

The monthly `saas-recovery-drill.timer` runs
`docker/production/backup/run-recovery-drill.sh`. The runner refuses volume
names outside the `saas_recovery_*` namespace, starts a fresh isolated recovery
MySQL volume, and removes only the two exact recovery volumes on exit. It never
uses `down -v`.

The runner performs two drills, deleting and recreating the exact recovery
volumes between them. The PITR drill accepts only Restic snapshots bound to
completed `backup_runs` and `backup_artifacts`. It derives an unset
`RECOVERY_TARGET_UTC` from the latest conservative closed-binlog coverage
boundary; an explicit target before the latest eligible base or beyond archive
coverage fails closed. It selects the latest completed full at or before that
target, verifies dump and inventory digests, verifies every archive
`SHA256SUMS`, enforces a continuous sequence from the manifest coordinate, and
replays through the target.

After replay it derives eligible schemas again from the restored central
lifecycle state, requires an exact match with actual `tenant_*` schemas, and
checks every marker plus per-schema exact row, user, foreign-key, and table
counts with `mysqlcheck`. The second fresh-volume drill extracts only
`RECOVERY_TENANT_ID` (or the first manifest tenant when unset) from the atomic
dump and proves that neither central nor another tenant schema was restored.
Both drills record safe JSON evidence in `restore_drills`. Never store
credentials or customer data in tickets.

## Single-tenant restore

Require an incident owner and typed confirmation of the exact tenant ID and
target database. Deactivate the tenant, take a separately retained safety dump,
lock the lifecycle, restore to a new validated canonical schema, check marker,
migrations, foreign keys, counts and money totals, then switch traffic only
after approval. Preserve the old database until the recovery owner signs off.

## Monitoring and alerting

Each job atomically writes JSON heartbeat files below
`/srv/saas/backups/status/`. Alert on: full heartbeat older than 26 hours,
binlog heartbeat older than 2 hours, restore-drill evidence older than 35 days,
low staging disk, any inventory failure, a missing/empty binary log, sequence
gap, Restic failure, or stale lifecycle lock. Treat a failed metadata write as
an operator alert but never as permission to discard a verified external
manifest. Configure the host alert manager to page on a failed
`saas-recovery-drill.service` unit as well as stale drill evidence.
