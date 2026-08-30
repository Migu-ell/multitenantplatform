<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Actions\Tenancy\DeployTenantSchema as DeployTenantSchemaAction;
use App\Exceptions\TenantProvisioningException;
use App\Models\Tenant;
use App\Tenancy\MySqlTenantProvisioningLock;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Throwable;

final class DeployTenantSchema extends Command
{
    protected $signature = 'tenancy:deploy-schema
                            {--tenant=* : Tenant IDs to migrate, verify, and attest}
                            {--all : Deploy the schema to every registered tenant}';

    protected $description = 'Migrate, verify, and attest tenant schemas with the isolated migrator';

    public function __construct(
        private readonly DeployTenantSchemaAction $deploySchema,
        private readonly MySqlTenantProvisioningLock $lifecycleLock,
    ) {
        parent::__construct();
    }

    public function handle(): int
    {
        if (! app()->isDownForMaintenance()) {
            $this->components->error(
                'MAINTENANCE REQUIRED: tenant schema deployment was refused.',
            );

            return self::FAILURE;
        }

        $selectionError = $this->validateSelection();
        if ($selectionError !== null) {
            $this->components->error($selectionError);

            return self::INVALID;
        }

        $tenants = $this->selectedTenants();
        if ($tenants === null) {
            return self::INVALID;
        }

        try {
            return $this->lifecycleLock->withGlobalLock(fn (): int => $this->deployBatch($tenants));
        } catch (TenantProvisioningException $exception) {
            $this->components->error('Lifecycle lock could not be acquired: '.$exception->errorCode->safeMessage());

            return self::FAILURE;
        } catch (Throwable) {
            $this->components->error('Lifecycle lock could not be acquired safely.');

            return self::FAILURE;
        }
    }

    /** @param Collection<int, Tenant> $tenants */
    private function deployBatch(Collection $tenants): int
    {
        $failed = false;
        foreach ($tenants as $tenant) {
            try {
                $deployment = $this->deploySchema->deployWhileGlobalLockHeld($tenant);
                $this->components->info(
                    "DEPLOYED: tenant [{$tenant->getTenantKey()}] schema verified and attested "
                    ."at generation [{$deployment->run_generation}].",
                );
            } catch (TenantProvisioningException $exception) {
                $failed = true;
                $this->components->error(
                    "Tenant [{$tenant->getTenantKey()}] failed "
                    ."[{$exception->errorCode->value}]: "
                    .$exception->errorCode->safeMessage(),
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

    private function validateSelection(): ?string
    {
        $tenantIds = $this->requestedTenantIds();
        $all = (bool) $this->option('all');

        if (($tenantIds === [] && ! $all) || ($tenantIds !== [] && $all)) {
            return 'Choose exactly one selection mode: --tenant=<id> (repeatable) or --all.';
        }

        return null;
    }

    /** @return Collection<int, Tenant>|null */
    private function selectedTenants(): ?Collection
    {
        $query = Tenant::query()->orderBy('id');
        $requested = $this->requestedTenantIds();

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

    /** @return list<string> */
    private function requestedTenantIds(): array
    {
        return array_values(array_unique(array_filter(
            array_map('strval', (array) $this->option('tenant')),
            fn (string $id): bool => $id !== '',
        )));
    }
}
