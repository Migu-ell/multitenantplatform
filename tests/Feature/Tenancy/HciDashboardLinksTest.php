<?php

use App\Models\Product;
use App\Models\RepairJob;
use App\Models\User;
use Illuminate\Support\Str;

test('actionable dashboard filters match low stock and ongoing repairs while preserving technician scope', function (): void {
    $suffix = Str::lower(Str::random(8));
    [$tenant, $admin] = provisionTestTenant('hci_'.$suffix, 'hci-'.$suffix.'.test');
    $base = 'http://'.$tenant->domains->first()->domain;
    initializeTestTenant($tenant);
    foreach ([['Low stock', 2, true, true], ['Healthy stock', 9, true, true], ['Archived low stock', 1, false, true], ['Service', 0, true, false]] as [$name, $stock, $active, $tracked]) {
        Product::create(['sku' => Str::slug($name), 'name' => $name, 'stock' => $stock, 'low_stock_threshold' => 3, 'price' => 10, 'cost' => 1, 'is_active' => $active, 'tracks_stock' => $tracked]);
    }
    $technician = User::create(['name' => 'HCI Technician', 'email' => 'hci-tech@example.test', 'password' => 'password', 'role' => 'technician', 'is_active' => true]);
    foreach (['pending', 'in_progress', 'completed', 'released'] as $status) {
        RepairJob::create(['device' => 'Assigned '.$status, 'technician_id' => $technician->id, 'status' => $status]);
    }
    RepairJob::create(['device' => 'Unassigned repair', 'status' => 'pending']);
    tenancy()->end();

    $this->actingAs($admin, 'web')->withSession(['tenant_context_id' => $tenant->id]);
    $this->get($base.'/products?stock_status=low&sort=price&direction=desc')->assertOk()
        ->assertViewHas('products', fn ($page) => $page->pluck('name')->all() === ['Low stock'])
        ->assertSee('Applied filters');
    $csv = $this->get($base.'/products/export?stock_status=low')->assertOk()->streamedContent();
    expect($csv)->toContain('Low stock')->not->toContain('Healthy stock', 'Archived low stock', 'Service');
    $this->getJson($base.'/products?stock_status=invalid')->assertUnprocessable()->assertJsonValidationErrors('stock_status');
    $this->get($base.'/repair-jobs?status=ongoing')->assertOk()
        ->assertViewHas('repairJobs', fn ($page) => $page->total() === 3);

    $this->actingAs($technician, 'web')->withSession(['tenant_context_id' => $tenant->id])
        ->get($base.'/repair-jobs?status=ongoing')->assertOk()
        ->assertViewHas('repairJobs', fn ($page) => $page->total() === 2 && $page->every(fn ($job) => $job->technician_id === $technician->id))
        ->assertDontSee('Unassigned repair');
    initializeTestTenant($tenant);
    expect(Product::count())->toBe(4)->and(RepairJob::count())->toBe(5);
});
