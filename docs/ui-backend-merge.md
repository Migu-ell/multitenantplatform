# Blade UI and backend merge

This worktree is based on `pos-pwa-test` at `35fc2b0`. Its Blade presentation follows the older `mobile-app-v2` UI at `dec4367`: landing and auth, tenant dashboards and forms, staff, inventory, repairs, sales/POS, import, and platform administration. Native/mobile application code was not imported. The backend controllers, routes, database schema, and API contracts remain on the `pos-pwa-test` base.

## Compatibility work

- Restored the earlier Blade view set, shared components, and visual styles while retaining tenant PWA and offline POS hooks, provisioning and dashboard polling, runtime metadata, role guards, and current form fields.
- Bound the shop dashboard's recent repairs card to the backend's `dashboardSnapshot.data.recent_repairs` feed, so it renders and refreshes without an undefined `$recentRepairJobs` variable.
- Kept the desktop POS cart and checkout within the visible page height at 1440 × 900. POS still requires a viewport at least 1024 px wide; smaller widths show its existing desktop requirement message.
- Restored a mobile navigation toggle in the platform layout when its full header is hidden. Fixed Alpine provisioning expressions in the tenant index and detail views so live status updates run without browser syntax errors.
- Updated browser selectors for the restored product and logout labels, isolated the logout test session, and adjusted POS button contrast.

## Reproduce checks

Run from this worktree. `.env.browser` is the ignored isolated `magjp-merge-browser` configuration on port `18084`, subnet `172.30.34.0/24`, and its own named MySQL volume. Do not point it at another database or stack. PHP, Composer, Artisan, and Node project commands use Sail.

```bash
docker compose --env-file .env.browser -f tests/Browser/compose.yaml up -d --wait
set -a; source .env.browser; set +a
export SAIL_FILES=tests/Browser/compose.yaml
./vendor/bin/sail npm run build
./vendor/bin/sail artisan view:cache
./vendor/bin/sail artisan browser-fixture prepare --no-interaction
./vendor/bin/sail exec -T -u sail laravel.test env \
  BROWSER_BASE_URL=http://localhost \
  BROWSER_TENANT_URL=http://browser-e2e.localhost \
  BROWSER_DOCKER_HOST_RULES=false \
  npx playwright test tests/Browser/specs/offline-pos.spec.js \
  tests/Browser/specs/pos.spec.js tests/Browser/specs/inventory-import.spec.js \
  --project=desktop
./vendor/bin/sail exec -T -u sail laravel.test env \
  BROWSER_BASE_URL=http://localhost \
  BROWSER_TENANT_URL=http://browser-e2e.localhost \
  BROWSER_DOCKER_HOST_RULES=false \
  node storage/framework/testing/route-smoke.mjs \
  > storage/framework/testing/route-smoke.log 2>&1
```

The route smoke script is an ignored local verification artifact at `storage/framework/testing/route-smoke.mjs`. It checks 60 route/viewport combinations at 1440 × 900 and 390 × 900: platform and role dashboards, tenant list/create/detail/edit, inventory, customers, staff, repairs, sales/POS, profile, settings, analytics, and import. It flags non-2xx navigation, browser page or console errors, HTTP 500 responses, document horizontal overflow, missing recent dashboard data, a clipped POS submit button, and a mobile platform menu that cannot open and close. Its captured screenshots are in `storage/framework/testing/ui-merge-screenshots/` (`landing`, `tenants`, `staff`, and `pos`, each at desktop and 390 px).

## Results

- Sail Vite build and Blade view cache: passed.
- Focused PHP feature checks: 32 passed, 1 failed initially because the local test environment lacked a tenant connection. After setting `.env.testing` to `SESSION_DRIVER=array`, the previously failing wizard authentication sequence passed separately (2 tests, 12 assertions). Original log: `storage/framework/testing/focused-feature.log`.
- Focused desktop browser gate: 17 passed, 1 skipped, 1 HTTP 429 in the last combined run. The one skipped test is the explicitly scoped CESSNET adapter case. The import upload limit is 2/hour and 5/day and persists in the isolated Redis cache across fixture resets; after `./vendor/bin/sail artisan cache:clear` on **this isolated stack** and a fresh fixture, the remaining import workflow passed in a single targeted run. Combined evidence: 18 passed, 1 skipped across the final combined and targeted runs. Playwright artifacts are in `storage/framework/testing/playwright-results/`.
- Corrected route smoke: 60 visited, 0 failures. Results: `storage/framework/testing/route-smoke.log`. The platform tenant index/detail syntax errors found by the first run were repaired and absent in the final run.

The fixture is stateful: sales reduce stock, import creates an SKU, and logout invalidates its own session. Prepare the fixture before a complete gate. For another import run within its limit window, clear only the isolated browser cache with Sail or wait for the limiter to expire.
