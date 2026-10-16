<?php

declare(strict_types=1);

namespace App\ValueObjects\Sales;

use App\Models\Sale;

final readonly class OfflineSaleSyncResult
{
    public function __construct(
        public Sale $sale,
        public bool $replayed,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function responseData(): array
    {
        return [
            'client_operation_id' => (string) $this->sale->client_operation_id,
            'sale_id' => (int) $this->sale->getKey(),
            'order_reference' => $this->sale->order_reference,
            'replayed' => $this->replayed,
            'cashier_id' => (int) $this->sale->cashier_id,
            'purchaser_name' => (string) $this->sale->purchaser_name,
            'payment_method' => (string) $this->sale->payment_method,
            'subtotal' => (string) $this->sale->subtotal,
            'discount_amount' => (string) $this->sale->discount_amount,
            'vat_amount' => (string) $this->sale->vat_amount,
            'total_amount' => (string) $this->sale->total_amount,
            'amount_paid' => (string) $this->sale->amount_paid,
            'change_amount' => (string) $this->sale->change_amount,
            'occurred_at' => $this->sale->saleTime()?->utc()->format('Y-m-d\TH:i:s.v\Z'),
            'created_at' => $this->sale->created_at?->toIso8601String(),
            'items' => $this->sale->items
                ->sortBy('id')
                ->values()
                ->map(static fn ($item): array => [
                    'product_id' => $item->product_id === null ? null : (int) $item->product_id,
                    'name' => (string) $item->name,
                    'uom' => $item->uom === null ? null : (string) $item->uom,
                    'quantity' => (int) $item->quantity,
                    'unit_price' => (string) $item->unit_price,
                    'line_total' => (string) $item->line_total,
                    'warranty_days' => $item->warranty_days === null ? null : (int) $item->warranty_days,
                ])
                ->all(),
        ];
    }
}
