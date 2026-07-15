<?php

namespace App\Console\Commands;

use App\Models\Tenant;
use App\Models\TenantDataCopy;
use App\Services\Tenancy\TenantCopyManifest;
use App\Services\Tenancy\TenantCopyPreflight;
use App\Services\Tenancy\TenantCopyVerifier;
use App\Services\Tenancy\TenantDataCopier;
use Illuminate\Console\Command;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use Stancl\Tenancy\Database\DatabaseManager;
use Stancl\Tenancy\Jobs\CreateDatabase;
use Throwable;

class CopyCentralTenantData extends Command
{
    protected $signature = 'tenancy:copy-central-data
                            {--tenant=* : Tenant IDs to copy}
                            {--all : Copy every central tenant}
                            {--dry-run : Validate and report without provisioning or writing}
                            {--resume : Resume and verify an interrupted copy}
                            {--force : Clear manifest destination tables and start a new attempt}
                            {--chunk=500 : Rows copied per transaction (1-5000)}';

    protected $description = 'Safely copy legacy central tenant data into database-per-tenant storage';

    public function __construct(
        private readonly TenantCopyManifest $manifest,
        private readonly TenantCopyPreflight $preflight,
        private readonly TenantDataCopier $copier,
        private readonly TenantCopyVerifier $verifier,
        private readonly DatabaseManager $databaseManager,
    ) {
        parent::__construct();
    }

    public function handle(): int
    {
        $validation = $this->validateOptions();

        if ($validation !== null) {
            $this->components->error($validation);

            return self::INVALID;
        }

        if (! $this->option('dry-run') && ! app()->isDownForMaintenance()) {
            $this->components->error(
                'SOURCE FREEZE REQUIRED: Laravel maintenance mode is not active, so the copy was refused.'
            );
            $this->line(
                'Runbook: php artisan down; stop every queue worker and scheduler process; run this command; '
                .'verify completion; then restart workers and run php artisan up.'
            );

            return self::FAILURE;
        }

        if (! $this->option('dry-run')) {
            $this->components->warn(
                'Source freeze active. Keep all queue workers and scheduler processes stopped until every copy verifies.'
            );
        }

        $tenants = $this->selectedTenants();

        if ($tenants === null) {
            return self::INVALID;
        }

        $failed = false;

        foreach ($tenants as $tenant) {
            try {
                $this->copyTenant($tenant, (int) $this->option('chunk'));
            } catch (Throwable $exception) {
                $failed = true;
                $this->components->error("Tenant [{$tenant->getTenantKey()}] failed: ".$this->safeError($exception));
            }
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }

    private function validateOptions(): ?string
    {
        $tenantIds = array_values(array_unique(array_filter(
            array_map('strval', (array) $this->option('tenant')),
            fn (string $id): bool => $id !== ''
        )));
        $all = (bool) $this->option('all');
        $chunk = filter_var($this->option('chunk'), FILTER_VALIDATE_INT);

        if (($tenantIds === [] && ! $all) || ($tenantIds !== [] && $all)) {
            return 'Choose exactly one selection mode: --tenant=<id> (repeatable) or --all.';
        }

        if ($this->option('resume') && $this->option('force')) {
            return '--resume and --force are mutually exclusive.';
        }

        if ($chunk === false || $chunk < 1 || $chunk > 5000) {
            return '--chunk must be an integer from 1 through 5000.';
        }

        return null;
    }

    /** @return Collection<int, Tenant>|null */
    private function selectedTenants(): ?Collection
    {
        $query = Tenant::query()->orderBy('id');

        if (! $this->option('all')) {
            $tenantIds = array_values(array_unique(array_map('strval', (array) $this->option('tenant'))));
            $query->whereIn('id', $tenantIds);
        }

        /** @var Collection<int, Tenant> $tenants */
        $tenants = $query->get();

        if (! $this->option('all')) {
            $requested = array_values(array_unique(array_map('strval', (array) $this->option('tenant'))));
            $found = $tenants->map(fn (Tenant $tenant): string => (string) $tenant->getTenantKey())->all();
            $missing = array_values(array_diff($requested, $found));

            if ($missing !== []) {
                $this->components->error('Unknown tenant ID(s): '.implode(', ', $missing));

                return null;
            }
        }

        if ($tenants->isEmpty()) {
            $this->components->warn('No tenants matched the selection.');
        }

        return $tenants;
    }

    private function copyTenant(Tenant $tenant, int $chunkSize): void
    {
        $tenantId = (string) $tenant->getTenantKey();
        $lockName = 'tenant-copy:'.substr(hash('sha256', $tenantId), 0, 52);
        $copy = null;
        $locked = false;

        try {
            $this->acquireLock($lockName);
            $locked = true;

            $source = $this->preflight->inspectSource($tenantId);

            if ($this->option('dry-run')) {
                $this->dryRun($tenant, $source['counts']);

                return;
            }

            $copy = $this->prepareState($tenant);
            $this->provisionDestination($tenant);
            tenancy()->initialize($tenant);
            $this->assertExplicitDestination($tenant);
            $this->preflight->inspectTarget();
            $schemaFingerprint = $this->preflight->schemaFingerprint();

            if ($this->option('resume')) {
                if (! hash_equals($schemaFingerprint, $copy->schema_version)) {
                    throw new RuntimeException(
                        'The source or destination schema changed since the checkpoint; use --force after investigation.'
                    );
                }
            } else {
                $copy->forceFill(['schema_version' => $schemaFingerprint])->save();
            }

            if ($this->option('force')) {
                $this->copier->clearTarget();
            } elseif ($this->option('resume')) {
                $this->verifier->verifyCheckpoint($copy, $tenantId);
            } elseif ($this->copier->targetContainsData()) {
                throw new RuntimeException('Destination contains data; use --resume or --force after investigation.');
            }

            $copy->forceFill([
                'status' => 'running',
                'source_counts' => $source['counts'],
                'source_checksums' => $source['checksums'],
                'started_at' => now(),
                'verified_at' => null,
                'completed_at' => null,
                'failed_at' => null,
                'error' => null,
            ])->save();

            $this->copier->copy($copy, $tenantId, $chunkSize);
            $verification = $this->verifier->verify($tenantId);

            $copy->forceFill([
                'status' => 'verified',
                'source_counts' => $verification['source_counts'],
                'target_counts' => $verification['target_counts'],
                'source_checksums' => $verification['source_checksums'],
                'target_checksums' => $verification['target_checksums'],
                'verified_at' => now(),
            ])->save();

            $copy->forceFill([
                'status' => 'completed',
                'completed_at' => now(),
            ])->save();

            $this->components->info("Tenant [{$tenantId}] copy completed and verified.");
        } catch (Throwable $exception) {
            if ($copy !== null && $copy->exists) {
                $copy->forceFill([
                    'status' => 'failed',
                    'failed_at' => now(),
                    'error' => $this->safeError($exception),
                ])->save();
            }

            throw $exception;
        } finally {
            if (tenancy()->initialized) {
                tenancy()->end();
            }

            if ($locked) {
                $this->releaseLock($lockName);
            }
        }
    }

    /** @param array<string, int> $counts */
    private function dryRun(Tenant $tenant, array $counts): void
    {
        $this->preflight->assertDestinationDatabaseExistsForDryRun($tenant);

        tenancy()->initialize($tenant);
        $this->assertExplicitDestination($tenant);
        $this->preflight->inspectTarget();
        $this->preflight->schemaFingerprint();
        tenancy()->end();

        $this->components->info(
            "VERIFIED: tenant [{$tenant->getTenantKey()}] source and destination schemas passed dry-run; no writes were made."
        );
        $this->table(
            ['Table', 'Source rows'],
            collect($counts)->map(fn (int $count, string $table): array => [$table, $count])->values()->all()
        );
    }

    private function prepareState(Tenant $tenant): TenantDataCopy
    {
        $tenantId = (string) $tenant->getTenantKey();
        $existing = TenantDataCopy::query()->where('tenant_id', $tenantId)->first();

        if ($this->option('resume')) {
            if ($existing === null) {
                throw new RuntimeException('No prior copy checkpoint exists to resume.');
            }

            if ($existing->status === 'completed') {
                throw new RuntimeException('This tenant copy is already completed; use --force to recopy it.');
            }

            if (! hash_equals($tenant->database()->getName(), $existing->target_database)) {
                throw new RuntimeException(
                    'The target database changed since the checkpoint; use --force after investigation.'
                );
            }

            $existing->forceFill(['attempt' => $existing->attempt + 1])->save();

            return $existing;
        }

        if ($existing !== null && ! $this->option('force')) {
            throw new RuntimeException('A copy state already exists; use --resume or --force.');
        }

        $values = [
            'run_uuid' => (string) Str::uuid(),
            'target_database' => $tenant->database()->getName(),
            'schema_version' => $this->manifest->schemaVersion(),
            'status' => 'pending',
            'attempt' => ($existing?->attempt ?? 0) + 1,
            'current_table' => null,
            'last_source_id' => null,
            'progress' => [],
            'source_counts' => [],
            'target_counts' => [],
            'source_checksums' => [],
            'target_checksums' => [],
            'started_at' => null,
            'verified_at' => null,
            'completed_at' => null,
            'failed_at' => null,
            'error' => null,
        ];

        if ($existing !== null) {
            $existing->forceFill($values)->save();

            return $existing;
        }

        return TenantDataCopy::query()->create(['tenant_id' => $tenantId] + $values);
    }

    private function provisionDestination(Tenant $tenant): void
    {
        $database = $tenant->database();
        $manager = $database->manager();
        $databaseName = $database->getName();

        if (! $manager->databaseExists($databaseName)) {
            (new CreateDatabase($tenant))->handle($this->databaseManager);
        }

        $exitCode = Artisan::call('tenants:migrate', [
            '--tenants' => [$tenant->getTenantKey()],
            '--force' => true,
        ]);

        if ($exitCode !== self::SUCCESS) {
            throw new RuntimeException('Tenant destination migrations failed.');
        }
    }

    private function assertExplicitDestination(Tenant $tenant): void
    {
        $expected = $tenant->database()->getName();
        $actual = DB::connection('tenant')->getDatabaseName();

        if (! hash_equals($expected, $actual)) {
            throw new RuntimeException('The runtime tenant connection does not match the selected destination.');
        }
    }

    private function acquireLock(string $name): void
    {
        $connection = DB::connection('central');

        if ($connection->getDriverName() !== 'mysql') {
            throw new RuntimeException('Central tenant copies require MySQL advisory locks.');
        }

        $result = $connection->selectOne('SELECT GET_LOCK(?, 0) AS acquired', [$name]);

        if ((int) ($result->acquired ?? 0) !== 1) {
            throw new RuntimeException('Another copy is already running for this tenant.');
        }
    }

    private function releaseLock(string $name): void
    {
        try {
            DB::connection('central')->selectOne('SELECT RELEASE_LOCK(?) AS released', [$name]);
        } catch (Throwable) {
            // The server releases session locks when the connection closes.
        }
    }

    private function safeError(Throwable $exception): string
    {
        if ($exception instanceof QueryException || $exception instanceof \PDOException) {
            $sqlState = preg_match('/^[A-Z0-9]{5}$/', (string) $exception->getCode()) === 1
                ? ' (SQLSTATE '.$exception->getCode().')'
                : '';

            return 'A database operation failed'.$sqlState.'; query values were suppressed.';
        }

        $message = $exception->getMessage();
        $secrets = [
            config('database.connections.central.password'),
            config('database.connections.tenant_template.password'),
            config('database.connections.central.url'),
            config('database.connections.tenant_template.url'),
        ];

        foreach (array_filter($secrets, fn (mixed $secret): bool => is_string($secret) && $secret !== '') as $secret) {
            $message = str_replace($secret, '[REDACTED]', $message);
        }

        return Str::limit(preg_replace('/[\r\n\t]+/', ' ', $message) ?: 'Tenant copy failed.', 1000);
    }
}
