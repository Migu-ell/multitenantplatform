<?php

namespace Database\Seeders;

use App\Models\Tenant;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Str;

class InitialDataSeeder extends Seeder
{
    public function run(): void
    {
        User::firstOrCreate(
            ['email' => env('SUPER_ADMIN_EMAIL')],
            [
                'name'     => env('SUPER_ADMIN_NAME'),
                'password' => bcrypt(env('SUPER_ADMIN_PASSWORD')),
                'role'     => 'super_admin',
                'tenant_id'=> null,
                'is_active'=> true,
            ]
        );
    }
}