<?php

namespace Database\Seeders;

use App\Support\Tenancy\SeederConnectionGuard;
use Illuminate\Database\Seeder;

class TenantDatabaseSeeder extends Seeder
{
    public function run(): void
    {
        $tenant = SeederConnectionGuard::assertTenant();

        $this->command?->info(
            "Tenant [{$tenant->getTenantKey()}] has no default data to seed."
        );
    }
}
