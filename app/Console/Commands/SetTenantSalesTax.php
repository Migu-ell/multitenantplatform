<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Tenant;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

final class SetTenantSalesTax extends Command
{
    protected $signature = 'tenancy:set-sales-tax {tenant : Exact registered tenant ID} {basis_points : 0 means 0%, 1200 means 12%}';

    protected $description = 'Set a reviewed per-shop sales tax rate without changing completed sales';

    public function handle(): int
    {
        $rate = (string) $this->argument('basis_points');
        if (preg_match('/\A(?:0|[1-9][0-9]{0,4})\z/', $rate) !== 1 || (int) $rate > 10000) {
            $this->error('Use integer basis points from 0 to 10000.');

            return self::FAILURE;
        }

        $found = DB::connection('central')->transaction(function () use ($rate): bool {
            $tenant = Tenant::query()->whereKey((string) $this->argument('tenant'))->lockForUpdate()->first();
            if ($tenant === null) {
                return false;
            }
            $tenant->sales_tax_basis_points = (int) $rate;
            $tenant->save();

            return true;
        });
        if (! $found) {
            $this->error('Registered tenant not found.');

            return self::FAILURE;
        }
        $this->info('Sales tax setting saved. Completed sales are unchanged; pending offline sales using another rate require review.');

        return self::SUCCESS;
    }
}
