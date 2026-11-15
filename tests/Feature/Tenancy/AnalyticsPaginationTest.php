<?php

use App\Models\Product;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\Tenant;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

afterEach(function (): void {
    Carbon::setTestNow();
});

test('stock movement threshold is tenant specific, authorized, and consistent at boundaries', function (): void {
    Carbon::setTestNow(CarbonImmutable::parse('2026-10-10 04:00:00', 'UTC'));
    $suffix = Str::lower(Str::random(8));
    [$first, $admin] = provisionTestTenant('movement_a_'.$suffix, 'movement-a-'.$suffix.'.test');
    [$second, $otherAdmin] = provisionTestTenant('movement_b_'.$suffix, 'movement-b-'.$suffix.'.test');
    $base = 'http://'.$first->domains->first()->domain;
    $otherBase = 'http://'.$second->domains->first()->domain;
    $first->setAttribute('ui_theme', 'evergreen');
    $first->setAttribute('preserved_test_metadata', ['pending' => 'keep']);
    $first->save();
    initializeTestTenant($first);
    $cashier = User::create(['name' => 'Cashier', 'email' => 'cashier@'.$first->domains->first()->domain,
        'password' => 'password', 'role' => 'cashier', 'is_active' => true]);
    foreach ([0, 1, 24, 25, 49, 50] as $quantity) {
        $product = Product::create(['sku' => 'BOUND-'.$quantity, 'name' => 'Boundary '.$quantity,
            'price' => '10.00', 'stock' => 5, 'tracks_stock' => true, 'is_active' => true]);
        if ($quantity > 0) {
            analyticsPageSale($admin, $product, $quantity, CarbonImmutable::parse('2026-10-09 03:00:00', 'UTC'));
        }
    }
    tenancy()->end();

    $this->actingAs($admin, 'web')->withSession(['tenant_context_id' => $first->id])
        ->get($base.'/analytics')->assertOk()->assertViewHas('movementThreshold', 50)
        ->assertViewHas('stockCounts', ['fast' => 1, 'slow' => 4, 'dead' => 1]);
    $this->actingAs($admin, 'web')->withSession(['tenant_context_id' => $first->id])
        ->put($base.'/settings/stock-movement', ['stock_movement_threshold' => 25, 'ui_theme' => 'graphite'])
        ->assertRedirect();
    $saved = Tenant::query()->findOrFail($first->id);
    expect($saved->stock_movement_threshold)->toBe(25)
        ->and($saved->ui_theme)->toBe('evergreen')
        ->and($saved->preserved_test_metadata)->toBe(['pending' => 'keep']);
    $this->actingAs($admin, 'web')->withSession(['tenant_context_id' => $first->id])
        ->get($base.'/analytics?movement=fast')->assertOk()
        ->assertViewHas('movementThreshold', 25)
        ->assertViewHas('stockCounts', ['fast' => 3, 'slow' => 2, 'dead' => 1])
        ->assertSee('25+ units sold')->assertSee('1–24 units sold')
        ->assertViewHas('stockMovement', fn ($rows) => $rows->count() === 3 && $rows->every(fn ($row) => $row->velocity >= 25 && $row->fsi_class === 'Fast Moving'));
    $this->actingAs($admin, 'web')->withSession(['tenant_context_id' => $first->id])
        ->get($base.'/analytics?movement=slow')->assertOk()
        ->assertViewHas('stockMovement', fn ($rows) => $rows->count() === 2 && $rows->every(fn ($row) => $row->velocity < 25 && $row->fsi_class === 'Slow Moving'));
    $this->actingAs($otherAdmin, 'web')->withSession(['tenant_context_id' => $second->id])
        ->get($otherBase.'/settings')->assertOk()->assertViewHas('movementThreshold', 50);
    $this->actingAs($cashier, 'web')->withSession(['tenant_context_id' => $first->id])
        ->put($base.'/settings/stock-movement', ['stock_movement_threshold' => 33])->assertForbidden();
    foreach ([0, 1, -1, 1000001, '25.5', 'invalid', null] as $invalid) {
        $this->actingAs($admin, 'web')->withSession(['tenant_context_id' => $first->id])
            ->put($base.'/settings/stock-movement', ['stock_movement_threshold' => $invalid])
            ->assertSessionHasErrors('stock_movement_threshold');
    }
    expect(Tenant::query()->findOrFail($first->id)->stock_movement_threshold)->toBe(25)
        ->and(Tenant::query()->findOrFail($second->id)->stock_movement_threshold)->toBeNull();
});

function analyticsPageSale($admin, Product $product, int $quantity, CarbonImmutable $occurredAt, bool $legacy = false): void
{
    $sale = Sale::query()->create([
        'cashier_id' => $admin->id,
        'subtotal' => '10.00',
        'discount_amount' => '0.00',
        'vat_amount' => '0.00',
        'total_amount' => '10.00',
        'amount_paid' => '10.00',
        'change_amount' => '0.00',
        'payment_method' => 'cash',
        'occurred_at' => $legacy ? null : $occurredAt,
    ]);
    if ($legacy) {
        DB::connection('tenant')->table('sales')->where('id', $sale->id)
            ->update(['created_at' => $occurredAt->utc()->format('Y-m-d H:i:s')]);
    }
    SaleItem::query()->create([
        'sale_id' => $sale->id,
        'product_id' => $product->id,
        'name' => $product->name,
        'uom' => 'piece',
        'quantity' => $quantity,
        'unit_price' => '10.00',
        'line_total' => '10.00',
    ]);
}

test('analytics classifies bounded active stock rows by recorded occurrence and keeps independent pages', function (): void {
    Carbon::setTestNow(CarbonImmutable::parse('2026-10-10 04:00:00', 'UTC'));
    config()->set('services.ml_forecasting_enabled', true);
    $suffix = Str::lower(Str::random(8));
    [$tenant, $admin] = provisionTestTenant('analytics_page_'.$suffix, 'analytics-page-'.$suffix.'.test');
    initializeTestTenant($tenant);

    $products = [];
    for ($number = 1; $number <= 18; $number++) {
        $products[] = Product::query()->create([
            'sku' => sprintf('SYN-AN-%02d', $number),
            'name' => sprintf('Synthetic analytics item %02d', $number),
            'price' => '10.00',
            'stock' => 5,
            'tracks_stock' => true,
            'is_active' => true,
        ]);
    }
    $service = Product::query()->create([
        'sku' => 'SYN-AN-SERVICE', 'name' => 'Synthetic analytics service', 'price' => '10.00',
        'stock' => 0, 'tracks_stock' => false, 'is_active' => true,
    ]);
    $archived = Product::query()->create([
        'sku' => 'SYN-AN-ARCHIVED', 'name' => 'Synthetic archived analytics item', 'price' => '10.00',
        'stock' => 5, 'tracks_stock' => true, 'is_active' => false,
    ]);
    $inside = CarbonImmutable::parse('2026-10-09 03:00:00', 'UTC');
    analyticsPageSale($admin, $products[0], 50, $inside);
    analyticsPageSale($admin, $products[1], 2, $inside, true);
    analyticsPageSale($admin, $products[2], 99, CarbonImmutable::parse('2026-09-09 15:59:59', 'UTC'));
    analyticsPageSale($admin, $products[2], 99, CarbonImmutable::parse('2026-10-11 04:00:00', 'UTC'));
    analyticsPageSale($admin, $service, 80, $inside);
    analyticsPageSale($admin, $archived, 80, $inside);
    tenancy()->end();

    $baseUrl = 'http://'.$tenant->domains->first()->domain.'/analytics';
    $response = $this->actingAs($admin, 'web')->withSession(['tenant_context_id' => $tenant->id])
        ->get($baseUrl.'?movement_per_page=10&stock_page=2&forecast_page=2')
        ->assertOk();
    $movement = $response->viewData('stockMovement');
    $catalog = $response->viewData('forecastableProducts');
    expect($response->viewData('stockCounts'))->toBe(['fast' => 1, 'slow' => 1, 'dead' => 16])
        ->and($movement->perPage())->toBe(10)
        ->and($movement->currentPage())->toBe(2)
        ->and($movement->count())->toBe(8)
        ->and($movement->total())->toBe(18)
        ->and($catalog)->toBe([])
        ->and($movement->url(1))->toContain('forecast_page=2')
        ->and($movement->url(1))->toContain('#stock-movement');

    $filtered = $this->actingAs($admin, 'web')->withSession(['tenant_context_id' => $tenant->id])
        ->get($baseUrl.'?movement=fast&movement_q=SYN-AN-01&product_q=SYN-AN-02')
        ->assertOk();
    expect($filtered->viewData('stockMovement')->total())->toBe(1)
        ->and($filtered->viewData('stockMovement')->first()->velocity)->toBe(50)
        ->and($filtered->viewData('stockMovement')->first()->fsi_class)->toBe('Fast Moving')
        ->and($filtered->viewData('forecastableProducts'))->toBe([])
        ->and($filtered->viewData('stockCounts'))->toBe(['fast' => 1, 'slow' => 1, 'dead' => 16]);

    $slow = $this->actingAs($admin, 'web')->withSession(['tenant_context_id' => $tenant->id])
        ->get($baseUrl.'?movement=slow')->assertOk()->viewData('stockMovement');
    expect($slow->total())->toBe(1)
        ->and($slow->first()->velocity)->toBe(2)
        ->and($slow->first()->fsi_class)->toBe('Slow Moving');

    $dead = $this->actingAs($admin, 'web')->withSession(['tenant_context_id' => $tenant->id])
        ->get($baseUrl.'?movement=dead&movement_q=SYN-AN-03')->assertOk()->viewData('stockMovement');
    expect($dead->total())->toBe(1)
        ->and($dead->first()->velocity)->toBe(0)
        ->and($dead->first()->fsi_class)->toBe('Dead Stock');
});
