<?php

use App\Actions\Reports\BuildCalendarSalesReport;
use App\Actions\Sales\RecordSaleAction;
use App\Models\Product;
use App\Models\RmaClaim;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\User;
use App\ValueObjects\Reports\CalendarSalesPeriod;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

beforeEach(function (): void {
    [$this->reportTenant, $this->reportAdmin] = provisionTestTenant(
        'report_'.Str::lower(Str::random(8)), 'report-'.Str::lower(Str::random(8)).'.test',
    );
    initializeTestTenant($this->reportTenant);
    $this->reportProduct = Product::create([
        'sku' => 'REPORT-'.Str::upper(Str::random(5)), 'name' => 'Synthetic report item',
        'price' => '100.00', 'cost' => '50.00', 'stock' => 30,
        'low_stock_threshold' => 1, 'is_active' => true, 'uom' => 'piece',
    ]);
});

function reportSale(Product $product, User $admin, string $localTime, string $customer = 'Report customer', bool $legacy = false): Sale
{
    $sale = app(RecordSaleAction::class)->execute([
        'payment_method' => 'cash', 'amount_paid' => '100.00', 'customer_name' => $customer,
        'cart_items' => [['id' => $product->id, 'quantity' => 1]],
    ], $admin);
    $utc = CarbonImmutable::parse($localTime, CalendarSalesPeriod::TIME_ZONE)->utc()->format('Y-m-d H:i:s');
    $sale->getConnection()->table('sales')->where('id', $sale->id)->update([
        'occurred_at' => $legacy ? null : $utc,
        'created_at' => $utc,
    ]);

    return $sale->fresh();
}

function reportRefund(SaleItem $item, User $admin, string $localTime, string $amount, string $status = 'refunded'): RmaClaim
{
    return RmaClaim::create([
        'sale_item_id' => $item->id, 'created_by' => $admin->id, 'resolved_by' => $admin->id,
        'quantity' => 1, 'reason' => 'Synthetic claim', 'status' => $status,
        'refund_amount' => $amount,
        'resolved_at' => CarbonImmutable::parse($localTime, CalendarSalesPeriod::TIME_ZONE)->utc(),
    ]);
}

test('Manila boundaries, legacy occurrence and later refunds reconcile without multiplying sale totals', function (): void {
    $before = reportSale($this->reportProduct, $this->reportAdmin, '2026-09-30 23:59:59');
    $first = reportSale($this->reportProduct, $this->reportAdmin, '2026-10-01 00:00:00');
    reportSale($this->reportProduct, $this->reportAdmin, '2026-10-31 23:59:59', 'Legacy buyer', true);
    reportSale($this->reportProduct, $this->reportAdmin, '2026-11-01 00:00:00');

    // Two line items and two claims must not duplicate this original sale total.
    $extraItem = SaleItem::create([
        'sale_id' => $first->id, 'name' => 'Additional synthetic line', 'uom' => 'piece',
        'quantity' => 1, 'unit_price' => '0.00', 'line_total' => '0.00',
    ]);
    reportRefund($before->items()->firstOrFail(), $this->reportAdmin, '2026-10-01 12:00:00', '30.00');
    reportRefund($first->items()->firstOrFail(), $this->reportAdmin, '2026-10-02 12:00:00', '10.00');
    reportRefund($extraItem, $this->reportAdmin, '2026-11-01 00:00:00', '5.00');
    reportRefund($extraItem, $this->reportAdmin, '2026-10-03 12:00:00', '99.00', 'replaced');

    $october = app(BuildCalendarSalesReport::class)->summary(CalendarSalesPeriod::fromInput(['period' => 'month', 'month' => '2026-10']), true);
    expect($october['total']['sales_count'])->toBe(2)
        ->and($october['total']['refund_count'])->toBe(2)
        ->and($october['total']['sales'])->toBe('200.00')
        ->and($october['total']['refund'])->toBe('40.00')
        ->and($october['total']['less_refunds'])->toBe('160.00')
        ->and($october['buckets']['2026-10-01']['sales'])->toBe('100.00')
        ->and($october['buckets']['2026-10-01']['refund'])->toBe('30.00');

    $november = app(BuildCalendarSalesReport::class)->summary(CalendarSalesPeriod::fromInput(['period' => 'month', 'month' => '2026-11']), true);
    expect($november['total']['sales'])->toBe('100.00')
        ->and($november['total']['refund'])->toBe('5.00');
});

test('preview, print and CSV share selected period and exclude other tenant customers', function (): void {
    $sale = reportSale($this->reportProduct, $this->reportAdmin, '2026-10-21 09:00:00', '=2+2');
    reportRefund($sale->items()->firstOrFail(), $this->reportAdmin, '2026-10-21 11:00:00', '25.00');
    tenancy()->end();
    [$otherTenant, $otherAdmin] = provisionTestTenant('report_other_'.Str::lower(Str::random(8)), 'other-'.Str::lower(Str::random(8)).'.test');
    initializeTestTenant($otherTenant);
    $otherProduct = Product::create(['sku' => 'OTHER-REPORT', 'name' => 'Other tenant product', 'price' => 100, 'cost' => 0, 'stock' => 10, 'is_active' => true]);
    reportSale($otherProduct, $otherAdmin, '2026-10-21 09:00:00', 'PRIVATE OTHER TENANT');
    tenancy()->end();
    $url = 'http://'.$this->reportTenant->domains->first()->domain;
    $query = '?period=day&date=2026-10-21&include_refunds=1';

    $this->actingAs($this->reportAdmin, 'web')->withSession(['tenant_context_id' => $this->reportTenant->id])
        ->get($url.'/sales/reports'.$query)->assertOk()->assertSee('100.00')->assertSee('25.00')->assertSee('75.00')
        ->assertSee('include_refunds=1', false)->assertDontSee('PRIVATE OTHER TENANT');
    $this->actingAs($this->reportAdmin, 'web')->withSession(['tenant_context_id' => $this->reportTenant->id])
        ->get($url.'/sales/reports/print'.$query)->assertOk()->assertSee('75.00')->assertSee('Asia/Manila')->assertDontSee('PRIVATE OTHER TENANT');
    $csv = $this->actingAs($this->reportAdmin, 'web')->withSession(['tenant_context_id' => $this->reportTenant->id])
        ->get($url.'/sales/reports/csv'.$query)->assertOk()->streamedContent();
    expect($csv)->toContain('Asia/Manila')->toContain('2026-10-21')->toContain("'=2+2")
        ->toContain('100.00')->toContain('25.00')->not->toContain('PRIVATE OTHER TENANT');
    $this->get('http://'.$otherTenant->domains->first()->domain.'/sales/reports'.$query)
        ->assertForbidden();
});

test('leap day and year boundaries use original occurrence despite delayed creation and retain signed amounts', function (): void {
    $before = reportSale($this->reportProduct, $this->reportAdmin, '2023-12-31 23:59:59');
    $newYear = reportSale($this->reportProduct, $this->reportAdmin, '2024-01-01 00:00:00');
    $leap = reportSale($this->reportProduct, $this->reportAdmin, '2024-02-29 23:59:59');
    reportSale($this->reportProduct, $this->reportAdmin, '2024-03-01 00:00:00');
    reportSale($this->reportProduct, $this->reportAdmin, '2025-01-01 00:00:00');
    $leap->getConnection()->table('sales')->where('id', $leap->id)->update([
        'created_at' => '2026-10-21 12:00:00', 'discount_amount' => '-5.25', 'total_amount' => '-10.25',
    ]);
    reportRefund($before->items()->firstOrFail(), $this->reportAdmin, '2024-01-01 00:00:00', '5.25');
    reportRefund($newYear->items()->firstOrFail(), $this->reportAdmin, '2025-01-01 00:00:00', '2.00');
    $report = app(BuildCalendarSalesReport::class);
    $leapDay = $report->summary(CalendarSalesPeriod::fromInput(['period' => 'day', 'date' => '2024-02-29']));
    expect($leapDay['total']['sales_count'])->toBe(1)->and($leapDay['total']['sales'])->toBe('-10.25')
        ->and($leapDay['total']['discount'])->toBe('-5.25');
    $year = $report->summary(CalendarSalesPeriod::fromInput(['period' => 'year', 'year' => '2024']), true);
    expect($year['buckets'])->toHaveCount(12)->and($year['total']['sales_count'])->toBe(3)
        ->and($year['total']['sales'])->toBe('189.75')->and($year['total']['refund'])->toBe('5.25')
        ->and($year['total']['less_refunds'])->toBe('184.50')
        ->and($year['buckets']['2024-02']['sales'])->toBe('-10.25');
    $month = $report->summary(CalendarSalesPeriod::fromInput(['period' => 'month', 'month' => '2024-02']));
    expect($month['buckets'])->toHaveCount(29);
});

test('report CSV exports every event beyond pagination and chunk boundaries with matching totals', function (): void {
    $rows = [];
    for ($index = 0; $index < 510; $index++) {
        $rows[] = ['cashier_id' => $this->reportAdmin->id, 'purchaser_name' => 'Chunk customer '.$index,
            'subtotal' => '1.25', 'discount_amount' => 0, 'labor_amount' => 0, 'vat_amount' => 0,
            'total_amount' => '1.25', 'amount_paid' => '2.00', 'change_amount' => '0.75', 'payment_method' => 'cash',
            'occurred_at' => '2026-10-21 01:00:00', 'created_at' => '2026-10-21 01:00:00', 'updated_at' => '2026-10-21 01:00:00'];
    }
    Sale::query()->insert($rows);
    $url = 'http://'.$this->reportTenant->domains->first()->domain;
    tenancy()->end();
    $this->actingAs($this->reportAdmin, 'web')->withSession(['tenant_context_id' => $this->reportTenant->id]);
    $preview = $this->get($url.'/sales/reports?period=day&date=2026-10-21')->assertOk();
    expect($preview->viewData('events')->total())->toBe(510)->and($preview->viewData('events')->count())->toBe(25)
        ->and($preview->viewData('summary')['total']['sales'])->toBe('637.50');
    $csv = $this->get($url.'/sales/reports/csv?period=day&date=2026-10-21')->assertOk()->streamedContent();
    expect(substr_count($csv, 'Chunk customer'))->toBe(510)->and($csv)->toContain('Chunk customer 509');
    $this->get($url.'/sales/reports/print?period=day&date=2026-10-21')->assertOk()->assertSee('Chunk customer 509')->assertSee('637.50');
});

test('report access is shop-admin only and selectors reject invalid calendar dates', function (): void {
    $cashier = User::create(['name' => 'Report cashier', 'email' => 'report-cashier@test.invalid', 'password' => 'password', 'role' => 'cashier', 'is_active' => true]);
    $url = 'http://'.$this->reportTenant->domains->first()->domain.'/sales/reports';
    foreach ([$url, $url.'/print', $url.'/csv'] as $path) {
        $this->actingAs($cashier, 'web')->withSession(['tenant_context_id' => $this->reportTenant->id])
            ->get($path.'?period=day&date=2026-10-21')->assertForbidden();
    }
    $this->actingAs($this->reportAdmin, 'web')->withSession(['tenant_context_id' => $this->reportTenant->id])
        ->getJson($url.'?period=day&date=2026-02-30')->assertUnprocessable();
    $this->actingAs($this->reportAdmin, 'web')->withSession(['tenant_context_id' => $this->reportTenant->id])
        ->get($url.'?period=year&year=2025')->assertOk()->assertSee('No sales in this period.', false);
});

test('cash refunds are opt-in across preview print and CSV without changing stored sales or claims', function (): void {
    $sale = reportSale($this->reportProduct, $this->reportAdmin, '2026-10-21 09:00:00');
    $refund = reportRefund($sale->items()->firstOrFail(), $this->reportAdmin, '2026-10-22 11:00:00', '25.00');
    $originalSale = $sale->getAttributes();
    $originalRefund = $refund->fresh()->getAttributes();
    $url = 'http://'.$this->reportTenant->domains->first()->domain.'/sales/reports';
    tenancy()->end();
    $this->actingAs($this->reportAdmin, 'web')->withSession(['tenant_context_id' => $this->reportTenant->id]);

    foreach (['?period=month&month=2026-10', '?period=year&year=2026'] as $query) {
        foreach (['', '&include_refunds=0'] as $salesOnly) {
            $preview = $this->get($url.$query.$salesOnly)->assertOk()->assertSee('Sales only')
                ->assertDontSee('After refunds')->assertDontSee('25.00');
            expect($preview->viewData('includeRefunds'))->toBeFalse()
                ->and($preview->viewData('summary')['total']['sales'])->toBe('100.00')
                ->and($preview->viewData('summary')['total']['refund_count'])->toBe(0);
            $this->get($url.'/print'.$query.$salesOnly)->assertOk()->assertSee('Sales only')
                ->assertDontSee('After refunds')->assertDontSee('25.00');
            $csv = $this->get($url.'/csv'.$query.$salesOnly)->assertOk()->streamedContent();
            expect($csv)->toContain('Excluded')->not->toContain('Cash refund amount')->not->toContain('25.00');
        }
        $preview = $this->get($url.$query.'&include_refunds=1')->assertOk()->assertSee('After refunds')->assertSee('75.00');
        expect($preview->viewData('includeRefunds'))->toBeTrue()
            ->and($preview->viewData('summary')['total']['refund_count'])->toBe(1);
        $this->get($url.'/print'.$query.'&include_refunds=1')->assertOk()->assertSee('After refunds')->assertSee('75.00');
        $csv = $this->get($url.'/csv'.$query.'&include_refunds=1')->assertOk()->streamedContent();
        expect($csv)->toContain('Included')->toContain('Cash refund amount')->toContain('25.00');
    }

    $refundDay = '?period=day&date=2026-10-22';
    $preview = $this->get($url.$refundDay)->assertOk()->assertSee('No sales in this period.');
    expect($preview->viewData('events')->total())->toBe(0);
    $preview = $this->get($url.$refundDay.'&include_refunds=1')->assertOk()->assertSee('-25.00');
    expect($preview->viewData('events')->total())->toBe(1)
        ->and($preview->viewData('events')->first()['type'])->toBe('refund');
    foreach (['', '/print', '/csv'] as $path) {
        $this->getJson($url.$path.'?period=day&include_refunds=invalid')->assertUnprocessable();
    }
    $this->reportTenant->run(function () use ($sale, $refund, $originalSale, $originalRefund): void {
        expect(Sale::findOrFail($sale->id)->getAttributes())->toBe($originalSale)
            ->and(RmaClaim::findOrFail($refund->id)->getAttributes())->toBe($originalRefund);
    });
});
