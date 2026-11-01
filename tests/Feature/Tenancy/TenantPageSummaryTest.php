<?php

declare(strict_types=1);

use App\Actions\Dashboard\BuildTenantPageSummary;
use App\Models\Customer;
use App\Models\Product;
use App\Models\Quotation;
use App\Models\RepairJob;
use App\Models\RmaClaim;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\StockLog;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

afterEach(function (): void {
    Carbon::setTestNow();
});

test('page summaries use Manila day boundaries and sale occurrence time', function (): void {
    Carbon::setTestNow('2026-10-14 08:00:00 UTC');
    [$tenant, $admin] = pageSummaryTenant('daily');
    initializeTestTenant($tenant);
    $cashier = pageSummaryUser('Cashier', 'cashier');
    $otherCashier = pageSummaryUser('Other cashier', 'cashier');

    pageSummarySale($cashier, '120.50', '2026-10-13 16:00:00 UTC', '2026-10-12 08:00:00');
    pageSummarySale($otherCashier, '40.00', '2026-10-14 15:59:59 UTC', '2026-10-12 08:00:00');
    pageSummarySale($cashier, '99.00', '2026-10-14 16:00:00 UTC', '2026-10-14 08:00:00');

    $summary = app(BuildTenantPageSummary::class);
    expect(pageSummaryValues($summary->forPage('sales', $admin)))
        ->toBe(['Sales Today' => '2', 'Sales Value Today' => '₱160.50'])
        ->and(pageSummaryValues($summary->forPage('sales', $cashier)))
        ->toBe(['Sales Today' => '1', 'Sales Value Today' => '₱120.50']);
});

test('quotation snapshots and repair summaries respect Manila dates and technician scope', function (): void {
    Carbon::setTestNow('2026-10-14 08:00:00 UTC');
    [$tenant, $admin] = pageSummaryTenant('workflows');
    initializeTestTenant($tenant);
    $technician = pageSummaryUser('Assigned technician', 'technician');
    $otherTechnician = pageSummaryUser('Other technician', 'technician');

    Quotation::query()->create([
        'created_by' => $admin->id,
        'quote_no' => 'SUMMARY-1',
        'customer_name' => 'Synthetic customer',
        'total_amount' => '250.75',
        'status' => 'draft',
        'valid_until' => '2026-10-15',
    ]);
    Quotation::query()->create([
        'created_by' => $admin->id,
        'quote_no' => 'SUMMARY-2',
        'customer_name' => 'Synthetic customer',
        'total_amount' => '10.00',
        'status' => 'converted',
    ]);
    RepairJob::query()->create(['technician_id' => $technician->id, 'device' => 'Synthetic device', 'status' => 'in_progress']);
    RepairJob::query()->create(['technician_id' => $otherTechnician->id, 'device' => 'Synthetic device', 'status' => 'released']);

    $summary = app(BuildTenantPageSummary::class);
    expect(pageSummaryValues($summary->forPage('quotations')))
        ->toBe(['Quotations Today' => '2', 'Quote Value Today' => '₱260.75', 'Pending Quotations' => '1'])
        ->and(pageSummaryValues($summary->forPage('repairs', $technician)))
        ->toBe(['Requests Today' => '1', 'In Progress' => '1', 'Ready for Pickup' => '0'])
        ->and(pageSummaryValues($summary->forPage('repairs', $admin)))
        ->toBe(['Requests Today' => '2', 'In Progress' => '1', 'Ready for Pickup' => '1']);
});

test('month dashboard summary follows selected month and tenant connection', function (): void {
    Carbon::setTestNow('2026-10-14 08:00:00 UTC');
    [$firstTenant, $firstAdmin] = pageSummaryTenant('first');
    initializeTestTenant($firstTenant);
    pageSummarySale($firstAdmin, '30.00', '2026-09-30 15:59:59 UTC');
    pageSummarySale($firstAdmin, '70.00', '2026-09-30 16:00:00 UTC');
    Customer::query()->create(['name' => 'Synthetic customer']);
    tenancy()->end();

    [$secondTenant, $secondAdmin] = pageSummaryTenant('second');
    initializeTestTenant($secondTenant);
    pageSummarySale($secondAdmin, '999.00', '2026-09-30 16:00:00 UTC');
    tenancy()->end();

    initializeTestTenant($firstTenant);
    $month = CarbonImmutable::parse('2026-10-01 00:00:00', BuildTenantPageSummary::TIME_ZONE);
    $summary = pageSummaryValues(app(BuildTenantPageSummary::class)->forPage('dashboard', $firstAdmin, $month));

    expect($summary['Sales This Month'])->toBe('1')
        ->and($summary['Revenue This Month'])->toBe('₱70.00')
        ->and($summary['New Customer Profiles'])->toBe('1')
        ->and($summary['Repair Requests'])->toBe('0');
});

test('warranty counts distinguish new intake pending claims and resolved outcomes', function (): void {
    Carbon::setTestNow('2026-10-14 08:00:00 UTC');
    [$tenant, $admin] = pageSummaryTenant('warranty');
    initializeTestTenant($tenant);
    $sale = pageSummarySale($admin, '100.00', '2026-10-14 00:00:00 UTC');
    $item = SaleItem::query()->create([
        'sale_id' => $sale->id, 'name' => 'Synthetic item', 'quantity' => 3,
        'unit_price' => '100.00', 'line_total' => '300.00',
    ]);
    $pending = RmaClaim::query()->create([
        'sale_item_id' => $item->id, 'quantity' => 1, 'reason' => 'Synthetic fault',
        'status' => 'pending',
    ]);
    $resolved = RmaClaim::query()->create([
        'sale_item_id' => $item->id, 'quantity' => 1, 'reason' => 'Synthetic fault',
        'status' => 'replaced', 'resolved_at' => now(),
    ]);
    DB::connection('tenant')->table('rma_claims')->where('id', $resolved->id)
        ->update(['created_at' => '2026-10-13 15:59:59']);

    expect(pageSummaryValues(app(BuildTenantPageSummary::class)->forPage('warranty')))
        ->toBe(['Claims Today' => '1', 'Pending Claims' => '1', 'Resolved Today' => '1']);
});

test('inventory and customer activity use today while staff additions use the current month', function (): void {
    Carbon::setTestNow('2026-10-14 08:00:00 UTC');
    [$tenant] = pageSummaryTenant('activity');
    initializeTestTenant($tenant);
    $cashier = pageSummaryUser('Active cashier', 'cashier');
    $inactive = pageSummaryUser('Inactive technician', 'technician');
    $inactive->update(['is_active' => false]);
    DB::connection('tenant')->table('users')->where('id', $inactive->id)
        ->update(['created_at' => '2026-10-13 15:59:59']);
    $product = Product::query()->create([
        'sku' => 'summary-product', 'name' => 'Synthetic stock', 'price' => '10.00',
        'cost' => '1.00', 'stock' => 1, 'low_stock_threshold' => 1,
        'is_active' => true, 'tracks_stock' => true,
    ]);
    StockLog::query()->create([
        'product_id' => $product->id, 'action_by' => $cashier->id,
        'old_stock' => 0, 'new_stock' => 1, 'qty_changed' => 1,
        'action_type' => 'initial_stock',
    ]);
    Customer::query()->create(['name' => 'Synthetic customer']);
    $oldCustomer = Customer::query()->create(['name' => 'Older synthetic customer']);
    DB::connection('tenant')->table('customers')->where('id', $oldCustomer->id)
        ->update(['created_at' => '2026-10-13 15:59:59']);

    $summary = app(BuildTenantPageSummary::class);
    expect(pageSummaryValues($summary->forPage('products')))
        ->toBe(['Active Products' => '1', 'Low Stock' => '1', 'Stock Moves Today' => '1'])
        ->and(pageSummaryValues($summary->forPage('customers')))
        ->toBe(['Total Customers' => '2', 'New Today' => '1'])
        ->and(pageSummaryValues($summary->forPage('staff')))
        ->toBe(['Active Staff' => '1', 'New This Month' => '2', 'Inactive Staff' => '1']);
});

test('staff monthly additions use Manila month boundaries and include both staff roles only', function (): void {
    Carbon::setTestNow('2026-01-14 08:00:00 UTC');
    [$tenant, $admin] = pageSummaryTenant('staff-month');
    initializeTestTenant($tenant);

    foreach ([
        ['Before month', 'cashier', true, '2025-12-31 15:59:59'],
        ['Month start', 'cashier', true, '2025-12-31 16:00:00'],
        ['Earlier this month', 'technician', false, '2026-01-09 04:00:00'],
        ['Today', 'technician', true, '2026-01-14 08:00:00'],
        ['Month end', 'cashier', true, '2026-01-31 15:59:59'],
        ['Next month', 'technician', true, '2026-01-31 16:00:00'],
    ] as [$name, $role, $active, $createdAt]) {
        $member = pageSummaryUser($name, $role);
        DB::connection('tenant')->table('users')->where('id', $member->id)
            ->update(['created_at' => $createdAt, 'is_active' => $active]);
    }
    DB::connection('tenant')->table('users')->where('id', $admin->id)
        ->update(['created_at' => '2026-01-14 08:00:00']);

    $summary = app(BuildTenantPageSummary::class)->forPage('staff');
    expect(pageSummaryValues($summary))
        ->toBe(['Active Staff' => '5', 'New This Month' => '4', 'Inactive Staff' => '1'])
        ->and($summary[1]['description'])->toBe('Added this month');

    tenancy()->end();
    $this->actingAs($admin, 'web')->withSession(['tenant_context_id' => $tenant->id])
        ->getJson(pageSummaryUrl($tenant, 'staff'))
        ->assertOk()
        ->assertJsonPath('data.1.label', 'New This Month')
        ->assertJsonPath('data.1.value', '4')
        ->assertJsonPath('data.1.description', 'Added this month');
});

test('cashier dashboard uses the selected month and excludes other cashier sales', function (): void {
    Carbon::setTestNow('2026-10-14 08:00:00 UTC');
    [$tenant] = pageSummaryTenant('cashier-month');
    initializeTestTenant($tenant);
    $cashier = pageSummaryUser('Dashboard cashier', 'cashier');
    $otherCashier = pageSummaryUser('Other cashier', 'cashier');
    pageSummarySale($cashier, '25.00', '2026-09-15 00:00:00 UTC');
    pageSummarySale($cashier, '50.00', '2026-10-01 00:00:00 UTC');
    pageSummarySale($otherCashier, '75.00', '2026-09-15 00:00:00 UTC');
    $month = CarbonImmutable::parse('2026-09-01', BuildTenantPageSummary::TIME_ZONE);

    expect(pageSummaryValues(app(BuildTenantPageSummary::class)->forPage('dashboard', $cashier, $month)))
        ->toBe(['Sales This Month' => '1', 'Revenue This Month' => '₱25.00']);
});

test('summary endpoint enforces page roles and returns private metadata', function (): void {
    Carbon::setTestNow('2026-10-14 08:00:00 UTC');
    [$tenant, $admin] = pageSummaryTenant('endpoint-roles');
    initializeTestTenant($tenant);
    $cashier = pageSummaryUser('Endpoint cashier', 'cashier');
    $technician = pageSummaryUser('Endpoint technician', 'technician');
    tenancy()->end();

    $productsUrl = pageSummaryUrl($tenant, 'products');
    $salesUrl = pageSummaryUrl($tenant, 'sales');
    $repairsUrl = pageSummaryUrl($tenant, 'repairs');
    $this->getJson($productsUrl)->assertUnauthorized();
    $this->actingAs($cashier, 'web')->withSession(['tenant_context_id' => $tenant->id])
        ->getJson($productsUrl)->assertForbidden();
    $this->actingAs($technician, 'web')->withSession(['tenant_context_id' => $tenant->id])
        ->getJson($salesUrl)->assertForbidden();
    $this->actingAs($cashier, 'web')->withSession(['tenant_context_id' => $tenant->id])
        ->getJson($repairsUrl)->assertForbidden();

    $this->actingAs($admin, 'web')->withSession(['tenant_context_id' => $tenant->id])
        ->getJson($productsUrl)
        ->assertOk()
        ->assertHeader('Cache-Control', 'max-age=0, no-store, private')
        ->assertJsonPath('meta.time_zone', 'Asia/Manila')
        ->assertJsonPath('meta.poll_after_seconds', 30)
        ->assertJsonPath('data.0.label', 'Active Products');
    $this->actingAs($technician, 'web')->withSession(['tenant_context_id' => $tenant->id])
        ->getJson($repairsUrl)->assertOk()->assertJsonPath('data.0.label', 'Requests Today');
});

test('summary endpoint validates the selected month and isolates tenant values', function (): void {
    Carbon::setTestNow('2026-10-14 08:00:00 UTC');
    [$firstTenant, $firstAdmin] = pageSummaryTenant('endpoint-first');
    initializeTestTenant($firstTenant);
    pageSummarySale($firstAdmin, '40.00', '2026-09-20 00:00:00 UTC');
    tenancy()->end();
    [$secondTenant, $secondAdmin] = pageSummaryTenant('endpoint-second');
    initializeTestTenant($secondTenant);
    pageSummarySale($secondAdmin, '90.00', '2026-09-20 00:00:00 UTC');
    tenancy()->end();

    $dashboardUrl = pageSummaryUrl($firstTenant, 'dashboard');
    $this->actingAs($firstAdmin, 'web')->withSession(['tenant_context_id' => $firstTenant->id])
        ->getJson($dashboardUrl.'?month=2026-09')
        ->assertOk()
        ->assertJsonPath('data.0.value', '1')
        ->assertJsonPath('data.1.value', '₱40.00');
    $this->actingAs($firstAdmin, 'web')->withSession(['tenant_context_id' => $firstTenant->id])
        ->getJson($dashboardUrl.'?month=2026-13')
        ->assertUnprocessable()->assertJsonValidationErrors('month');
    $this->actingAs($firstAdmin, 'web')->withSession(['tenant_context_id' => $firstTenant->id])
        ->getJson(pageSummaryUrl($firstTenant, 'unknown'))->assertNotFound();
    $this->actingAs($secondAdmin, 'web')->withSession(['tenant_context_id' => $firstTenant->id])
        ->getJson($dashboardUrl)->assertForbidden();
});

function pageSummaryTenant(string $label): array
{
    $suffix = Str::lower(Str::random(8));
    $id = 'summary_'.$label.'_'.$suffix;

    return provisionTestTenant($id, str_replace('_', '-', $id).'.test');
}

function pageSummaryUser(string $name, string $role): User
{
    return User::query()->create([
        'name' => $name,
        'email' => Str::lower(Str::random(12)).'@example.test',
        'password' => 'password',
        'role' => $role,
        'is_active' => true,
    ]);
}

function pageSummarySale(User $cashier, string $amount, string $occurredAt, ?string $createdAt = null): Sale
{
    $sale = Sale::query()->create([
        'cashier_id' => $cashier->id,
        'total_amount' => $amount,
        'occurred_at' => CarbonImmutable::parse($occurredAt),
    ]);
    if ($createdAt !== null) {
        DB::connection('tenant')->table('sales')->where('id', $sale->id)->update(['created_at' => $createdAt]);
    }

    return $sale;
}

function pageSummaryValues(array $summary): array
{
    return collect($summary)->pluck('value', 'label')->all();
}

function pageSummaryUrl($tenant, string $page): string
{
    return 'http://'.$tenant->domains->first()->domain.'/page-summary/'.$page;
}
