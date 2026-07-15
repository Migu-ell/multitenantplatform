# Local Sail guide

Run every command from `/home/miguel/saas_capstone-db-migration`. The older
`/home/miguel/saas_capstone` worktree is a different, single-database branch.

## Start

```sh
cd /home/miguel/saas_capstone-db-migration
cp .env.example .env # only when .env does not already exist
./vendor/bin/sail up -d
./vendor/bin/sail artisan key:generate # only once for a new .env
./vendor/bin/sail artisan migrate --database=central
./vendor/bin/sail npm run dev
```

Open `http://localhost`. Super-admin uses central domain. Tenant workspace uses
exact hostname on tenant detail page, for example `http://shop-id.localhost`.

Local multi-database provisioning needs a MySQL account that may create
`tenant_*` databases. Sail's normal `sail` account has access only to the
central `laravel` database, so local `.env` uses Docker's local MySQL `root`
account for `TENANT_DB_USERNAME`. This is safe only for disposable local Sail
MySQL. Production uses a separate, narrowly scoped provisioner account from
the production runbook; never use root there.

`DB_USERNAME` and `CENTRAL_DB_USERNAME` must remain the normal `sail` account.
Only `TENANT_DB_USERNAME` may be privileged locally. This keeps web requests,
central migrations, and tests from receiving tenant database-creation rights.

Do not run `migrate:fresh` against data you need. It removes central data and
tenant records.

## Queue workers

Tenant creation is asynchronous. Web request creates central tenant with status
`pending`; provisioning worker creates/migrates tenant DB, creates first user,
then changes status to requested `active` or `inactive` state.

Run this in second terminal; keep it running while creating or repairing
tenants:

```sh
cd /home/miguel/saas_capstone-db-migration
./vendor/bin/sail artisan queue:work redis --queue=provisioning,default --tries=3 --timeout=900
```

`npm run dev` serves frontend assets only. It is not queue worker.

After code changes:

```sh
./vendor/bin/sail artisan queue:restart
```

## Tenant lifecycle and recovery

- `pending`: job queued; no worker claimed it.
- `provisioning`: worker is creating DB/migrating/creating owner.
- `active` or `inactive`: completed. `inactive` blocks access by operator choice.
- `failed`: worker exhausted retries. Read saved error, fix, then retry.

Inspect state without credentials:

```sh
./vendor/bin/sail artisan tenants:list
./vendor/bin/sail artisan queue:failed
./vendor/bin/sail artisan pail
./vendor/bin/sail artisan tinker --execute="dump(App\\Models\\Tenant::query()->select('id', 'status', 'provisioned_at', 'provisioning_error')->get()->toArray());"
```

If worker stopped during provisioning, repair/requeue tenant with a new owner
password through super-admin repair action. Do not manually create a tenant DB
or set status `active`.

For a failed job after correcting cause:

```sh
./vendor/bin/sail artisan queue:retry all
```

## Fast diagnosis

```sh
./vendor/bin/sail ps
./vendor/bin/sail artisan migrate:status --database=central
./vendor/bin/sail artisan queue:failed
./vendor/bin/sail artisan optimize:clear
```

If `sail` says not running, confirm current directory is db-migration worktree,
then run `./vendor/bin/sail up -d`. If tenant remains `pending`, worker missing
or listens to wrong queue; run worker command above. If `failed`, inspect
`queue:failed` and `pail`, fix cause, then retry.

## Stop

```sh
./vendor/bin/sail down
```

Use `./vendor/bin/sail down -v` only when intentionally deleting local MySQL,
Redis, and Mailpit volumes.
