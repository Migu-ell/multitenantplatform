<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Tenant;
use App\Services\Imports\InventoryImportRetentionPurger;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

final class PurgeInventoryImports extends Command
{
    protected $signature = 'imports:purge';

    protected $description = 'Purge expired private inventory-import artifacts across tenant workspaces';

    public function handle(InventoryImportRetentionPurger $purger): int
    {
        $totals = ['tenants' => 0, 'failed_tenants' => 0, 'expired' => 0, 'source' => 0, 'staged' => 0, 'report' => 0];
        tenancy()->end();

        Tenant::query()
            ->select('id')
            ->whereIn('status', ['active', 'inactive'])
            ->orderBy('id')
            ->chunkById(50, function ($tenants) use ($purger, &$totals): void {
                foreach ($tenants as $tenant) {
                    try {
                        $result = $tenant->run(fn (): array => $purger->purgeTenant());
                        $totals['tenants']++;
                        foreach ($result as $key => $value) {
                            $totals[$key] += $value;
                        }
                    } catch (Throwable $exception) {
                        $totals['failed_tenants']++;
                        Log::warning('Inventory import retention failed for a tenant.', [
                            'tenant_id' => (string) $tenant->getTenantKey(),
                            'error_code' => 'retention_failed',
                            'exception_type' => $exception::class,
                        ]);
                    } finally {
                        if (tenancy()->initialized) {
                            tenancy()->end();
                        }
                    }
                }
            }, 'id');

        $this->components->info(sprintf(
            'Inventory import retention checked %d tenants; %d tenant failures; %d batches expired; %d source, %d staged, and %d report artifacts purged.',
            $totals['tenants'],
            $totals['failed_tenants'],
            $totals['expired'],
            $totals['source'],
            $totals['staged'],
            $totals['report'],
        ));

        return $totals['failed_tenants'] === 0 ? self::SUCCESS : self::FAILURE;
    }
}
