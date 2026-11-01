<?php

use App\Actions\Sales\RecordSaleAction;
use App\Models\Customer;
use App\Models\Product;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\StockLog;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

test('sales search matches references saved product and service names and customers within cashier scope', function (): void {
    $suffix = Str::lower(Str::random(8));
    [$tenant, $admin] = provisionTestTenant('sale_search_'.$suffix, 'sale-search-'.$suffix.'.test');
    initializeTestTenant($tenant);
    $cashier = User::create(['name' => 'Search cashier', 'email' => 'cashier@search.test', 'password' => 'password', 'role' => 'cashier', 'is_active' => true]);
    $other = User::create(['name' => 'Other cashier', 'email' => 'other@search.test', 'password' => 'password', 'role' => 'cashier', 'is_active' => true]);
    $product = Product::create(['sku' => 'SEARCH-SSD', 'name' => 'Office SSD', 'price' => '25.50', 'cost' => '10.00', 'stock' => 10, 'low_stock_threshold' => 1, 'is_active' => true]);
    $service = Product::create(['sku' => 'SEARCH-SERVICE', 'name' => 'SSD installation service', 'price' => '10.00', 'cost' => '0.00', 'stock' => 0, 'tracks_stock' => false, 'is_active' => true]);
    $record = app(RecordSaleAction::class);
    $first = $record->execute([
        'customer_name' => 'Alice Retail', 'payment_method' => 'cash', 'amount_paid' => '100.00',
        'cart_items' => [['id' => $product->id, 'quantity' => 1], ['id' => $service->id, 'quantity' => 1]],
    ], $cashier);
    $second = $record->execute([
        'customer_name' => 'Bob Retail', 'payment_method' => 'cash', 'amount_paid' => '100.00',
        'cart_items' => [['id' => $product->id, 'quantity' => 1]],
    ], $other);
    $third = $record->execute([
        'payment_method' => 'cash', 'amount_paid' => '100.00',
        'cart_items' => [['id' => $service->id, 'quantity' => 1]],
    ], $other);
    $customer = Customer::create(['name' => 'Linked Customer']);
    DB::connection('tenant')->table('sales')->where('id', $first->id)->update(['occurred_at' => '2026-10-31 16:30:00']);
    DB::connection('tenant')->table('sales')->where('id', $second->id)->update(['occurred_at' => null, 'created_at' => '2026-10-31 15:30:00']);
    DB::connection('tenant')->table('sales')->where('id', $third->id)->update(['customer_id' => $customer->id, 'purchaser_name' => null]);
    $undated = Sale::query()->forceCreate(['id' => 2_176_782_336, 'cashier_id' => $other->id, 'purchaser_name' => 'Undated legacy', 'total_amount' => '0.00', 'payment_method' => 'cash']);
    DB::connection('tenant')->table('sales')->where('id', $undated->id)->update(['occurred_at' => null, 'created_at' => null]);
    $first->refresh();
    $second->refresh();
    $undated->refresh();
    $reference = $first->order_reference;
    $otherReference = $second->order_reference;
    $undatedReference = $undated->order_reference;
    expect($reference)->toStartWith('ORD-20261101-')
        ->and($otherReference)->toStartWith('ORD-20261031-')
        ->and($undatedReference)->toBe('ORD-UNDATED-1000000');
    $product->update(['name' => 'Renamed current catalog']);
    $url = 'http://'.$tenant->domains->first()->domain.'/sales';
    tenancy()->end();

    $this->actingAs($admin, 'web')->withSession(['tenant_context_id' => $tenant->id]);
    foreach ([
        [$reference, [$first->id]],
        ['#'.strtolower($reference), [$first->id]],
        ['ORD-20261101-', [$first->id]],
        [substr($reference, -6), [$first->id]],
        [$otherReference, [$second->id]],
        [$undatedReference, [$undated->id]],
        ['1000000', [$undated->id]],
        ['Office SSD', [$first->id, $second->id]],
        ['SSD', [$first->id, $second->id, $third->id]],
        ['installation', [$first->id, $third->id]],
        ['Alice Retail', [$first->id]],
        ['Linked Customer', [$third->id]],
        ['Renamed current catalog', []],
        [str_replace('20261101', '20261031', $reference), []],
        ['No matching item', []],
        ["' OR 1=1 --", []],
        ['#', []],
    ] as [$search, $expectedIds]) {
        $response = $this->get($url.'?'.http_build_query(['q' => $search, 'sort' => 'oldest', 'per_page' => 10]))->assertOk();
        $sales = $response->viewData('sales');
        expect($sales->total())->toBe(count($expectedIds));
        expect($sales->getCollection()->pluck('id')->sort()->values()->all())->toBe(collect($expectedIds)->sort()->values()->all());
        if ($search === 'SSD') {
            expect((float) $response->viewData('salesTotalAmount'))->toBe(71.0)
                ->and($sales->url(2))->toContain('q=SSD', 'sort=oldest', 'per_page=10', 'page=2');
            $response->assertSee('Search transactions')->assertSee('Order ref, customer or item');
        }
    }

    $this->actingAs($cashier, 'web')->withSession(['tenant_context_id' => $tenant->id]);
    foreach ([['SSD', [$first->id]], [$otherReference, []], ['Linked Customer', []]] as [$search, $expectedIds]) {
        $response = $this->get($url.'?'.http_build_query(['q' => $search]))->assertOk();
        expect($response->viewData('sales')->getCollection()->pluck('id')->all())->toBe($expectedIds);
    }

    initializeTestTenant($tenant);
    expect(Sale::count())->toBe(4)
        ->and(SaleItem::count())->toBe(4)
        ->and(StockLog::where('action_type', 'sale')->count())->toBe(2)
        ->and((int) $product->fresh()->stock)->toBe(8)
        ->and((int) $service->fresh()->stock)->toBe(0);
});
