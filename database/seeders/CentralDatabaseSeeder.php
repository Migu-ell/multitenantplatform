<?php

namespace Database\Seeders;

use App\Support\Tenancy\SeederConnectionGuard;
use Illuminate\Database\Seeder;

class CentralDatabaseSeeder extends Seeder
{
    public function run(): void
    {
        SeederConnectionGuard::assertCentral();

        $this->call(InitialDataSeeder::class);
    }
}
