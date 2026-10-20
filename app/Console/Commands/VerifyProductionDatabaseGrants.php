<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

final class VerifyProductionDatabaseGrants extends Command
{
    protected $signature = 'production:verify-database-grants
                            {--profile=runtime : runtime, provisioning, cutover, deployer, or tenant_migrator}';

    protected $description = 'Fail unless this service has its exact production database privilege boundary';

    public function handle(): int
    {
        if (! app()->isProduction()) {
            $this->components->error('Grant verification is restricted to production.');

            return self::FAILURE;
        }

        try {
            match ((string) $this->option('profile')) {
                'runtime' => $this->verifyRuntime(),
                'provisioning' => $this->verifyProvisioning(),
                'cutover' => $this->verifyCutover(),
                'deployer' => $this->verifyDeployer(),
                'tenant_migrator' => $this->verifyTenantMigrator(),
                default => throw new RuntimeException('Unknown grant verification profile.'),
            };
        } catch (Throwable $exception) {
            report($exception);
            $this->components->error('Database privilege boundary verification failed.');

            return self::FAILURE;
        }

        $this->components->info('Database privilege boundary verified.');

        return self::SUCCESS;
    }

    private function verifyRuntime(): void
    {
        $grants = $this->grants(DB::connection('central'));
        $this->assertAccount($grants, 'central_web');
        foreach (['users', 'tenants', 'domains', 'tenant_provisioning_attempts', 'tenant_database_credentials', 'tenant_data_copies', 'tenant_schema_deployments', 'jobs', 'failed_jobs'] as $table) {
            $this->assertMatches($grants, "/`central`\\.`{$table}`/");
        }
        $this->assertMatches($grants, '/GRANT [^\n]*\bUPDATE \([^\)\n]*`ui_theme`[^\)\n]*\) ON `central`\.`users`/');
        $this->assertMatches($grants, '/GRANT SELECT ON `central`\.`tenant_cutover_evidences`/');
        $this->assertMatches($grants, '/GRANT SELECT, INSERT ON `central`\.`tenant_activity_logs`/');
        $this->assertNotMatches($grants, '/GRANT .*\b(?:UPDATE|DELETE)\b.*`central`\.`tenant_activity_logs`/');
        $this->assertNotMatches(
            $grants,
            '/GRANT .*\b(?:INSERT|UPDATE|DELETE)\b.*`central`\.`tenant_cutover_evidences`/',
        );
        $this->assertNotMatches(
            $grants,
            '/GRANT .*\b(?:CREATE|ALTER|DROP|CREATE USER|PROCESS|CONNECTION_ADMIN)\b/',
        );
        $this->assertNotMatches($grants, '/GRANT (?!USAGE).+ ON \*\.\*|ON `central`\.\*/');
    }

    private function verifyProvisioning(): void
    {
        $central = $this->grants(DB::connection('central'));
        $this->assertAccount($central, 'central_provisioning');
        foreach (['tenants', 'domains', 'tenant_provisioning_attempts', 'tenant_database_credentials', 'tenant_schema_deployments', 'tenant_cutover_evidences', 'jobs', 'failed_jobs'] as $table) {
            $this->assertMatches($central, "/`central`\\.`{$table}`/");
        }
        $this->assertNotMatches($central, '/GRANT (?!USAGE).+ ON \*\.\*|ON `central`\.\*/');
        $this->assertNotMatches(
            $central,
            '/`central`\.`(?:products|customers|sales|sale_items|repair_jobs|stock_logs)`/',
        );

        $this->verifyProvisionerAccount();
        $this->verifyMigratorAccount();
        $this->verifyLifecycleLock();
    }

    private function verifyCutover(): void
    {
        $grants = $this->grants(DB::connection('central'));
        $this->assertAccount($grants, 'central_cutover');
        $this->assertMatches(
            $grants,
            '/GRANT SELECT, INSERT ON `central`\.`tenant_cutover_evidences`/',
        );
        $this->assertNotMatches(
            $grants,
            '/GRANT .*\b(?:UPDATE|DELETE)\b.*`central`\.`tenant_cutover_evidences`/',
        );
        $source = $this->grants(DB::connection('legacy_copy_source'));
        $this->assertAccount($source, 'legacy_copy_reader');
        $this->assertMatches($source, '/GRANT LOCK TABLES ON `central`\.\*/');
        $this->assertNotMatches($source, '/\b(?:INSERT|UPDATE|DELETE|CREATE|ALTER|DROP)\b/');
        $this->verifyProvisionerAccount();
        $this->verifyMigratorAccount();
        $this->verifyLifecycleLock();
    }

    private function verifyDeployer(): void
    {
        $grants = $this->grants(DB::connection('central'));
        $this->assertAccount($grants, 'central_deployer');
        $this->assertMatches($grants, '/\bCREATE\b.*ON `central`\.\*/');
        $this->assertNotMatches($grants, '/CREATE USER|PROCESS|CONNECTION_ADMIN/');
    }

    private function verifyTenantMigrator(): void
    {
        $this->verifyMigratorAccount();
        $this->verifyLifecycleLock();
    }

    private function verifyProvisionerAccount(): void
    {
        $grants = $this->grants(DB::connection('tenant_provisioner'));
        $this->assertAccount($grants, 'tenant_provisioner');
        $this->assertMatches($grants, '/CREATE USER/');
        $this->assertNotMatches($grants, '/`central`|PROCESS|CONNECTION_ADMIN/');

        $reaper = $this->grants(DB::connection('tenant_session_reaper'));
        $this->assertReaperGrants($reaper);
    }

    private function assertReaperGrants(string $grants): void
    {
        $found = [];

        foreach (explode("\n", $grants) as $grant) {
            if (preg_match('/\AGRANT (.+?) ON (\S+) TO `tenant_session_reaper`@`[^`]+`\z/D', $grant, $matches) !== 1
                || $matches[2] !== '*.*'
            ) {
                throw new RuntimeException('Reaper account has an unexpected grant scope or identity.');
            }

            foreach (explode(', ', $matches[1]) as $privilege) {
                if (! in_array($privilege, ['USAGE', 'PROCESS', 'CONNECTION_ADMIN'], true)
                    || isset($found[$privilege])
                ) {
                    throw new RuntimeException('Reaper account has an unexpected privilege.');
                }

                $found[$privilege] = true;
            }
        }

        if (! isset($found['PROCESS'], $found['CONNECTION_ADMIN'])) {
            throw new RuntimeException('Required reaper privilege is absent.');
        }
    }

    private function verifyMigratorAccount(): void
    {
        $grants = $this->grants(DB::connection('tenant_migration'));
        $this->assertAccount($grants, 'tenant_migrator');
        $this->assertMatches($grants, '/\bCREATE\b.*`tenant\\\\_%`\.\*/');
        $this->assertNotMatches($grants, '/`central`|CREATE USER|CONNECTION_ADMIN/');
    }

    private function verifyLifecycleLock(): void
    {
        $grants = $this->grants(DB::connection('tenant_lifecycle_lock'));
        $this->assertAccount($grants, 'lifecycle_lock');
        $this->assertMatches($grants, '/GRANT USAGE ON \*\.\*/');
        $this->assertNotMatches($grants, '/\b(?:SELECT|INSERT|UPDATE|DELETE|CREATE|ALTER|DROP)\b/');
    }

    private function grants(ConnectionInterface $connection): string
    {
        $rows = $connection->select('SHOW GRANTS FOR CURRENT_USER');

        if ($rows === []) {
            throw new RuntimeException('Current account has no grant record.');
        }

        $grants = implode("\n", array_map(
            static fn (object $row): string => (string) array_values((array) $row)[0],
            $rows,
        ));

        return str_replace('\\\\', '\\', $grants);
    }

    private function assertAccount(string $grants, string $expected): void
    {
        $this->assertMatches($grants, "/TO `{$expected}`@/");
    }

    private function assertMatches(string $grants, string $pattern): void
    {
        if (preg_match($pattern, $grants) !== 1) {
            throw new RuntimeException('Required database privilege is absent.');
        }
    }

    private function assertNotMatches(string $grants, string $pattern): void
    {
        if (preg_match($pattern, $grants) === 1) {
            throw new RuntimeException('Forbidden database privilege is present.');
        }
    }
}
