<?php

use App\Actions\Sales\ConvertQuotationAction;
use App\Actions\Sales\CreateQuotationAction;
use App\Http\Requests\Tenant\StoreQuotationRequest;
use App\Models\Product;
use App\Models\Sale;
use App\Models\StockLog;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

afterEach(function (): void {
    $this->travelBack();
});

test('quotation date validation uses today in Manila while UTC is still yesterday', function (mixed $date, bool $accepted): void {
    $this->travelTo(CarbonImmutable::parse('2026-10-06 00:00:00', 'Asia/Manila'));
    expect(now('UTC')->format('Y-m-d'))->toBe('2026-10-05');
    $rules = (new StoreQuotationRequest)->rules()['valid_until'];
    expect(Validator::make(['valid_until' => $date], ['valid_until' => $rules])->passes())->toBe($accepted);
})->with([
    'Manila today' => ['2026-10-06', true],
    'future date' => ['2026-10-07', true],
    'UTC today is Manila yesterday' => ['2026-10-05', false],
    'invalid calendar date' => ['2026-02-30', false],
    'non date-only value' => ['2026-10-06T00:00:00+08:00', false],
    'non padded date' => ['2026-10-6', false],
    'no expiry' => [null, true],
]);

function quotationValidityFixture(): array
{
    $id = 'quote_date_'.Str::lower(Str::random(8));
    [$tenant, $admin] = provisionTestTenant($id, str_replace('_', '-', $id).'.test');
    initializeTestTenant($tenant);
    $product = Product::query()->create(['sku' => 'dated-item', 'name' => 'Dated quotation item', 'uom' => 'piece', 'price' => '10.00', 'cost' => '1.00', 'stock' => 10, 'low_stock_threshold' => 1, 'is_active' => true, 'tracks_stock' => true]);
    $quote = app(CreateQuotationAction::class)->execute(['cart_items' => [['id' => $product->id, 'quantity' => 2]], 'valid_until' => '2026-10-05'], $admin);

    return [$admin, $product, $quote];
}

test('quotation remains convertible through the last microsecond of its Manila date and replays after expiry', function (): void {
    [$admin, $product, $quote] = quotationValidityFixture();
    $this->travelTo(CarbonImmutable::parse('2026-10-05 23:59:59.999999', 'Asia/Manila'));
    $sale = app(ConvertQuotationAction::class)->execute($quote, ['amount_paid' => '30.00'], $admin);
    $this->travelTo(CarbonImmutable::parse('2026-10-06 00:00:00', 'Asia/Manila'));
    $repeat = app(ConvertQuotationAction::class)->execute($quote, ['amount_paid' => '0.00'], $admin);
    expect($repeat->id)->toBe($sale->id)->and(Sale::query()->count())->toBe(1)
        ->and(StockLog::query()->count())->toBe(1)->and($product->fresh()->stock)->toBe(8);
});

test('unconverted quotation expires at Manila midnight with no sale or stock write', function (): void {
    [$admin, $product, $quote] = quotationValidityFixture();
    $this->travelTo(CarbonImmutable::parse('2026-10-06 00:00:00', 'Asia/Manila'));
    expect(fn () => app(ConvertQuotationAction::class)->execute($quote, ['amount_paid' => '30.00'], $admin))->toThrow(ValidationException::class);
    expect(Sale::query()->count())->toBe(0)->and(StockLog::query()->count())->toBe(0)
        ->and($product->fresh()->stock)->toBe(10)->and($quote->fresh()->status)->toBe('draft');
});
