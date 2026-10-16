# Local restart guide

## October 4–5 additional isolation rehearsal

The existing `browser-e2e` rehearsal is preserved. The additional synthetic
tenant `browser-isolation-b` was provisioned in the same local stack; sign in
at `http://browser-isolation-b.localhost:18084/login` as
`owner@browser-isolation-b.test`, using the private configured
`BROWSER_FIXTURE_PASSWORD`. It contains synthetic test products, one sale and
one completed test import. Do not import client sources or run fixture reset
commands against either shop.

See [P0 safeguards/evidence](p0-safeguards-2026-10-04.md) for safe snapshot,
repeatable live verification and the dedicated Redis-worker probe. Run file-
creating fixture/probe helpers as `sail` so private files have the same owner
as the app/worker. The original and B tenant schemas are current/attested for
the new nullable import confirmer migration. Pending pre-upgrade sales/imports
have documented review limits; never clear their data to bypass them.

Redis remains the current engine. A [future P1 Valkey plan](valkey-p1-plan.md)
records configuration and persistence compatibility limits; no engine switch
has been performed.

## Starting the existing stack

This checkout uses its existing, isolated browser stack for local rehearsal. It
contains synthetic data in `magjp_browser` and `tenant_browser-e2e`. Starting it
does not recreate users, reset the fixture, run migrations, or generate a key.

## After restarting the PC

1. Start Docker Desktop and wait for its engine to run.
2. Open Ubuntu/WSL and start the stack from this checkout:

   ```sh
   cd /home/miguel/saas_capstone-ui-backend-merge
   bash scripts/merge-sail.sh up -d
   bash scripts/merge-sail.sh ps
   ```

The wrapper loads this checkout's `.env.browser` and selects
`tests/Browser/compose.yaml`. The stack has Laravel, MySQL, and Redis; it does
not require an ML service or include Mailpit. The existing browser project
publishes Laravel on port `18084`.

Open the central admin login at <http://localhost:18084/admin/login>. Open the
synthetic shop login at <http://browser-e2e.localhost:18084/login>; its checkout
is at <http://browser-e2e.localhost:18084/sales/create>. The super admin email,
shop admin email, and shared fixture password are stored in the ignored
`.env.browser` as `BROWSER_SUPER_ADMIN_EMAIL`, `BROWSER_SHOP_ADMIN_EMAIL`, and
`BROWSER_FIXTURE_PASSWORD`. Use those values to sign in; keep them out of
documentation and shell history.

## Assets and background work

The existing compiled assets can be used as they are. To rebuild them after
frontend changes, run:

```sh
bash scripts/merge-sail.sh npm run build
```

The stack has no queue worker service. If you create another test shop, keep
the provisioning worker running in a second terminal until its job finishes:

```sh
bash scripts/merge-sail.sh artisan queue:work central_database --queue=provisioning --tries=3 --timeout=900
```

The browser release harness has separate setup and reset procedures in
[`tests/Browser/README.md`](../tests/Browser/README.md). Use those procedures
only when deliberately preparing a fresh synthetic fixture.

## Stop and inspect

Stop the services while keeping the MySQL data:

```sh
bash scripts/merge-sail.sh stop
```

For logs and service status, run:

```sh
bash scripts/merge-sail.sh logs -f
bash scripts/merge-sail.sh ps
```

## October 7 personal local review

Local admin login was verified against the existing synthetic account. The Azure
Super Admin accounts are separate from this development database. The existing
local admin/shop credentials are in the operator-private Windows file
`C:\Azure\mtp-local-review.txt`; no password or fixture reset was performed.
Use the shop login `http://browser-e2e.localhost:18084/login` to review Gelo's
appearance presets, sortable inventory and updated dashboard. The central admin
login remains `http://localhost:18084/admin/login`.
