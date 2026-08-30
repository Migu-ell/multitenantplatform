# Production secret files

Create these files on the Droplet owned by `root:saas-secrets` (the group ID is
`SAAS_SECRET_GID`, default `2100`) with mode `0440`. Never commit their contents:

- `app_key`
- `mysql_root_password`
- `redis_password`
- `central_web_password`
- `central_provisioning_password`
- `central_cutover_password`
- `legacy_copy_reader_password`
- `central_deployer_password`
- `grant_reconciler_password`
- `tenant_provisioner_password`
- `tenant_session_reaper_password`
- `tenant_migrator_password`
- `tenant_lifecycle_lock_password`
- `backup_reader_password`
- `binlog_archiver_password`
- `backup_metadata_password`
- `restic_password`
- `spaces_access_key_id`
- `spaces_secret_access_key`
- `recovery_mysql_root_password`
- `cloudflare_origin.crt`
- `cloudflare_origin.key`

Passwords must be independently generated, 32–128 character base64 values.
`app_key` must be a Laravel `base64:` key. Origin certificate files
come from Cloudflare and must cover both apex and wildcard hostnames.

The application, MySQL bootstrap hook, Redis, and Nginx receive only the
secrets they declare in Compose. Keep the `saas-secrets` group dedicated to
these files; do not add human login accounts to it.

`restic_password` and both Spaces credentials are backup-profile-only. Escrow
the APP_KEY, cutover-evidence keys, and Restic password in independent,
access-controlled recovery records; loss of any one can make restoration
incomplete or impossible. Test escrow access during each restore drill.
