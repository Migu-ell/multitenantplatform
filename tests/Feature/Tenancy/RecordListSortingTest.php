<?php

use App\Models\Customer;
use App\Models\RepairJob;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

test('cashier sales sort by the customer name shown for legacy sales and stay within the cashier scope', function (): void {
    $suffix = Str::lower(Str::random(6));
    [$tenant, $admin] = provisionTestTenant('sale_sort_'.$suffix, 'sale-sort-'.$suffix.'.test');
    $baseUrl = 'http://'.$tenant->domains->first()->domain;

    initializeTestTenant($tenant);
    $customer = Customer::create(['name' => 'Zed Legacy Customer']);
    $cashier = User::create([
        'name' => 'Sorting Cashier',
        'email' => 'sort-cashier@'.$tenant->domains->first()->domain,
        'password' => 'password',
        'role' => 'cashier',
        'is_active' => true,
    ]);
    $now = now();
    DB::connection('tenant')->table('sales')->insert([
        [
            'cashier_id' => $cashier->id,
            'customer_id' => $customer->id,
            'purchaser_name' => null,
            'total_amount' => 12,
            'payment_method' => 'cash',
            'created_at' => $now,
            'updated_at' => $now,
        ],
        [
            'cashier_id' => $cashier->id,
            'customer_id' => null,
            'purchaser_name' => 'Aaron Current Customer',
            'total_amount' => 20,
            'payment_method' => 'cash',
            'created_at' => $now,
            'updated_at' => $now,
        ],
        [
            'cashier_id' => $cashier->id,
            'customer_id' => null,
            'purchaser_name' => null,
            'total_amount' => 5,
            'payment_method' => 'cash',
            'created_at' => $now,
            'updated_at' => $now,
        ],
        [
            'cashier_id' => $admin->id,
            'customer_id' => null,
            'purchaser_name' => 'Abby Other Cashier',
            'total_amount' => 100,
            'payment_method' => 'cash',
            'created_at' => $now,
            'updated_at' => $now,
        ],
    ]);
    tenancy()->end();

    $this->actingAs($cashier, 'web')->withSession(['tenant_context_id' => $tenant->id])
        ->get($baseUrl.'/sales?sort=name_asc')
        ->assertOk()
        ->assertViewHas('sales', fn ($page) => $page->total() === 3
            && $page->map(fn ($sale) => $sale->purchaser_name ?? $sale->customer?->name ?? 'Walk-in')->all()
                === ['Aaron Current Customer', 'Walk-in', 'Zed Legacy Customer'])
        ->assertViewHas('salesTotalAmount', fn ($total) => (float) $total === 37.0)
        ->assertSeeInOrder(['Aaron Current Customer', 'Walk-in', 'Zed Legacy Customer'])
        ->assertDontSee('Abby Other Cashier');
});

test('repair sorting handles device names date ties and technician scope', function (): void {
    $suffix = Str::lower(Str::random(6));
    [$tenant, $admin] = provisionTestTenant('repair_sort_'.$suffix, 'repair-sort-'.$suffix.'.test');
    $baseUrl = 'http://'.$tenant->domains->first()->domain;
    initializeTestTenant($tenant);
    $technician = User::create([
        'name' => 'Sorting Technician', 'email' => 'repair-sort@example.test',
        'password' => 'password', 'role' => 'technician', 'is_active' => true,
    ]);
    $first = RepairJob::create(['device' => 'Zebra laptop', 'technician_id' => $technician->id, 'status' => 'pending']);
    $second = RepairJob::create(['device' => 'Acer laptop', 'technician_id' => $technician->id, 'status' => 'pending']);
    $other = RepairJob::create(['device' => 'Another laptop', 'status' => 'pending']);
    DB::connection('tenant')->table('repair_jobs')->whereIn('id', [$first->id, $second->id, $other->id])
        ->update(['created_at' => '2026-10-01 00:00:00']);
    tenancy()->end();

    foreach (['device_asc' => [$second->id, $first->id], 'device_desc' => [$first->id, $second->id], 'oldest' => [$first->id, $second->id], 'newest' => [$second->id, $first->id]] as $sort => $ids) {
        $this->actingAs($technician, 'web')->withSession(['tenant_context_id' => $tenant->id])
            ->get($baseUrl.'/repair-jobs?status=pending&sort='.$sort)
            ->assertOk()
            ->assertViewHas('repairJobs', fn ($page) => $page->pluck('id')->all() === $ids)
            ->assertDontSee('Another laptop');
    }

    initializeTestTenant($tenant);
    foreach (range(1, 12) as $number) {
        RepairJob::create(['device' => 'Tie laptop', 'technician_id' => $technician->id, 'status' => 'pending']);
    }
    tenancy()->end();

    $firstPage = $this->actingAs($technician, 'web')->withSession(['tenant_context_id' => $tenant->id])
        ->get($baseUrl.'/repair-jobs?sort=device_asc&per_page=10&page=1')
        ->assertOk()->viewData('repairJobs');
    $secondPage = $this->get($baseUrl.'/repair-jobs?sort=device_asc&per_page=10&page=2')
        ->assertOk()->viewData('repairJobs');
    expect($firstPage->total())->toBe(14)
        ->and($firstPage->pluck('id')->intersect($secondPage->pluck('id'))->isEmpty())->toBeTrue()
        ->and($firstPage->count() + $secondPage->count())->toBe(14);
});
