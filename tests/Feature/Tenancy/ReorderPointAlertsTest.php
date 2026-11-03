<?php

use App\Models\Product;
use App\Models\User;
use Illuminate\Support\Str;

test('reorder alerts classify the configured point and paginate independently of stock movement', function (): void {
    $suffix = Str::lower(Str::random(8));
    [$tenant, $admin] = provisionTestTenant('reorder_'.$suffix, 'reorder-'.$suffix.'.test');
    initializeTestTenant($tenant);

    foreach ([
        ['Empty shelf', 0, 0, true, true],
        ['Negative shelf', -2, 3, true, true],
        ['At point', 3, 3, true, true],
        ['Below point', 1, 3, true, true],
        ['Above point', 4, 3, true, true],
        ['Archived empty', 0, 3, false, true],
        ['Untracked service', 0, 3, true, false],
    ] as [$name, $stock, $point, $active, $tracked]) {
        Product::query()->create([
            'sku' => 'RP-'.Str::slug($name), 'name' => $name, 'price' => '10.00',
            'stock' => $stock, 'low_stock_threshold' => $point,
            'is_active' => $active, 'tracks_stock' => $tracked,
        ]);
    }
    for ($number = 1; $number <= 11; $number++) {
        Product::query()->create([
            'sku' => sprintf('RP-SAFE-%02d', $number),
            'name' => sprintf('Safe product %02d', $number), 'price' => '10.00',
            'stock' => 10, 'low_stock_threshold' => 3,
            'is_active' => true, 'tracks_stock' => true,
        ]);
    }
    tenancy()->end();

    $url = 'http://'.$tenant->domains->first()->domain.'/analytics';
    $response = $this->actingAs($admin, 'web')->withSession(['tenant_context_id' => $tenant->id])
        ->get($url.'?reorder_per_page=10&reorder_page=2&stock_page=2&movement=dead')
        ->assertOk()->assertSee('Reorder alerts')->assertSee('Analytics');
    $page = $response->viewData('reorderProducts');
    expect($response->viewData('reorderCounts'))->toBe(['all' => 16, 'out' => 2, 'reorder' => 2, 'above' => 12])
        ->and($page->perPage())->toBe(10)
        ->and($page->currentPage())->toBe(2)
        ->and($page->count())->toBe(6)
        ->and($page->total())->toBe(16)
        ->and($page->url(1))->toContain('stock_page=2', 'movement=dead', '#reorder-alerts')
        ->and($response->viewData('stockMovement')->currentPage())->toBe(2);

    foreach (['out' => ['Empty shelf', 'Negative shelf'], 'reorder' => ['At point', 'Below point']] as $status => $names) {
        $filtered = $this->actingAs($admin, 'web')->withSession(['tenant_context_id' => $tenant->id])
            ->get($url.'?reorder='.$status.'&movement=dead')->assertOk();
        expect($filtered->viewData('reorderProducts')->pluck('name')->sort()->values()->all())
            ->toBe(collect($names)->sort()->values()->all())
            ->and($filtered->viewData('reorderCounts'))->toBe(['all' => 16, 'out' => 2, 'reorder' => 2, 'above' => 12]);
    }

    $this->actingAs($admin, 'web')->withSession(['tenant_context_id' => $tenant->id])
        ->get($url.'?reorder=above&reorder_q=RP-SAFE-11&movement_q=other')
        ->assertOk()
        ->assertViewHas('reorderProducts', fn ($page) => $page->total() === 1 && $page->first()->sku === 'RP-SAFE-11')
        ->assertSee('name="movement_q" value="other"', false);
    $this->actingAs($admin, 'web')->withSession(['tenant_context_id' => $tenant->id])
        ->getJson($url.'?reorder=unknown')->assertUnprocessable()->assertJsonValidationErrors('reorder');
});

test('reorder alerts remain within the shop and its administrator role', function (): void {
    $suffix = Str::lower(Str::random(8));
    [$first, $firstAdmin] = provisionTestTenant('reorder_a_'.$suffix, 'reorder-a-'.$suffix.'.test');
    [$second, $secondAdmin] = provisionTestTenant('reorder_b_'.$suffix, 'reorder-b-'.$suffix.'.test');
    initializeTestTenant($first);
    Product::query()->create(['sku' => 'FIRST-ONLY', 'name' => 'First shop item', 'price' => '10.00', 'stock' => 0, 'low_stock_threshold' => 3, 'is_active' => true, 'tracks_stock' => true]);
    $cashier = User::query()->create(['name' => 'Shop cashier', 'email' => 'cashier@reorder-a-'.$suffix.'.test', 'password' => 'password', 'role' => 'cashier', 'is_active' => true]);
    tenancy()->end();
    initializeTestTenant($second);
    Product::query()->create(['sku' => 'SECOND-ONLY', 'name' => 'Second shop item', 'price' => '10.00', 'stock' => 8, 'low_stock_threshold' => 3, 'is_active' => true, 'tracks_stock' => true]);
    tenancy()->end();

    $firstUrl = 'http://'.$first->domains->first()->domain.'/analytics';
    $secondUrl = 'http://'.$second->domains->first()->domain.'/analytics';
    $this->actingAs($firstAdmin, 'web')->withSession(['tenant_context_id' => $first->id])
        ->get($firstUrl)->assertOk()
        ->assertViewHas('reorderCounts', ['all' => 1, 'out' => 1, 'reorder' => 0, 'above' => 0])
        ->assertSee('First shop item')->assertDontSee('Second shop item');
    $this->actingAs($secondAdmin, 'web')->withSession(['tenant_context_id' => $second->id])
        ->get($secondUrl)->assertOk()
        ->assertViewHas('reorderCounts', ['all' => 1, 'out' => 0, 'reorder' => 0, 'above' => 1])
        ->assertSee('Second shop item')->assertDontSee('First shop item');
    $this->actingAs($cashier, 'web')->withSession(['tenant_context_id' => $first->id])
        ->get($firstUrl)->assertForbidden();
});
