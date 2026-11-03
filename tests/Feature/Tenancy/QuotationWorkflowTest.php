<?php

use App\Actions\Sales\ConvertQuotationAction;
use App\Actions\Sales\CreateQuotationAction;
use App\Models\Customer;
use App\Models\Product;
use App\Models\Quotation;
use App\Models\Sale;
use App\Models\StockLog;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

function quotationFixture(): array
{
    $id = 'quote_'.Str::lower(Str::random(10));
    [$tenant,$admin] = provisionTestTenant($id, str_replace('_', '-', $id).'.test');
    initializeTestTenant($tenant);
    $product = Product::query()->create(['sku' => 'quote-item', 'name' => 'Paper print', 'uom' => 'sheet', 'price' => '10.25', 'cost' => '1.00', 'stock' => 10, 'low_stock_threshold' => 1, 'is_active' => true, 'tracks_stock' => true]);

    return [$tenant, $admin, $product];
}
function saveTestQuote(User $user, Product $product): Quotation
{
    return app(CreateQuotationAction::class)->execute(['cart_items' => [['id' => $product->id, 'quantity' => 2]], 'labor' => '5.25', 'discount' => '1.00'], $user);
}

test('quotation route requires a name for walk-ins and uses the selected customer name', function (): void {
    [$tenant, $admin, $product] = quotationFixture();
    $customer = Customer::query()->create(['name' => 'Saved Customer']);
    $url = 'http://'.$tenant->domains->first()->domain.'/quotations';
    $data = ['cart_items' => [['id' => $product->id, 'quantity' => 1]]];
    tenancy()->end();

    $this->actingAs($admin, 'web')->withSession(['tenant_context_id' => $tenant->id])
        ->post($url, $data)->assertSessionHasErrors('customer_name');
    $this->post($url, $data + ['customer_id' => $customer->id, 'customer_name' => ''])
        ->assertSessionHasNoErrors()->assertRedirect();

    initializeTestTenant($tenant);
    expect(Quotation::query()->count())->toBe(1);
    $quote = Quotation::query()->firstOrFail();
    expect($quote->customer_id)->toBe($customer->id)
        ->and($quote->customer_name)->toBe('Saved Customer');
});

test('quotation creation hides the saved-customer selector when no profiles exist', function (): void {
    [$tenant, $admin] = quotationFixture();
    $url = 'http://'.$tenant->domains->first()->domain.'/quotations/create';
    tenancy()->end();

    $this->actingAs($admin, 'web')->withSession(['tenant_context_id' => $tenant->id])
        ->get($url)->assertOk()->assertDontSee('name="customer_id"', false)
        ->assertSee('name="customer_name"', false);
});

test('quotation shows the cash-sale dialog and prints labor only when charged', function (): void {
    [$tenant, $admin, $product] = quotationFixture();
    $withoutLabor = app(CreateQuotationAction::class)->execute([
        'cart_items' => [['id' => $product->id, 'quantity' => 1]],
    ], $admin);
    $withLabor = app(CreateQuotationAction::class)->execute([
        'cart_items' => [['id' => $product->id, 'quantity' => 1]],
        'labor' => '500.00',
    ], $admin);
    $base = 'http://'.$tenant->domains->first()->domain.'/quotations/';
    tenancy()->end();
    $this->actingAs($admin, 'web')->withSession(['tenant_context_id' => $tenant->id]);

    $this->get($base.$withoutLabor->id)->assertOk()
        ->assertSee('id="quotation-payment"', false)->assertDontSee('Labor charge');
    $this->get($base.$withoutLabor->id.'/print')->assertOk()->assertDontSee('Labor charge')
        ->assertSee('Preview / print PDF')->assertDontSee('window.print()', false);
    $this->get($base.$withLabor->id)->assertOk()->assertSee('Labor charge');
    $this->get($base.$withLabor->id.'/print')->assertOk()->assertSee('Labor charge');
});

test('failed cash conversion reopens the payment dialog with the entered amount', function (): void {
    [$tenant, $admin, $product] = quotationFixture();
    $quote = saveTestQuote($admin, $product);
    $url = 'http://'.$tenant->domains->first()->domain.'/quotations/'.$quote->id;
    tenancy()->end();
    $this->actingAs($admin, 'web')->withSession(['tenant_context_id' => $tenant->id]);

    $this->withHeader('Referer', $url)->post($url.'/convert', [
        'amount_paid' => '1.00',
        'confirmed' => '1',
    ])->assertRedirect($url)->assertSessionHasErrors('amount_paid');
    $this->withCookie(config('session.cookie'), session()->getId())->get($url)->assertOk()
        ->assertSee('if (true) $el.showModal()', false)
        ->assertSee('1.00', false)
        ->assertSee('The amount paid is insufficient.');
});

test('printed quotation omits retired platform credit for legacy enabled tenants', function (): void {
    [$tenant, $admin, $product] = quotationFixture();
    $tenant->update(['quotation_platform_credit' => true]);
    $quote = saveTestQuote($admin, $product);
    $url = 'http://'.$tenant->domains->first()->domain.'/quotations/'.$quote->id.'/print';
    tenancy()->end();

    $this->actingAs($admin, 'web')->withSession(['tenant_context_id' => $tenant->id])
        ->get($url)->assertOk()->assertDontSee('Prepared with MTP');
});

test('quotation labor and discount survive conversion without VAT or duplicate stock writes', function (): void {
    [$tenant,$admin,$product] = quotationFixture();
    $quote = saveTestQuote($admin, $product);
    expect($quote->subtotal)->toBe('20.50')->and($quote->vat_amount)->toBe('0.00')->and($quote->total_amount)->toBe('24.75')
        ->and($product->fresh()->stock)->toBe(10)->and(StockLog::query()->count())->toBe(0);
    $sale = app(ConvertQuotationAction::class)->execute($quote, ['amount_paid' => '30.00'], $admin);
    $repeat = app(ConvertQuotationAction::class)->execute($quote, ['amount_paid' => '0.00'], $admin);
    expect($repeat->id)->toBe($sale->id)->and($sale->total_amount)->toBe('24.75')->and($sale->labor_amount)->toBe('5.25')
        ->and($sale->change_amount)->toBe('5.25')->and($sale->quotation_id)->toBe($quote->id)
        ->and($product->fresh()->stock)->toBe(8)->and(Sale::query()->count())->toBe(1)->and(StockLog::query()->count())->toBe(1);
});

test('untracked quoted service converts without stock changes or stock logs', function (): void {
    [$tenant,$admin,$product] = quotationFixture();
    $product->update(['tracks_stock' => false, 'stock' => 0]);
    $quote = saveTestQuote($admin, $product);
    app(ConvertQuotationAction::class)->execute($quote, ['amount_paid' => '30.00'], $admin);
    expect($product->fresh()->stock)->toBe(0)->and(StockLog::query()->count())->toBe(0);
});

test('quotation creation rejects tracked items beyond available stock but accepts untracked services', function (): void {
    [$tenant, $admin, $product] = quotationFixture();
    $product->update(['stock' => 1]);

    expect(fn () => app(CreateQuotationAction::class)->execute(['cart_items' => [['id' => $product->id, 'quantity' => 2]]], $admin))
        ->toThrow(ValidationException::class);
    expect(Quotation::query()->count())->toBe(0);

    $product->update(['tracks_stock' => false, 'stock' => 0]);
    $quote = app(CreateQuotationAction::class)->execute([
        'cart_items' => [['id' => $product->id, 'quantity' => 3]],
        'discount' => '',
        'labor' => '',
    ], $admin);
    expect($quote->total_amount)->toBe('30.75')
        ->and($quote->discount_amount)->toBe('0.00')
        ->and($quote->labor_amount)->toBe('0.00')
        ->and($product->fresh()->stock)->toBe(0);
});

test('quotation list filters derived expiry and sorts customer names', function (): void {
    [$tenant, $admin, $product] = quotationFixture();
    $alice = app(CreateQuotationAction::class)->execute(['cart_items' => [['id' => $product->id, 'quantity' => 1]], 'customer_name' => 'Alice'], $admin);
    $bob = app(CreateQuotationAction::class)->execute(['cart_items' => [['id' => $product->id, 'quantity' => 1]], 'customer_name' => 'Bob'], $admin);
    DB::connection('tenant')->table('quotations')->where('id', $alice->id)->update(['valid_until' => now('Asia/Manila')->subDay()->toDateString()]);
    tenancy()->end();
    $base = 'http://'.$tenant->domains->first()->domain.'/quotations';
    $this->actingAs($admin, 'web')->withSession(['tenant_context_id' => $tenant->id]);

    $this->get($base.'?status=expired')->assertOk()->assertSee($alice->quote_no)->assertDontSee($bob->quote_no);
    $this->get($base.'?status=pending')->assertOk()->assertSee($bob->quote_no)->assertDontSee($alice->quote_no);
    $this->get($base.'?sort=name_asc')->assertOk()->assertSeeInOrder([$alice->quote_no, $bob->quote_no]);
});

test('changed quotation identity price mode and insufficient stock require review and rollback', function (array $change): void {
    [$tenant,$admin,$product] = quotationFixture();
    $quote = saveTestQuote($admin, $product);
    $product->update($change);
    expect(fn () => app(ConvertQuotationAction::class)->execute($quote, ['amount_paid' => '30.00'], $admin))->toThrow(ValidationException::class);
    expect(Sale::query()->count())->toBe(0)->and(StockLog::query()->count())->toBe(0)->and($quote->fresh()->status)->toBe('draft');
})->with([[['name' => 'Renamed item']], [['price' => '12.00']], [['tracks_stock' => false]], [['stock' => 1]]]);

test('quotation snapshots reject edits and render original product after catalog changes', function (): void {
    [$tenant,$admin,$product] = quotationFixture();
    $quote = saveTestQuote($admin, $product);
    $product->update(['name' => 'New catalog name']);
    expect(fn () => $quote->update(['labor_amount' => '99.00']))->toThrow(LogicException::class);
    tenancy()->end();
    $this->actingAs($admin, 'web')->withSession(['tenant_context_id' => $tenant->id])->get('http://'.$tenant->domains->first()->domain.'/quotations/'.$quote->id.'/print')->assertOk()->assertSee('Paper print')->assertSee($tenant->shop_name)->assertDontSee('New catalog name');
});

test('cashiers can create view and convert quotations while technicians cannot', function (): void {
    [$tenant,$admin,$product] = quotationFixture();
    $quote = saveTestQuote($admin, $product);
    $cashier = User::query()->create(['name' => 'Cashier', 'email' => 'cashier@quote.test', 'password' => 'password', 'role' => 'cashier', 'is_active' => true]);
    $tech = User::query()->create(['name' => 'Technician', 'email' => 'tech@quote.test', 'password' => 'password', 'role' => 'technician', 'is_active' => true]);
    expect($cashier->can('view', $quote))->toBeTrue()->and($cashier->can('convert', $quote))->toBeTrue()->and($cashier->can('create', Quotation::class))->toBeTrue()
        ->and($tech->can('view', $quote))->toBeFalse()->and($tech->can('create', Quotation::class))->toBeFalse();
});

test('cashier creates a draft quotation through the UI without charging or reducing stock', function (): void {
    [$tenant, $admin, $product] = quotationFixture();
    $cashier = User::query()->create(['name' => 'Cashier', 'email' => 'cashier@quote.test', 'password' => 'password', 'role' => 'cashier', 'is_active' => true]);
    $customer = Customer::query()->create(['name' => 'Saved Buyer']);
    $base = 'http://'.$tenant->domains->first()->domain.'/quotations';
    tenancy()->end();

    $this->actingAs($cashier, 'web')->withSession(['tenant_context_id' => $tenant->id]);
    $this->get($base)->assertOk()->assertSee('New quotation');
    $this->get($base.'/create')->assertOk()->assertSee('Saved Buyer');
    $shopOrigin = 'http://'.$tenant->domains->first()->domain;
    $this->get($shopOrigin.'/products/create')->assertForbidden();
    $this->get($shopOrigin.'/customers')->assertForbidden();
    $this->get($shopOrigin.'/staff')->assertForbidden();
    $this->post($base, [
        'customer_id' => $customer->id,
        'customer_name' => '',
        'cart_items' => [['id' => $product->id, 'quantity' => 2]],
        'discount' => '1.00',
        'labor' => '5.25',
    ])->assertRedirect()->assertSessionHasNoErrors();

    initializeTestTenant($tenant);
    $quote = Quotation::query()->with('items')->sole();
    expect($quote->created_by)->toBe($cashier->id)
        ->and($quote->status)->toBe('draft')
        ->and($quote->customer_id)->toBe($customer->id)
        ->and($quote->customer_name)->toBe('Saved Buyer')
        ->and($quote->subtotal)->toBe('20.50')
        ->and($quote->discount_amount)->toBe('1.00')
        ->and($quote->labor_amount)->toBe('5.25')
        ->and($quote->total_amount)->toBe('24.75')
        ->and($quote->items->sole()->unit_price)->toBe('10.25')
        ->and($product->fresh()->stock)->toBe(10)
        ->and(Sale::query()->count())->toBe(0)
        ->and(StockLog::query()->count())->toBe(0);

    $sale = app(ConvertQuotationAction::class)->execute($quote, ['amount_paid' => '30.00'], $cashier);
    $repeat = app(ConvertQuotationAction::class)->execute($quote, ['amount_paid' => '0.00'], $cashier);
    expect($repeat->id)->toBe($sale->id)
        ->and($sale->cashier_id)->toBe($cashier->id)
        ->and($sale->quotation_id)->toBe($quote->id)
        ->and($product->fresh()->stock)->toBe(8)
        ->and(Sale::query()->count())->toBe(1)
        ->and(StockLog::query()->count())->toBe(1);
});

test('cashier quotation POST rejects client prices and foreign tenant product IDs', function (): void {
    [$tenant, $admin, $product] = quotationFixture();
    $cashier = User::query()->create(['name' => 'Cashier', 'email' => 'cashier@quote.test', 'password' => 'password', 'role' => 'cashier', 'is_active' => true]);
    $url = 'http://'.$tenant->domains->first()->domain.'/quotations';
    tenancy()->end();

    $this->actingAs($cashier, 'web')->withSession(['tenant_context_id' => $tenant->id]);
    $this->post($url, [
        'customer_name' => 'Buyer',
        'cart_items' => [['id' => $product->id, 'quantity' => 1, 'unit_price' => '0.01']],
    ])->assertSessionHasErrors('cart_items.0');

    $id = 'quote_b_'.Str::lower(Str::random(8));
    [$other] = provisionTestTenant($id, str_replace('_', '-', $id).'.test');
    initializeTestTenant($other);
    $otherCustomer = Customer::query()->create(['name' => 'Other shop customer']);
    Product::query()->create(['sku' => 'foreign-quote-first', 'name' => 'Other first item', 'uom' => 'pc', 'price' => '99.00', 'stock' => 3, 'is_active' => true, 'tracks_stock' => true]);
    $otherProduct = Product::query()->create(['sku' => 'foreign-quote-item', 'name' => 'Other shop item', 'uom' => 'pc', 'price' => '99.00', 'stock' => 3, 'is_active' => true, 'tracks_stock' => true]);
    tenancy()->end();

    $this->post($url, [
        'customer_name' => 'Buyer',
        'cart_items' => [['id' => $otherProduct->id, 'quantity' => 1]],
    ])->assertSessionHasErrors('cart_items.0.id');
    $this->post($url, [
        'customer_id' => $otherCustomer->id,
        'customer_name' => '',
        'cart_items' => [['id' => $product->id, 'quantity' => 1]],
    ])->assertSessionHasErrors('customer_id');

    initializeTestTenant($tenant);
    expect(Quotation::query()->count())->toBe(0)
        ->and(Sale::query()->count())->toBe(0)
        ->and(StockLog::query()->count())->toBe(0)
        ->and($product->fresh()->stock)->toBe(10);
});

test('technician cannot open or submit a quotation', function (): void {
    [$tenant, $admin, $product] = quotationFixture();
    $technician = User::query()->create(['name' => 'Technician', 'email' => 'tech@quote.test', 'password' => 'password', 'role' => 'technician', 'is_active' => true]);
    $base = 'http://'.$tenant->domains->first()->domain.'/quotations';
    tenancy()->end();

    $this->actingAs($technician, 'web')->withSession(['tenant_context_id' => $tenant->id]);
    $this->get($base.'/create')->assertForbidden();
    $this->post($base, [
        'customer_name' => 'Buyer',
        'cart_items' => [['id' => $product->id, 'quantity' => 1]],
    ])->assertForbidden();

    initializeTestTenant($tenant);
    expect(Quotation::query()->count())->toBe(0)->and($product->fresh()->stock)->toBe(10);
});

test('other tenant cannot view a quotation model', function (): void {
    [$tenant,$admin,$product] = quotationFixture();
    $quote = saveTestQuote($admin, $product);
    tenancy()->end();
    $id = 'quote_b_'.Str::lower(Str::random(8));
    [$other,$otherAdmin] = provisionTestTenant($id, str_replace('_', '-', $id).'.test');
    initializeTestTenant($other);
    expect($otherAdmin->can('view', $quote))->toBeFalse();
});

test('historical taxed quotation and insufficient cash cannot partially convert a quotation', function (): void {
    [$tenant,$admin,$product] = quotationFixture();
    $quote = saveTestQuote($admin, $product);
    expect(fn () => app(ConvertQuotationAction::class)->execute($quote, ['amount_paid' => '1.00'], $admin))->toThrow(ValidationException::class);
    DB::connection('tenant')->table('quotations')->where('id', $quote->id)->update(['tax_basis_points' => 1200, 'vat_amount' => '2.97', 'total_amount' => '27.72']);
    expect(fn () => app(ConvertQuotationAction::class)->execute($quote, ['amount_paid' => '30.00'], $admin))->toThrow(ValidationException::class);
    expect(Sale::query()->count())->toBe(0)->and(StockLog::query()->count())->toBe(0)->and($product->fresh()->stock)->toBe(10)->and($quote->fresh()->status)->toBe('draft');
});

test('percentage discount and typed customer name are snapshotted on conversion', function (): void {
    [$tenant, $admin, $product] = quotationFixture();
    $quote = app(CreateQuotationAction::class)->execute([
        'cart_items' => [['id' => $product->id, 'quantity' => 2]],
        'customer_name' => 'Ana Reyes',
        'discount_type' => 'percent',
        'discount' => '10.00',
    ], $admin);
    expect($quote->discount_type)->toBe('percent')->and($quote->discount_amount)->toBe('2.05')
        ->and($quote->total_amount)->toBe('18.45')->and($quote->customer_name)->toBe('Ana Reyes');
    $sale = app(ConvertQuotationAction::class)->execute($quote, ['amount_paid' => '20.00'], $admin);
    expect($sale->purchaser_name)->toBe('Ana Reyes')->and($sale->vat_amount)->toBe('0.00');
});
