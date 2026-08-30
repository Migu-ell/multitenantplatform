<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Actions\Tenancy\CopyLegacyTenantData;
use App\Exceptions\TenantProvisioningException;
use App\Models\Tenant;
use App\Tenancy\LegacyCopySourceBarrier;
use App\Tenancy\MySqlTenantProvisioningLock;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Throwable;

final class CopyCentralTenantData extends Command
{
    protected $signature = 'tenancy:copy-central-data
                            {--tenant=* : Tenant IDs to copy}
                            {--all : Copy every central tenant}
                            {--dry-run : Validate an existing bound copy without writing}
                            {--resume : Resume and verify an interrupted copy}
                            {--force : Reset destination data for the same failed/current copy token}
                            {--chunk=500 : Rows copied per transaction (1-5000)}';

    protected $description = 'Safely copy frozen legacy central tenant data into database-per-tenant storage';

    public function __construct(
        private readonly CopyLegacyTenantData $copyAction,
        private readonly LegacyCopySourceBarrier $sourceBarrier,
        private readonly MySqlTenantProvisioningLock $lifecycleLock,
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
                'SOURCE FREEZE REQUIRED: Laravel maintenance mode is not active, so the copy was refused.',
            );
            $this->line(
                'Runbook: stop old web writers, every queue worker, and scheduler; block legacy-table DML; '
                .'run php artisan down; copy and verify; then restore services.',
            );

            return self::FAILURE;
        }

        if (! $this->option('dry-run')) {
            $this->components->warn(
                'A consistent snapshot is not a writer freeze. Keep old web, workers, scheduler, '
                .'and legacy-table DML stopped until final verification completes.',
            );
        }

        $tenants = $this->selectedTenants();
        if ($tenants === null) {
            return self::INVALID;
        }

        if ($this->option('dry-run')) {
            return $this->executeCopies($tenants);
        }

        try {
            return $this->sourceBarrier->run(
                fn (): int => $this->lifecycleLock->withGlobalLock(
                    fn (): int => $this->executeCopies($tenants, true),
                ),
            );
        } catch (Throwable) {
            $this->components->error(
                'SOURCE FREEZE FAILED: the legacy-table read barrier could not be held.',
            );

            return self::FAILURE;
        }
    }

    /** @param Collection<int, Tenant> $tenants */
    private function executeCopies(Collection $tenants, bool $globalLockHeld = false): int
    {
        try {
            $this->copyAction->assertGlobalPreconditions();
        } catch (TenantProvisioningException $exception) {
            $this->components->error('Global ownership preflight failed: '.$exception->errorCode->safeMessage());

            return self::FAILURE;
        } catch (Throwable) {
            $this->components->error('Global ownership preflight failed safely.');

            return self::FAILURE;
        }

        $failed = false;
        foreach ($tenants as $tenant) {
            try {
                if ($this->option('dry-run')) {
                    $snapshot = $this->copyAction->dryRun($tenant);
                    $this->components->info(
                        "VERIFIED: tenant [{$tenant->getTenantKey()}] lifecycle, marker, migrations, "
                        .'source baseline, and destination schema passed dry-run; no writes were made.',
                    );
                    $this->table(
                        ['Table', 'Source rows'],
                        collect($snapshot['counts'])
                            ->map(fn (int $count, string $table): array => [$table, $count])
                            ->values()
                            ->all(),
                    );
                } else {
                    if ($globalLockHeld) {
                        $this->copyAction->copyWhileGlobalLockHeld(
                            $tenant,
                            (int) $this->option('chunk'),
                            (bool) $this->option('resume'),
                            (bool) $this->option('force'),
                        );
                    } else {
                        $this->copyAction->copy(
                            $tenant,
                            (int) $this->option('chunk'),
                            (bool) $this->option('resume'),
                            (bool) $this->option('force'),
                        );
                    }
                    $this->components->info(
                        "Tenant [{$tenant->getTenantKey()}] copy completed and verified.",
                    );
                }
            } catch (TenantProvisioningException $exception) {
                $failed = true;
                $this->components->error(
                    "Tenant [{$tenant->getTenantKey()}] failed: ".$exception->errorCode->safeMessage(),
                );
            } catch (Throwable) {
                $failed = true;
                $this->components->error(
                    "Tenant [{$tenant->getTenantKey()}] failed safely.",
                );
            }
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }

    private function validateOptions(): ?string
    {
        $tenantIds = array_values(array_unique(array_filter(
            array_map('strval', (array) $this->option('tenant')),
            fn (string $id): bool => $id !== '',
        )));
        $all = (bool) $this->option('all');
        $chunk = filter_var($this->option('chunk'), FILTER_VALIDATE_INT);

        if (($tenantIds === [] && ! $all) || ($tenantIds !== [] && $all)) {
            return 'Choose exactly one selection mode: --tenant=<id> (repeatable) or --all.';
        }

        if ($this->option('resume') && $this->option('force')) {
            return '--resume and --force are mutually exclusive.';
        }

        if ($this->option('dry-run') && ($this->option('resume') || $this->option('force'))) {
            return '--dry-run cannot be combined with --resume or --force.';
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
        $requested = array_values(array_unique(array_map(
            'strval',
            (array) $this->option('tenant'),
        )));

        if (! $this->option('all')) {
            $query->whereIn('id', $requested);
        }

        /** @var Collection<int, Tenant> $tenants */
        $tenants = $query->get();

        if (! $this->option('all')) {
            $found = $tenants
                ->map(fn (Tenant $tenant): string => (string) $tenant->getTenantKey())
                ->all();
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
}
