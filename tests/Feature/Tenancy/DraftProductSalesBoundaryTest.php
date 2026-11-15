<?php

use App\Actions\Imports\ConfirmInventoryImportAction;
use App\Actions\Imports\PrepareInventoryImportAction;
use App\Actions\Sales\ConvertQuotationAction;
use App\Actions\Sales\CreateQuotationAction;
use App\Actions\Sales\ProcessRmaClaimAction;
use App\Actions\Sales\RecordSaleAction;
use App\Enums\InventoryImportBatchStatus;
use App\Enums\InventoryImportDuplicateStrategy;
use App\Exceptions\Imports\InventoryImportWorkflowException;
use App\Models\Product;
use App\Models\Quotation;
use App\Models\Sale;
use App\Models\StockLog;
use App\Support\Sales\ProductSaleIdentity;
use App\ValueObjects\Imports\InventoryImportSource;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

function draftSalesFixture(): array
{
    $suffix = Str::lower(Str::random(8));
    [$tenant, $admin] = provisionTestTenant('draft_sales_'.$suffix, 'draft-sales-'.$suffix.'.test');
    initializeTestTenant($tenant);
    $product = Product::create(['sku' => 'DRAFT-SKU', 'name' => 'Synthetic draft', 'price' => '10.00',
        'cost' => '5.00', 'stock' => 5, 'low_stock_threshold' => 1, 'tracks_stock' => true,
        'is_active' => true, 'warranty_days' => 30]);
    $product->forceFill(['is_draft' => true])->save();

    return [$tenant, $admin, $product];
}

test('drafts are excluded from catalogs and rejected by online and offline checkout and quotations', function (): void {
    [$tenant, $admin, $draft] = draftSalesFixture();
    $published = Product::create(['sku' => 'PUBLISHED', 'name' => 'Synthetic published', 'price' => '10.00',
        'stock' => 5, 'tracks_stock' => true, 'is_active' => true]);
    $payload = ['client_operation_id' => (string) Str::uuid(), 'expected_tax_basis_points' => 0,
        'payment_method' => 'cash', 'amount_paid' => '20.00', 'discount' => '0.00',
        'cart_items' => [['id' => $draft->id, 'quantity' => 1, 'expected_unit_price' => '10.00',
            'expected_identity_version' => ProductSaleIdentity::version($draft)]]];
    tenancy()->end();
    $base = 'http://'.$tenant->domains->first()->domain;
    $this->actingAs($admin, 'web')->withSession(['tenant_context_id' => $tenant->id]);
    $this->get($base.'/sales/create')->assertOk()->assertSee('Synthetic published')->assertDontSee('Synthetic draft');
    $this->get($base.'/quotations/create')->assertOk()->assertSee('Synthetic published')->assertDontSee('Synthetic draft');
    $this->getJson($base.'/sales/offline-catalog')->assertOk()->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $published->id);
    $this->postJson($base.'/sales/offline-sync', $payload)->assertConflict()
        ->assertJsonFragment(['type' => 'product_inactive', 'product_id' => $draft->id]);
    $this->post($base.'/sales', ['payment_method' => 'cash', 'amount_paid' => '20.00',
        'cart_items' => [['id' => $draft->id, 'quantity' => 1]]])->assertSessionHasErrors('cart_items');
    $this->post($base.'/quotations', ['customer_name' => 'Synthetic customer',
        'cart_items' => [['id' => $draft->id, 'quantity' => 1]]])->assertSessionHasErrors('cart_items');
    initializeTestTenant($tenant);
    expect(Sale::count())->toBe(0)->and(Quotation::count())->toBe(0)
        ->and(StockLog::count())->toBe(0)->and($draft->fresh()->stock)->toBe(5);
    tenancy()->end();
});

test('a draft cannot convert an earlier quotation or serve as a replacement while receipt snapshots remain readable', function (): void {
    [$tenant, $admin, $product] = draftSalesFixture();
    $product->forceFill(['is_draft' => false])->save();
    $quote = app(CreateQuotationAction::class)->execute(['cart_items' => [['id' => $product->id, 'quantity' => 1]]], $admin);
    $sale = app(RecordSaleAction::class)->execute(['payment_method' => 'cash', 'amount_paid' => '20.00',
        'cart_items' => [['id' => $product->id, 'quantity' => 1]]], $admin);
    $claim = app(ProcessRmaClaimAction::class)->create(['sale_item_id' => $sale->items()->firstOrFail()->id,
        'quantity' => 1, 'reason' => 'Synthetic issue', 'warranty_verified' => true,
        'submission_uuid' => (string) Str::uuid()], $admin);
    $product->forceFill(['is_draft' => true])->save();
    expect(fn () => app(ConvertQuotationAction::class)->execute($quote, ['amount_paid' => '20.00'], $admin))
        ->toThrow(ValidationException::class);
    expect(fn () => app(ProcessRmaClaimAction::class)->resolve($claim, ['decision' => 'replaced',
        'replacement_source' => 'shop_stock', 'replacement_product_id' => $product->id,
        'resolution_notes' => 'Synthetic replacement'], $admin))->toThrow(ValidationException::class);
    expect($claim->fresh()->status)->toBe('pending')->and($product->fresh()->stock)->toBe(4)
        ->and(Sale::count())->toBe(1)->and($sale->items()->firstOrFail()->name)->toBe('Synthetic draft');
    tenancy()->end();
    $this->actingAs($admin, 'web')->withSession(['tenant_context_id' => $tenant->id])
        ->get('http://'.$tenant->domains->first()->domain.'/sales/'.$sale->id.'/receipt')->assertOk()->assertSee('Synthetic draft');
});

test('updating an imported SKU cannot overwrite a draft and rolls back the batch', function (): void {
    [$tenant, $admin, $draft] = draftSalesFixture();
    $filename = 'inventory.csv';
    $incoming = 'incoming/'.Str::uuid().'/'.$filename;
    Storage::disk('local')->put($incoming, "sku,name,price,category,cost,opening_stock\nNEW-SKU,New item,12.00,Office,6.00,2\ndraft-sku,Overwrite,99.00,Office,44.00,9\n");
    $source = new InventoryImportSource(Storage::disk('local')->path($incoming), $filename, Storage::disk('local')->path(''));
    $batch = app(PrepareInventoryImportAction::class)->execute($source, $filename, $admin, InventoryImportDuplicateStrategy::Update);
    expect(fn () => app(ConfirmInventoryImportAction::class)->execute((string) $batch->id, $admin))
        ->toThrow(InventoryImportWorkflowException::class);
    expect($batch->fresh()->status)->toBe(InventoryImportBatchStatus::Failed)
        ->and($batch->fresh()->safe_failure_code)->toBe('draft_product')
        ->and($draft->fresh()->name)->toBe('Synthetic draft')->and($draft->fresh()->is_draft)->toBeTrue()
        ->and($draft->fresh()->stock)->toBe(5)->and(Product::where('sku', 'NEW-SKU')->exists())->toBeFalse()
        ->and(StockLog::count())->toBe(0);
    tenancy()->end();
});
