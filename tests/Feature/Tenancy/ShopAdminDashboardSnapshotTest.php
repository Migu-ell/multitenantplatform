<?php

declare(strict_types=1);

use App\Actions\Dashboard\BuildShopAdminDashboardSnapshot;
use App\Models\Customer;
use App\Models\Product;
use App\Models\RepairJob;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\User;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

afterEach(function (): void {
    Carbon::setTestNow();
});

test('shop dashboard snapshots require an authenticated shop admin', function (): void {
    [$tenant, $admin] = provisionTestTenant(
        dashboardSnapshotTenantId('roles'),
        dashboardSnapshotDomain('roles'),
    );
    initializeTestTenant($tenant);
    $cashier = User::query()->create([
        'name' => 'Snapshot Cashier',
        'email' => 'snapshot-cashier@example.test',
        'password' => 'password',
        'role' => 'cashier',
        'is_active' => true,
    ]);
    $technician = User::query()->create([
        'name' => 'Snapshot Technician',
        'email' => 'snapshot-technician@example.test',
        'password' => 'password',
        'role' => 'technician',
        'is_active' => true,
    ]);
    tenancy()->end();

    $url = dashboardSnapshotUrl($tenant);

    $this->getJson($url)->assertUnauthorized();

    foreach ([$cashier, $technician] as $staffMember) {
        $this->actingAs($staffMember, 'web')
            ->withSession(['tenant_context_id' => $tenant->id])
            ->getJson($url)
            ->assertForbidden();
    }

    $this->actingAs($admin, 'web')
        ->withSession(['tenant_context_id' => 'another-tenant'])
        ->getJson($url)
        ->assertForbidden();

    $this->assertGuest('web');
});

test('empty shop dashboard snapshot is safe cacheless and bounded to five tenant queries', function (): void {
    [$tenant, $admin] = provisionTestTenant(
        dashboardSnapshotTenantId('empty'),
        dashboardSnapshotDomain('empty'),
    );
    initializeTestTenant($tenant);

    $connection = DB::connection('tenant');
    $connection->flushQueryLog();
    $connection->enableQueryLog();
    $directSnapshot = app(BuildShopAdminDashboardSnapshot::class)->execute();
    $queries = $connection->getQueryLog();
    $connection->disableQueryLog();
    $connection->flushQueryLog();

    expect($queries)->toHaveCount(5)
        ->and($directSnapshot['data']['sales_today'])->toBe([
            'amount' => '0.00',
            'transaction_count' => 0,
        ])
        ->and($directSnapshot['data']['queues'])->toBe([
            'low_stock_product_count' => 0,
            'ongoing_repair_count' => 0,
        ])
        ->and($directSnapshot['data']['recent_sales'])->toBe([])
        ->and($directSnapshot['data']['recent_repairs'])->toBe([])
        ->and(collect(Schema::connection('tenant')->getIndexes('sales'))->pluck('name'))
        ->toContain('sales_created_at_index')
        ->and(collect(Schema::connection('tenant')->getIndexes('repair_jobs'))->pluck('name'))
        ->toContain('repair_jobs_status_index');

    tenancy()->end();

    $response = $this->actingAs($admin, 'web')
        ->withSession(['tenant_context_id' => $tenant->id])
        ->getJson(dashboardSnapshotUrl($tenant));

    $response
        ->assertOk()
        ->assertJsonPath('data.sales_today.amount', '0.00')
        ->assertJsonPath('data.sales_today.transaction_count', 0)
        ->assertJsonPath('data.queues.low_stock_product_count', 0)
        ->assertJsonPath('data.queues.ongoing_repair_count', 0)
        ->assertJsonPath('data.recent_sales', [])
        ->assertJsonPath('data.recent_repairs', [])
        ->assertJsonPath('meta.time_zone', 'Asia/Manila')
        ->assertJsonPath('meta.poll_after_seconds', 10);

    expect(array_keys($response->json()))->toBe(['data', 'meta'])
        ->and(array_keys($response->json('data')))->toBe([
            'sales_today',
            'queues',
            'recent_sales',
            'recent_repairs',
        ])
        ->and(array_keys($response->json('data.sales_today')))->toBe([
            'amount',
            'transaction_count',
        ])
        ->and(array_keys($response->json('data.queues')))->toBe([
            'low_stock_product_count',
            'ongoing_repair_count',
        ])
        ->and(array_keys($response->json('meta')))->toBe([
            'business_date',
            'time_zone',
            'snapshot_at',
            'poll_after_seconds',
        ])
        ->and($response->headers->get('Cache-Control'))->toContain('private')
        ->and($response->headers->get('Cache-Control'))->toContain('no-store')
        ->and($response->headers->get('Pragma'))->toBe('no-cache');
});

test('snapshot uses the Manila business day and returns the six newest safe sales', function (): void {
    Carbon::setTestNow(CarbonImmutable::parse('2026-07-30 00:10:00', 'Asia/Manila'));

    [$tenant, $admin] = provisionTestTenant(
        dashboardSnapshotTenantId('data'),
        dashboardSnapshotDomain('data'),
    );
    initializeTestTenant($tenant);

    Product::query()->create(dashboardSnapshotProduct('Active low stock', true, 2, 2));
    Product::query()->create(dashboardSnapshotProduct('Archived low stock', false, 0, 5));
    Product::query()->create(dashboardSnapshotProduct('Healthy stock', true, 20, 5));

    foreach (['pending', 'in_progress', 'completed', 'released'] as $status) {
        RepairJob::query()->create([
            'technician_id' => $admin->id,
            'customer_id' => null,
            'device' => "Snapshot {$status}",
            'status' => $status,
        ]);
    }

    $customer = Customer::query()->create([
        'name' => 'Snapshot Customer',
        'contact_number' => '09171234567',
        'email' => 'snapshot-customer-secret@example.test',
    ]);

    dashboardSnapshotSale(
        $admin,
        CarbonImmutable::parse('2026-07-29 15:59:59', 'UTC'),
        '99.99',
        9,
        $customer,
    );

    $todaySaleIds = [];
    for ($index = 1; $index <= 7; $index++) {
        $sale = dashboardSnapshotSale(
            $admin,
            CarbonImmutable::parse("2026-07-29 16:0{$index}:00", 'UTC'),
            "{$index}.00",
            $index,
            $index % 2 === 0 ? $customer : null,
            $index % 2 === 0 ? 'gcash' : 'cash',
        );
        $todaySaleIds[] = $sale->id;
    }

    tenancy()->end();

    $response = $this->actingAs($admin, 'web')
        ->withSession(['tenant_context_id' => $tenant->id])
        ->getJson(dashboardSnapshotUrl($tenant));

    $response
        ->assertOk()
        ->assertJsonPath('data.sales_today.amount', '28.00')
        ->assertJsonPath('data.sales_today.transaction_count', 7)
        ->assertJsonPath('data.queues.low_stock_product_count', 1)
        ->assertJsonPath('data.queues.ongoing_repair_count', 2)
        ->assertJsonPath('meta.business_date', '2026-07-30')
        ->assertJsonPath('meta.time_zone', 'Asia/Manila');

    $recentSales = $response->json('data.recent_sales');
    $expectedIds = array_reverse(array_slice($todaySaleIds, -6));

    expect($recentSales)->toHaveCount(6)
        ->and(array_column($recentSales, 'id'))->toBe($expectedIds)
        ->and($recentSales[0]['item_count'])->toBe(7)
        ->and($recentSales[0]['amount'])->toBe('7.00')
        ->and($recentSales[0]['customer_name'])->toBe('Walk-in customer')
        ->and($recentSales[0]['summary_only'])->toBeFalse()
        ->and($recentSales[1]['customer_name'])->toBe('Snapshot Customer')
        ->and(array_keys($recentSales[0]))->toBe([
            'id',
            'customer_name',
            'summary_only',
            'amount',
            'item_count',
            'payment_method',
            'occurred_at',
            'recorded_at',
        ])
        ->and($response->getContent())->not->toContain('09171234567')
        ->and($response->getContent())->not->toContain('snapshot-customer-secret@example.test')
        ->and($response->getContent())->not->toContain('cashier_id')
        ->and($response->getContent())->not->toContain('customer_id')
        ->and($response->getContent())->not->toContain('tenant_id');

    $page = $this->actingAs($admin, 'web')
        ->withSession(['tenant_context_id' => $tenant->id])
        ->get('http://'.$tenant->domains->first()->domain.'/dashboard');

    $page
        ->assertOk()
        ->assertViewHas(
            'dashboardSnapshot',
            fn (array $initialSnapshot): bool => $initialSnapshot['data'] === $response->json('data'),
        )
        ->assertSee('shopDashboardPoller', false);

    initializeTestTenant($tenant);
    Carbon::setTestNow(CarbonImmutable::parse('2026-07-31 12:00:00', 'Asia/Manila'));
    $nextDaySnapshot = app(BuildShopAdminDashboardSnapshot::class)->execute();

    expect($nextDaySnapshot['data']['sales_today'])->toBe([
        'amount' => '0.00',
        'transaction_count' => 0,
    ])->and($nextDaySnapshot['data']['recent_sales'])->toHaveCount(6);
});

test('sale reporting follows Manila occurrence while preserving receipt time and cashier scope', function (): void {
    Carbon::setTestNow(CarbonImmutable::parse('2026-07-29 16:10:00', 'UTC'));

    [$tenant, $admin] = provisionTestTenant(
        dashboardSnapshotTenantId('sale-occurrence'),
        dashboardSnapshotDomain('sale-occurrence'),
    );
    initializeTestTenant($tenant);
    $cashier = User::query()->create([
        'name' => 'Occurrence Cashier',
        'email' => 'occurrence-cashier@example.test',
        'password' => 'password',
        'role' => 'cashier',
        'is_active' => true,
    ]);

    $previousDay = dashboardSnapshotSale(
        $cashier,
        CarbonImmutable::parse('2026-07-29 16:05:00', 'UTC'),
        '11.00',
        1,
        occurredAt: CarbonImmutable::parse('2026-07-29 15:59:59', 'UTC'),
    );
    $atMidnight = dashboardSnapshotSale(
        $cashier,
        CarbonImmutable::parse('2026-07-29 16:06:00', 'UTC'),
        '22.00',
        1,
        occurredAt: CarbonImmutable::parse('2026-07-29 16:00:00', 'UTC'),
    );
    $legacy = dashboardSnapshotSale(
        $cashier,
        CarbonImmutable::parse('2026-07-29 16:02:00', 'UTC'),
        '33.00',
        1,
    );
    $otherCashier = dashboardSnapshotSale(
        $admin,
        CarbonImmutable::parse('2026-07-29 16:07:00', 'UTC'),
        '44.00',
        1,
        occurredAt: CarbonImmutable::parse('2026-07-29 16:03:00', 'UTC'),
    );
    tenancy()->end();

    $snapshot = $this->actingAs($admin, 'web')
        ->withSession(['tenant_context_id' => $tenant->id])
        ->getJson(dashboardSnapshotUrl($tenant))
        ->assertOk()
        ->assertJsonPath('data.sales_today.amount', '99.00')
        ->assertJsonPath('data.sales_today.transaction_count', 3);

    $recentSales = $snapshot->json('data.recent_sales');
    expect(array_column($recentSales, 'id'))->toBe([
        $otherCashier->id, $legacy->id, $atMidnight->id, $previousDay->id,
    ])
        ->and(CarbonImmutable::parse($recentSales[3]['occurred_at'])->equalTo(CarbonImmutable::parse('2026-07-29 15:59:59', 'UTC')))->toBeTrue()
        ->and($recentSales[3]['recorded_at'])->toBe('2026-07-29T16:05:00.000000Z')
        ->and($recentSales[1]['occurred_at'])->toBe($recentSales[1]['recorded_at']);

    $cashierDashboard = $this->actingAs($cashier, 'web')
        ->withSession(['tenant_context_id' => $tenant->id])
        ->get('http://'.$tenant->domains->first()->domain.'/dashboard')
        ->assertOk()
        ->assertViewHas('todaySales', fn ($amount): bool => (float) $amount === 55.0);

    expect($cashierDashboard->viewData('salesChartData')[28])->toBe(11.0)
        ->and($cashierDashboard->viewData('salesChartData')[29])->toBe(55.0)
        ->and($cashierDashboard->viewData('recentTransactions')->pluck('id')->all())
        ->toBe([$legacy->id, $atMidnight->id, $previousDay->id]);

    $history = $this->actingAs($cashier, 'web')
        ->withSession(['tenant_context_id' => $tenant->id])
        ->get('http://'.$tenant->domains->first()->domain.'/sales')
        ->assertOk()
        ->assertSee('Jul 29, 2026 23:59')
        ->assertSee('Jul 30, 2026 00:00');
    expect($history->viewData('sales')->pluck('id')->all())
        ->toBe([$legacy->id, $atMidnight->id, $previousDay->id]);

    Carbon::setTestNow(CarbonImmutable::parse('2026-07-30 16:10:00', 'UTC'));
    $fallback = $this->actingAs($cashier, 'web')
        ->withSession(['tenant_context_id' => $tenant->id])
        ->get('http://'.$tenant->domains->first()->domain.'/dashboard')
        ->assertOk();
    expect((float) $fallback->viewData('todaySales'))->toBe(55.0)
        ->and($fallback->viewData('todaySalesLabel'))->toBe('Latest Sales (Jul 30)');
});

test('monthly chart and local FSI use occurrence across the Manila month boundary', function (): void {
    Carbon::setTestNow(CarbonImmutable::parse('2026-07-30 04:00:00', 'UTC'));

    [$tenant, $admin] = provisionTestTenant(
        dashboardSnapshotTenantId('sale-fsi'),
        dashboardSnapshotDomain('sale-fsi'),
    );
    initializeTestTenant($tenant);
    $staleProduct = Product::query()->create(dashboardSnapshotProduct('Stale receipt product', true, 9, 2));
    $recentProduct = Product::query()->create(dashboardSnapshotProduct('Recent occurrence product', true, 9, 2));
    $receiptAt = CarbonImmutable::parse('2026-07-30 04:00:00', 'UTC');

    dashboardSnapshotSale(
        $admin, $receiptAt, '10.00', 5,
        occurredAt: CarbonImmutable::parse('2026-06-29 15:59:59', 'UTC'),
        product: $staleProduct,
    );
    dashboardSnapshotSale(
        $admin, $receiptAt, '30.00', 1,
        occurredAt: CarbonImmutable::parse('2026-06-30 15:59:59', 'UTC'),
        product: $recentProduct,
    );
    dashboardSnapshotSale(
        $admin, $receiptAt, '20.00', 2,
        occurredAt: CarbonImmutable::parse('2026-06-30 16:00:00', 'UTC'),
        product: $recentProduct,
    );
    tenancy()->end();

    $url = 'http://'.$tenant->domains->first()->domain;
    $july = $this->actingAs($admin, 'web')
        ->withSession(['tenant_context_id' => $tenant->id])
        ->get($url.'/dashboard?month=2026-07')
        ->assertOk();
    expect($july->viewData('salesChartData')[0])->toBe(20.0);

    $june = $this->actingAs($admin, 'web')
        ->withSession(['tenant_context_id' => $tenant->id])
        ->get($url.'/dashboard?month=2026-06')
        ->assertOk();
    expect($june->viewData('salesChartData')[29])->toBe(30.0);

    $february = $this->actingAs($admin, 'web')
        ->withSession(['tenant_context_id' => $tenant->id])
        ->get($url.'/dashboard?month=2026-02')
        ->assertOk()
        ->assertViewHas('selectedMonth', '2026-02');
    expect($february->viewData('salesChartDays'))->toHaveCount(28);

    config()->set('services.ml_forecasting_enabled', false);
    $analytics = $this->actingAs($admin, 'web')
        ->withSession(['tenant_context_id' => $tenant->id])
        ->get($url.'/analytics')
        ->assertOk();
    $movement = $analytics->viewData('stockMovement');
    expect($analytics->viewData('stockCounts'))->toBe(['fast' => 0, 'slow' => 1, 'dead' => 1])
        ->and($movement->getCollection()->firstWhere('id', $staleProduct->id)->fsi_class)->toBe('Dead Stock')
        ->and($movement->getCollection()->firstWhere('id', $recentProduct->id)->velocity)->toBe(3);
});

test('snapshot returns the six newest repairs without exposing sensitive repair fields', function (): void {
    [$tenant, $admin] = provisionTestTenant(
        dashboardSnapshotTenantId('repairs'),
        dashboardSnapshotDomain('repairs'),
    );
    initializeTestTenant($tenant);

    $customer = Customer::query()->create([
        'name' => 'Repair Customer',
        'contact_number' => '09179876543',
        'email' => 'repair-customer-secret@example.test',
    ]);
    $technician = User::query()->create([
        'name' => 'Repair Technician',
        'email' => 'repair-technician-secret@example.test',
        'password' => 'password',
        'role' => 'technician',
        'is_active' => true,
    ]);
    $statuses = [
        'pending',
        'in_progress',
        'completed',
        'pending',
        'in_progress',
        'completed',
        'released',
    ];
    $repairIds = [];

    foreach ($statuses as $index => $status) {
        $repair = dashboardSnapshotRepair(
            $technician,
            CarbonImmutable::parse('2026-07-30 01:00:00', 'UTC')->addMinutes($index),
            'Repair Device '.($index + 1),
            $status,
            $index === 5 ? null : $customer,
        );
        $repairIds[] = $repair->id;
    }

    tenancy()->end();

    $response = $this->actingAs($admin, 'web')
        ->withSession(['tenant_context_id' => $tenant->id])
        ->getJson(dashboardSnapshotUrl($tenant))
        ->assertOk();

    $recentRepairs = $response->json('data.recent_repairs');
    $expectedIds = array_reverse(array_slice($repairIds, -6));

    expect($recentRepairs)->toHaveCount(6)
        ->and(array_column($recentRepairs, 'id'))->toBe($expectedIds)
        ->and(array_column($recentRepairs, 'status'))->toBe([
            'released',
            'completed',
            'in_progress',
            'pending',
            'completed',
            'in_progress',
        ])
        ->and($recentRepairs[0]['device'])->toBe('Repair Device 7')
        ->and($recentRepairs[0]['customer_name'])->toBe('Repair Customer')
        ->and($recentRepairs[0]['technician_name'])->toBe('Repair Technician')
        ->and($recentRepairs[1]['customer_name'])->toBe('Customer not recorded')
        ->and(array_keys($recentRepairs[0]))->toBe([
            'id',
            'customer_name',
            'device',
            'status',
            'technician_name',
            'updated_at',
        ])
        ->and($response->getContent())->not->toContain('09179876543')
        ->and($response->getContent())->not->toContain('repair-customer-secret@example.test')
        ->and($response->getContent())->not->toContain('repair-technician-secret@example.test')
        ->and($response->getContent())->not->toContain('Private issue description')
        ->and($response->getContent())->not->toContain('Private technician note')
        ->and($response->getContent())->not->toContain('technician_id')
        ->and($response->getContent())->not->toContain('customer_id')
        ->and($response->getContent())->not->toContain('tenant_id')
        ->and($response->getContent())->not->toContain('estimated_cost')
        ->and($response->getContent())->not->toContain('final_cost')
        ->and($response->getContent())->not->toContain('completed_at');

    $page = $this->actingAs($admin, 'web')
        ->withSession(['tenant_context_id' => $tenant->id])
        ->get('http://'.$tenant->domains->first()->domain.'/dashboard');

    $page
        ->assertOk()
        ->assertSee('Repair Device 7')
        ->assertSee('Repair Customer')
        ->assertSee('Repair Technician')
        ->assertSee('recentRepairs', false)
        ->assertSee('repairStatusLabel', false);
});

test('tenant domain and session boundaries isolate snapshots with identical sale and repair ids', function (): void {
    [$tenantA, $adminA] = provisionTestTenant(
        dashboardSnapshotTenantId('isolate-a'),
        dashboardSnapshotDomain('isolate-a'),
    );
    initializeTestTenant($tenantA);
    $saleA = dashboardSnapshotSale($adminA, now(), '11.00', 1);
    $repairA = dashboardSnapshotRepair(
        $adminA,
        now(),
        'Tenant A Repair',
        'pending',
    );
    tenancy()->end();

    [$tenantB, $adminB] = provisionTestTenant(
        dashboardSnapshotTenantId('isolate-b'),
        dashboardSnapshotDomain('isolate-b'),
    );
    initializeTestTenant($tenantB);
    $saleB = dashboardSnapshotSale($adminB, now(), '22.00', 2);
    $repairB = dashboardSnapshotRepair(
        $adminB,
        now(),
        'Tenant B Repair',
        'released',
    );
    tenancy()->end();

    expect($saleA->id)->toBe($saleB->id)
        ->and($repairA->id)->toBe($repairB->id);

    $this->actingAs($adminA, 'web')
        ->withSession(['tenant_context_id' => $tenantA->id])
        ->getJson(dashboardSnapshotUrl($tenantB))
        ->assertForbidden();

    $responseA = $this->actingAs($adminA, 'web')
        ->withSession(['tenant_context_id' => $tenantA->id])
        ->getJson(dashboardSnapshotUrl($tenantA))
        ->assertOk();

    $responseB = $this->actingAs($adminB, 'web')
        ->withSession(['tenant_context_id' => $tenantB->id])
        ->getJson(dashboardSnapshotUrl($tenantB))
        ->assertOk();

    expect($responseA->json('data.sales_today.amount'))->toBe('11.00')
        ->and($responseA->json('data.recent_sales.0.amount'))->toBe('11.00')
        ->and($responseA->json('data.recent_repairs.0.device'))->toBe('Tenant A Repair')
        ->and($responseA->json('data.recent_repairs.0.status'))->toBe('pending')
        ->and($responseB->json('data.sales_today.amount'))->toBe('22.00')
        ->and($responseB->json('data.recent_sales.0.amount'))->toBe('22.00')
        ->and($responseB->json('data.recent_repairs.0.device'))->toBe('Tenant B Repair')
        ->and($responseB->json('data.recent_repairs.0.status'))->toBe('released')
        ->and($responseA->getContent())->not->toContain('Tenant B Repair')
        ->and($responseB->getContent())->not->toContain('Tenant A Repair');
});

test('dashboard snapshot polling is throttled after thirty requests per tenant user', function (): void {
    [$tenant, $admin] = provisionTestTenant(
        dashboardSnapshotTenantId('throttle'),
        dashboardSnapshotDomain('throttle'),
    );
    tenancy()->end();

    $this->actingAs($admin, 'web')
        ->withSession(['tenant_context_id' => $tenant->id]);

    for ($request = 1; $request <= 30; $request++) {
        $this->getJson(dashboardSnapshotUrl($tenant))->assertOk();
    }

    $this->getJson(dashboardSnapshotUrl($tenant))
        ->assertTooManyRequests()
        ->assertHeader('Retry-After');
});

function dashboardSnapshotTenantId(string $label): string
{
    return 'dash_'.Str::slug($label, '_').'_'.Str::lower(Str::random(6));
}

function dashboardSnapshotDomain(string $label): string
{
    return 'dash-'.Str::slug($label).'-'.Str::lower(Str::random(6)).'.test';
}

function dashboardSnapshotUrl(object $tenant): string
{
    return 'http://'.$tenant->domains->first()->domain.'/dashboard/snapshot';
}

function dashboardSnapshotProduct(
    string $name,
    bool $isActive,
    int $stock,
    int $threshold,
): array {
    return [
        'category_id' => null,
        'sku' => Str::upper(Str::random(8)),
        'name' => $name,
        'price' => '10.00',
        'cost' => '5.00',
        'stock' => $stock,
        'low_stock_threshold' => $threshold,
        'uom' => 'piece',
        'alt_uom' => null,
        'alt_factor' => 1,
        'alt_price' => null,
        'is_active' => $isActive,
    ];
}

function dashboardSnapshotSale(
    User $cashier,
    CarbonInterface $createdAt,
    string $amount,
    int $quantity,
    ?Customer $customer = null,
    string $paymentMethod = 'cash',
    ?CarbonInterface $occurredAt = null,
    ?Product $product = null,
): Sale {
    $sale = Sale::query()->forceCreate([
        'cashier_id' => $cashier->id,
        'customer_id' => $customer?->id,
        'quotation_id' => null,
        'subtotal' => $amount,
        'discount_amount' => '0.00',
        'vat_amount' => '0.00',
        'total_amount' => $amount,
        'amount_paid' => $amount,
        'change_amount' => '0.00',
        'payment_method' => $paymentMethod,
        'occurred_at' => $occurredAt,
        'created_at' => $createdAt,
        'updated_at' => $createdAt,
    ]);

    SaleItem::query()->forceCreate([
        'sale_id' => $sale->id,
        'product_id' => $product?->id,
        'name' => 'Snapshot item',
        'uom' => 'piece',
        'quantity' => $quantity,
        'unit_price' => $amount,
        'line_total' => $amount,
        'created_at' => $createdAt,
        'updated_at' => $createdAt,
    ]);

    return $sale;
}

function dashboardSnapshotRepair(
    User $technician,
    CarbonInterface $updatedAt,
    string $device,
    string $status,
    ?Customer $customer = null,
): RepairJob {
    return RepairJob::query()->forceCreate([
        'technician_id' => $technician->id,
        'customer_id' => $customer?->id,
        'device' => $device,
        'issue_description' => 'Private issue description',
        'status' => $status,
        'estimated_cost' => '200.00',
        'final_cost' => '250.00',
        'technician_notes' => 'Private technician note',
        'completed_at' => $status === 'completed' ? $updatedAt : null,
        'created_at' => $updatedAt,
        'updated_at' => $updatedAt,
    ]);
}
