<?php

namespace Database\Seeders;

use App\Models\CentralUser;
use App\Support\Tenancy\SeederConnectionGuard;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

class InitialDataSeeder extends Seeder
{
    public function run(): void
    {
        SeederConnectionGuard::assertCentral();

        $name = config('app.super_admin.name');
        $email = config('app.super_admin.email');
        $password = config('app.super_admin.password');

        if (! filled($name) || ! filled($email) || ! filled($password)) {
            $this->command?->warn('Central super administrator was not seeded because its configuration is incomplete.');

            return;
        }

        CentralUser::query()->firstOrCreate(
            ['email' => $email],
            [
                'name' => $name,
                'password' => Hash::make($password),
                'role' => 'super_admin',
                'is_active' => true,
            ]
        );
    }
}
