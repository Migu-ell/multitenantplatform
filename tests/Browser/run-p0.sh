#!/usr/bin/env bash
set -euo pipefail

project_root="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
cd "$project_root"
if [[ ! -f .env.browser ]]; then
    echo 'Prepare the isolated browser harness and .env.browser first (tests/Browser/README.md).' >&2
    exit 1
fi
set -a
source .env.browser
set +a
export APP_ENV=browser SAIL_FILES=tests/Browser/compose.yaml

if [[ ! "$BROWSER_COMPOSE_PROJECT" =~ ^magjp(-[a-z0-9]+)*-browser$ \
    || "$BROWSER_MYSQL_VOLUME" != "${BROWSER_COMPOSE_PROJECT}-mysql" ]]; then
    echo 'P0 checks require the isolated browser project and matching MySQL volume.' >&2
    exit 1
fi

./vendor/bin/sail npm run build
./vendor/bin/sail artisan browser-fixture prepare --no-interaction
./vendor/bin/sail exec -T -u sail laravel.test env \
    BROWSER_BASE_URL=http://localhost BROWSER_TENANT_URL=http://browser-e2e.localhost \
    BROWSER_DOCKER_HOST_RULES=false \
    npx playwright test tests/Browser/specs/offline-pos.spec.js --project=desktop

# PHPUnit defaults must override the browser container's injected environment.
./vendor/bin/sail exec -T mysql sh -c \
    'MYSQL_PWD="$MYSQL_ROOT_PASSWORD" mysql -uroot --execute="CREATE DATABASE IF NOT EXISTS testing CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"'
test_environment=(
    APP_ENV=testing SESSION_DRIVER=array SESSION_CONNECTION=central
    CACHE_STORE=array QUEUE_CONNECTION=sync
    TENANCY_DATABASE_PREFIX=testing_ DB_DATABASE=testing
    CENTRAL_DB_DATABASE=testing LEGACY_COPY_SOURCE_DB_DATABASE=testing
)
./vendor/bin/sail exec -T laravel.test env "${test_environment[@]}" \
    ./vendor/bin/pest tests/Feature/Tenancy/OfflineSaleSyncTest.php \
    tests/Feature/Tenancy/OfflineSaleTimestampTest.php \
    tests/Feature/Tenancy/ShopAdminDashboardSnapshotTest.php \
    tests/Feature/Tenancy/OfflineSaleMigrationTest.php \
    tests/Feature/Tenancy/LedgerPreservationTest.php \
    tests/Feature/Tenancy/SaleConcurrencyTest.php tests/Feature/Auth/AuthenticationTest.php \
    tests/Feature/Tenancy/ForecastAvailabilityTest.php
./vendor/bin/sail exec -T laravel.test env "${test_environment[@]}" \
    ./vendor/bin/pest tests/Feature/Tenancy/InventoryImportWizardTest.php \
    tests/Feature/Tenancy/MultiDatabaseSecurityTest.php \
    tests/Feature/Tenancy/TenantAssetDeliveryTest.php \
    tests/Feature/Tenancy/TenantDomainEligibilityTest.php \
    --filter='tenant cannot download another tenant import report|tenant domains select different databases|tenant auth rejects|tenant pages use the shared Vite|session cookies are host-only'

