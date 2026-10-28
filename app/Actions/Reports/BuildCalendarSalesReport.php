<?php

namespace App\Actions\Reports;

use App\Models\RmaClaim;
use App\Models\Sale;
use App\Support\Sales\OrderReference;
use App\ValueObjects\Reports\CalendarSalesPeriod;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Pagination\LengthAwarePaginator;

final class BuildCalendarSalesReport
{
    public function events(CalendarSalesPeriod $period, bool $includeRefunds = false): Builder
    {
        $sales = Sale::query()->occurredBetween($period->utcStart(), $period->utcEnd())->toBase()
            ->selectRaw("'sale' as event_type, sales.id as event_id, COALESCE(sales.occurred_at, sales.created_at) as event_at, sales.id as sale_id, COALESCE(sales.occurred_at, sales.created_at) as original_at, sales.purchaser_name as purchaser_name, sales.payment_method as payment_method, sales.subtotal as subtotal, sales.discount_amount as discount_amount, sales.labor_amount as labor_amount, sales.vat_amount as vat_amount, sales.total_amount as sale_amount, NULL as refund_amount");

        if ($includeRefunds) {
            $refunds = RmaClaim::query()->toBase()
                ->join('sale_items', 'sale_items.id', '=', 'rma_claims.sale_item_id')
                ->join('sales', 'sales.id', '=', 'sale_items.sale_id')
                ->where('rma_claims.status', 'refunded')
                ->where('rma_claims.resolved_at', '>=', $period->utcStart())
                ->where('rma_claims.resolved_at', '<', $period->utcEnd())
                ->selectRaw("'refund' as event_type, rma_claims.id as event_id, rma_claims.resolved_at as event_at, sales.id as sale_id, COALESCE(sales.occurred_at, sales.created_at) as original_at, sales.purchaser_name as purchaser_name, NULL as payment_method, NULL as subtotal, NULL as discount_amount, NULL as labor_amount, NULL as vat_amount, NULL as sale_amount, rma_claims.refund_amount as refund_amount");
            $sales->unionAll($refunds);
        }

        return Sale::query()->getConnection()->query()
            ->fromSub($sales, 'events')
            ->orderBy('event_at')
            ->orderBy('event_type')
            ->orderBy('event_id');
    }

    public function summary(CalendarSalesPeriod $period, bool $includeRefunds = false): array
    {
        $total = $this->emptyAmounts();
        $buckets = [];
        if ($period->unit !== 'day') {
            for ($cursor = $period->start; $cursor->lessThan($period->end); $cursor = $period->unit === 'year' ? $cursor->addMonth() : $cursor->addDay()) {
                $key = $cursor->format($period->unit === 'year' ? 'Y-m' : 'Y-m-d');
                $buckets[$key] = ['label' => $cursor->format($period->unit === 'year' ? 'F' : 'M j'), ...$this->emptyAmounts()];
            }
        }

        foreach ($this->events($period, $includeRefunds)->lazy(500) as $event) {
            $this->accumulate($total, $event);
            if ($period->unit !== 'day') {
                $local = CarbonImmutable::parse($event->event_at, 'UTC')->setTimezone(CalendarSalesPeriod::TIME_ZONE);
                $key = $local->format($period->unit === 'year' ? 'Y-m' : 'Y-m-d');
                $this->accumulate($buckets[$key], $event);
            }
        }

        return ['total' => $this->displayAmounts($total), 'buckets' => array_map($this->displayAmounts(...), $buckets)];
    }

    public function page(CalendarSalesPeriod $period, bool $includeRefunds = false): LengthAwarePaginator
    {
        return $this->events($period, $includeRefunds)->paginate(25)->through(fn (object $event): array => $this->formatEvent($event));
    }

    public function formatEvent(object $event): array
    {
        $originalAt = CarbonImmutable::parse($event->original_at, 'UTC');

        return [
            'type' => $event->event_type,
            'time' => CarbonImmutable::parse($event->event_at, 'UTC')->setTimezone(CalendarSalesPeriod::TIME_ZONE)->format('Y-m-d H:i:s'),
            'reference' => OrderReference::format((string) $event->sale_id, $originalAt),
            'customer' => $event->purchaser_name ?: 'Walk-in',
            'payment_method' => $event->payment_method,
            'subtotal' => $event->subtotal,
            'discount' => $event->discount_amount,
            'labor' => $event->labor_amount,
            'tax' => $event->vat_amount,
            'sale_amount' => $event->sale_amount,
            'refund_amount' => $event->refund_amount,
        ];
    }

    private function emptyAmounts(): array
    {
        return ['sales_count' => 0, 'refund_count' => 0, 'subtotal_cents' => 0, 'discount_cents' => 0, 'labor_cents' => 0, 'tax_cents' => 0, 'sales_cents' => 0, 'refund_cents' => 0];
    }

    private function accumulate(array &$amounts, object $event): void
    {
        if ($event->event_type === 'sale') {
            $amounts['sales_count']++;
            foreach (['subtotal' => 'subtotal_cents', 'discount_amount' => 'discount_cents', 'labor_amount' => 'labor_cents', 'vat_amount' => 'tax_cents', 'sale_amount' => 'sales_cents'] as $field => $key) {
                $amounts[$key] += $this->cents($event->{$field});
            }
        } else {
            $amounts['refund_count']++;
            $amounts['refund_cents'] += $this->cents($event->refund_amount);
        }
    }

    private function displayAmounts(array $amounts): array
    {
        $lessRefundsCents = $amounts['sales_cents'] - $amounts['refund_cents'];
        foreach (['subtotal', 'discount', 'labor', 'tax', 'sales', 'refund'] as $name) {
            $amounts[$name] = number_format($amounts[$name.'_cents'] / 100, 2, '.', '');
            unset($amounts[$name.'_cents']);
        }
        $amounts['less_refunds'] = number_format($lessRefundsCents / 100, 2, '.', '');

        return $amounts;
    }

    private function cents(string|float|int|null $amount): int
    {
        if ($amount === null) {
            return 0;
        }
        $value = (string) $amount;
        $negative = str_starts_with($value, '-');
        [$whole, $fraction] = array_pad(explode('.', ltrim($value, '-'), 2), 2, '');
        $cents = ((int) $whole * 100) + (int) str_pad(substr($fraction, 0, 2), 2, '0');

        return $negative ? -$cents : $cents;
    }
}
