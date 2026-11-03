#!/usr/bin/env bash
# Isolated, synthetic Sail regression gate for PRs and main releases.
set -euo pipefail

repo_dir="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$repo_dir"

[[ "${GITHUB_ACTIONS:-}" == true ]] || { echo 'This helper runs only on a fresh GitHub-hosted runner.' >&2; exit 1; }
[[ "${CI:-}" == true && -n "${GITHUB_WORKSPACE:-}" ]] || {
    echo 'Missing GitHub CI workspace identity.' >&2; exit 1;
}
[[ "$(realpath -e -- "$GITHUB_WORKSPACE")" == "$(pwd -P)" ]] || {
    echo 'Refusing a repository outside the GitHub CI workspace.' >&2; exit 1;
}
[[ "${GITHUB_EVENT_NAME:-}" == pull_request || "${GITHUB_EVENT_NAME:-}" == push ]] || {
    echo 'Unexpected CI event.' >&2; exit 1;
}
[[ "${GITHUB_RUN_ID:-}" =~ ^[0-9]{1,20}$ && "${GITHUB_RUN_ATTEMPT:-}" =~ ^[0-9]{1,4}$ ]] || {
    echo 'Missing numeric GitHub run identity.' >&2; exit 1;
}
[[ ! -e .env && ! -e vendor ]] || {
    echo 'Refusing to use an existing environment or vendor tree.' >&2; exit 1;
}

export COMPOSE_PROJECT_NAME="mtp-ci-${GITHUB_RUN_ID}-${GITHUB_RUN_ATTEMPT}"
[[ "$COMPOSE_PROJECT_NAME" =~ ^mtp-ci-[0-9]{1,20}-[0-9]{1,4}$ ]] || exit 1
unset SAIL_FILES COMPOSE_FILE DOCKER_HOST DOCKER_CONTEXT
export APP_PORT=0 VITE_PORT=5173 FORWARD_DB_PORT=0 FORWARD_REDIS_PORT=0
export FORWARD_MAILPIT_PORT=0 FORWARD_MAILPIT_DASHBOARD_PORT=0
export WWWUSER="$(id -u)" WWWGROUP="$(id -g)"

stack_started=false
cleanup() {
    status=$?
    trap - EXIT
    if [[ "$stack_started" == true && -x ./vendor/bin/sail && "$COMPOSE_PROJECT_NAME" =~ ^mtp-ci-[0-9]{1,20}-[0-9]{1,4}$ ]]; then
        ./vendor/bin/sail down -v --remove-orphans || status=1
    fi
    rm -f -- "$repo_dir/.env"
    exit "$status"
}
trap cleanup EXIT

# Values belong only to this disposable Compose project. PHPUnit also forces
# testing/testing_ and checks the exact MySQL host/database before any purge.
app_key="$(python3 -c 'import base64,os; print(base64.b64encode(os.urandom(32)).decode())')"
cat > .env <<EOF
APP_NAME=MAGJP-CI
APP_ENV=testing
APP_KEY=base64:$app_key
APP_DEBUG=false
APP_URL=http://localhost
DB_CONNECTION=central
DB_HOST=mysql
DB_PORT=3306
DB_DATABASE=testing
DB_USERNAME=sail
DB_PASSWORD=password
CENTRAL_DB_DRIVER=mysql
CENTRAL_DB_HOST=mysql
CENTRAL_DB_PORT=3306
CENTRAL_DB_DATABASE=testing
CENTRAL_DB_USERNAME=sail
CENTRAL_DB_PASSWORD=password
TENANCY_DATABASE_PREFIX=testing_
DESTRUCTIVE_TENANCY_TESTS_ALLOWED=true
TENANT_RUNTIME_ACCOUNT_HOST=%
TENANT_RUNTIME_ACCOUNT_REQUIRE_SSL=false
TENANT_RUNTIME_DB_DRIVER=mysql
TENANT_RUNTIME_DB_HOST=mysql
TENANT_RUNTIME_DB_PORT=3306
TENANT_PROVISIONER_DB_DRIVER=mysql
TENANT_PROVISIONER_DB_HOST=mysql
TENANT_PROVISIONER_DB_PORT=3306
TENANT_PROVISIONER_DB_DATABASE=mysql
TENANT_PROVISIONER_DB_USERNAME=root
TENANT_PROVISIONER_DB_PASSWORD=password
TENANT_MIGRATION_DB_DRIVER=mysql
TENANT_MIGRATION_DB_HOST=mysql
TENANT_MIGRATION_DB_PORT=3306
TENANT_MIGRATION_DB_USERNAME=root
TENANT_MIGRATION_DB_PASSWORD=password
TENANT_LIFECYCLE_LOCK_DB_DRIVER=mysql
TENANT_LIFECYCLE_LOCK_DB_HOST=mysql
TENANT_LIFECYCLE_LOCK_DB_PORT=3306
TENANT_LIFECYCLE_LOCK_DB_DATABASE=mysql
TENANT_LIFECYCLE_LOCK_DB_USERNAME=root
TENANT_LIFECYCLE_LOCK_DB_PASSWORD=password
TENANT_CUTOVER_EVIDENCE_CURRENT_KEY_ID=test-v1
TENANT_CUTOVER_EVIDENCE_CURRENT_KEY=dGVzdC1vbmx5LWN1dG92ZXItZXZpZGVuY2Uta2V5LTMyLWJ5dGVzLW1pbmltdW0=
QUEUE_CONNECTION=sync
CACHE_STORE=array
REDIS_HOST=redis
REDIS_PORT=6379
SESSION_DRIVER=array
MAIL_MAILER=array
EOF

# Laravel's documented existing-project bootstrap when vendor/Sail is absent.
# php85-composer is not published; php84 only materializes vendor without
# scripts, then the actual PHP 8.5 Sail runtime verifies the lock and runs them.
docker run --rm -u "$(id -u):$(id -g)" -v "$repo_dir:/var/www/html" \
    -w /var/www/html -e COMPOSER_HOME=/tmp/composer \
    laravelsail/php84-composer@sha256:a2716e93e577c80bca7551126056446c1e06cb141af652ee6932537158108400 \
    composer install --ignore-platform-reqs --no-scripts --no-interaction --prefer-dist --no-progress

[[ -x ./vendor/bin/sail ]] || { echo 'Sail bootstrap failed.' >&2; exit 1; }
stack_started=true
./vendor/bin/sail up -d --build
./vendor/bin/sail composer install --no-interaction --prefer-dist --no-progress

mysql_ready=false
for ((attempt = 0; attempt < 90; attempt++)); do
    if ./vendor/bin/sail exec -T -e MYSQL_PWD=password mysql \
        mysql --protocol=tcp -h127.0.0.1 -usail testing --silent -N \
        -e 'SELECT 1' >/dev/null 2>&1; then
        mysql_ready=true
        break
    fi
    sleep 2
done
[[ "$mysql_ready" == true ]] || { echo 'Synthetic MySQL did not become healthy.' >&2; exit 1; }

./vendor/bin/sail npm ci --no-audit --no-fund
./vendor/bin/sail npm run build
./vendor/bin/sail node --test tests/Browser/support/verify-workspace-ux.mjs
./vendor/bin/sail node --test tests/Browser/support/verify-offline-sales-export.mjs
./vendor/bin/sail node --test tests/Browser/support/verify-tenant-logout.mjs
./vendor/bin/sail node tests/Browser/support/verify-authenticated-page.mjs
./vendor/bin/sail node tests/Browser/support/verify-summary-poller.mjs

for test_file in \
    tests/Feature/Auth/AuthenticationTest.php \
    tests/Feature/Auth/AuthenticatedPageTest.php \
    tests/Feature/Auth/AuthFormFeedbackTest.php \
    tests/Feature/Auth/PasswordResetTest.php \
    tests/Feature/Auth/PasswordUpdateTest.php \
    tests/Feature/Tenancy/PasswordCodeWorkflowTest.php \
    tests/Feature/Tenancy/PasswordCodeCommitFailureTest.php \
    tests/Feature/Tenancy/PasswordCodeDeliveryFailureTest.php \
    tests/Feature/Tenancy/PasswordCodeTransportTest.php \
    tests/Feature/Tenancy/TenantPageSummaryTest.php \
    tests/Feature/Tenancy/OfflineSaleTimestampTest.php \
    tests/Feature/Tenancy/OfflineSaleSyncTest.php \
    tests/Feature/Tenancy/PilotRoleWorkflowTest.php \
    tests/Feature/Tenancy/ProductFormTest.php \
    tests/Feature/LegalPagesTest.php \
    tests/Feature/TermsAcceptanceTest.php \
    tests/Feature/Tenancy/LegalNavigationTest.php \
    tests/Feature/Tenancy/ReorderPointAlertsTest.php \
    tests/Feature/Tenancy/RepairCustomerContactEditTest.php \
    tests/Feature/HciPresentationTest.php \
    tests/Feature/MobileTextCleanupTest.php \
    tests/Feature/SalesReceiptPresentationTest.php \
    tests/Feature/SalesTransactionDetailsPresentationTest.php \
    tests/Feature/SuperAdmin/DashboardPresentationTest.php \
    tests/Feature/SuperAdmin/TenantManagementTest.php \
    tests/Feature/SuperAdmin/TenantContactNumberTest.php \
    tests/Feature/AccountChromeTest.php \
    tests/Feature/ProfileTest.php \
    tests/Feature/Tenancy/StaffProfilePermissionsTest.php \
    tests/Feature/Tenancy/StaffPasswordPolicyTest.php \
    tests/Feature/Tenancy/AccountNavigationFeedbackTest.php \
    tests/Feature/Tenancy/StaffIdentityRepairIntakeTest.php \
    tests/Feature/SuperAdmin/TenantLifecycleTest.php \
    tests/Feature/SuperAdmin/TenantAccessPresentationTest.php \
    tests/Feature/SuperAdmin/TenantReportTest.php \
    tests/Feature/Tenancy/HciDashboardLinksTest.php \
    tests/Feature/Tenancy/MobileWorkspaceTest.php \
    tests/Feature/Tenancy/PosAmountPaidInputTest.php \
    tests/Feature/Tenancy/RuntimeDatabaseBootstrapperTest.php \
    tests/Feature/Tenancy/SalesSearchTest.php \
    tests/Feature/Tenancy/SalesTransactionDetailsTest.php \
    tests/Feature/Tenancy/SaleReceiptTest.php \
    tests/Feature/Tenancy/SaleReceiptPdfTest.php \
    tests/Feature/Tenancy/QuotationPdfTest.php \
    tests/Feature/Tenancy/QuotationWorkflowTest.php \
    tests/Feature/Tenancy/ForecastWorkflowTest.php \
    tests/Feature/Tenancy/ForecastAvailabilityTest.php \
    tests/Feature/JobBatchRetirementTest.php \
    tests/Feature/SqlCacheRetirementTest.php \
    tests/Feature/Tenancy/PackageRetirementMigrationTest.php \
    tests/Feature/Tenancy/RepairItemRetirementMigrationTest.php \
    tests/Feature/Tenancy/LegacyProductMappingRetirementMigrationTest.php \
    tests/Feature/Tenancy/TenantPasswordTokenRetirementMigrationTest.php \
    tests/Feature/Tenancy/ArchiveRetirementMigrationTest.php \
    tests/Feature/Tenancy/DeployTenantSchemaCommandTest.php \
    tests/Feature/Tenancy/TenantSchemaAttestationPrivilegeTest.php; do
    ./vendor/bin/sail test "$test_file" --compact
done
