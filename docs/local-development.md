# Local restart guide

This is the normal local Sail workflow, not the production deployment or CI/CD
runbook.

## After restarting the PC

1. Start Docker Desktop and wait until it reports that the engine is running.
2. Open Ubuntu/WSL, then run:

   ```sh
   cd /home/miguel/saas_capstone-offline-pos-pwa
   ./vendor/bin/sail up -d
   ```

`sail up -d` is the one normal start command. It starts the app, MySQL, Redis,
and Mailpit using `compose.yaml`. Confirm status with:

```sh
./vendor/bin/sail ps
curl -f http://localhost/up
```

Open the central/super-admin site at `http://localhost`. Use the exact tenant
hostname shown on its tenant detail page, for example
`http://shop-id.localhost`, for a tenant login. Mailpit is at
`http://localhost:8025` when the default port is unchanged.

## Background work and assets

The local compose file has no worker or scheduler service. Tenant creation and
repair are asynchronous, so keep this in a second terminal while provisioning:

```sh
cd /home/miguel/saas_capstone-offline-pos-pwa
./vendor/bin/sail artisan queue:work central_database --queue=provisioning --tries=3 --timeout=900
```

`routes/console.php` does not register scheduled work, so local Sail needs no
`schedule:work` process. The production compose has its own worker and
scheduler services; do not use `compose.production.yaml` for this local start.

For live frontend changes, run `./vendor/bin/sail npm run dev` in another
terminal. It serves Vite assets only; it is not a queue worker. Use
`./vendor/bin/sail npm run build` when you want a production-style compiled
asset build instead of the Vite dev server.

## Stop, logs, and common fixes

Stop without deleting data:

```sh
./vendor/bin/sail down
```

`./vendor/bin/sail down -v` deletes the local MySQL, Redis, and Mailpit volumes;
use it only when intentionally discarding local data.

Useful checks:

```sh
./vendor/bin/sail logs -f
./vendor/bin/sail artisan queue:failed
./vendor/bin/sail artisan pail
./vendor/bin/sail artisan optimize:clear
```

If Sail cannot connect, recheck Docker Desktop and run `sail up -d` from this
directory. If a tenant stays pending, start the provisioning worker above; if a
job failed, inspect it with `queue:failed`, fix the cause, then use
`./vendor/bin/sail artisan queue:retry all`. For a new clone only, create `.env`
from `.env.example`, generate its key, and run the central migration; do not
copy secrets into documentation or run destructive migrations on data you need.
