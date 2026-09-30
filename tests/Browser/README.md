# MAGJP browser release harness

For the focused P0 gate, start this worktree's isolated stack first, then run:

```bash
bash tests/Browser/run-p0.sh
```

This uses Sail for application commands, resets only the guarded synthetic
browser fixture, and checks offline recovery, checkout dates and Manila reports,
sale/auth boundaries, private import reports, disabled forecasting and the read-only data parser. The PHP
test `testing` database is created if missing in the isolated MySQL container.
The runner overrides the browser container's
session/cache/queue environment for PHP tests; it does not change that service's
runtime configuration. The separate encrypted recovery drill is documented in
`docs/p0-evidence.md`.

The harness runs Laravel, MySQL, Redis, Chromium, Playwright, and Axe in an
isolated Docker Compose project. It never uses the normal Sail database.

Run the complete release gate:

```bash
bash tests/Browser/run-release.sh
```

The script creates ignored `.env.browser` from `.env.browser.example` when
needed, builds assets, prepares the deterministic fixture, and runs Chromium.
The central database is exactly `magjp_browser`; the only tenant database is
`tenant_browser-e2e`.

## Running another isolated harness instance

The committed defaults retain the original `magjp-browser` stack on port
`18080` and subnet `172.30.30.0/24`. Before running from another worktree,
create that worktree's ignored `.env.browser` and give every Docker-owned
resource and address a unique value:

```dotenv
BROWSER_COMPOSE_PROJECT=magjp-offline-browser
BROWSER_APP_IMAGE=magjp-offline-browser-app
BROWSER_APP_PORT=18083
BROWSER_MYSQL_VOLUME=magjp-offline-browser-mysql
BROWSER_SUBNET=172.30.33.0/24
BROWSER_APP_IP=172.30.33.10
BROWSER_MYSQL_IP=172.30.33.20
BROWSER_REDIS_IP=172.30.33.30
BROWSER_SUPERVISOR_PHP_COMMAND="/usr/bin/php -d variables_order=EGPCS /var/www/html/artisan serve --host=0.0.0.0 --port=80 --no-reload"
TENANT_RUNTIME_ACCOUNT_HOST=172.30.33.10
APP_URL=http://localhost:18083
BROWSER_BASE_URL=http://localhost:18083
BROWSER_TENANT_URL=http://browser-e2e.localhost:18083
```

`BROWSER_APP_IP` must use the guarded `172.30.x.10` browser-test address
shape and must exactly match `TENANT_RUNTIME_ACCOUNT_HOST`. The database,
tenant identifier, tenant domain, and provisioning attempt remain fixed and
cannot be changed through these instance settings.

The `--no-reload` server command is required when the mounted worktree also
has its own `.env`; it keeps Laravel's development reloader from replacing
the injected browser environment. The committed Compose fallback remains
Sail's original reload-enabled command.

Store fixture-only credentials in `.env.browser` through the existing
`BROWSER_FIXTURE_PASSWORD` and per-role `BROWSER_*` variables. Do not reuse
production credentials or put credentials directly in shell commands. The
ignored Playwright authentication states, traces, and reports must be treated
as sensitive test artifacts.

Before starting a second instance, inspect the resolved model and verify the
project name, published port, named volume, subnet, and static addresses:

```bash
docker compose --env-file .env.browser -f tests/Browser/compose.yaml \
  config
```

To run the browser tests again without rebuilding the fixture:

```bash
docker compose --env-file .env.browser -f tests/Browser/compose.yaml \
  exec -T -u sail laravel.test env \
  BROWSER_BASE_URL=http://localhost \
  BROWSER_TENANT_URL=http://browser-e2e.localhost \
  BROWSER_DOCKER_HOST_RULES=false \
  npm run test:browser
```

To rerun only the stateful offline POS gate in the existing isolated stack:

```bash
docker compose --env-file .env.browser -f tests/Browser/compose.yaml \
  exec -T -u sail laravel.test env \
  BROWSER_BASE_URL=http://localhost \
  BROWSER_TENANT_URL=http://browser-e2e.localhost \
  BROWSER_DOCKER_HOST_RULES=false \
  npx playwright test tests/Browser/specs/offline-pos.spec.js \
  --project=desktop
```

To clean fixture data while retaining the isolated containers and MySQL
volume, use the typed confirmation:

```bash
docker compose --env-file .env.browser -f tests/Browser/compose.yaml \
  exec -T laravel.test php artisan browser-fixture cleanup \
  --confirm-cleanup=magjp_browser --no-interaction
```

To remove the entire isolated stack and its named database volume:

```bash
docker compose --env-file .env.browser -f tests/Browser/compose.yaml \
  down --volumes --remove-orphans
```

Do not point `.env.browser` at another host, database, tenant identifier, or
container address. The fixture command rejects any such configuration.
