<?php

namespace App\Actions\Sales;

use App\Actions\Inventory\DeliveryLedger;
use App\Exceptions\Sales\OfflineSaleConflict;
use App\Models\Product;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\StockLog;
use App\Models\User;
use App\Support\Sales\ProductSaleIdentity;
use App\Support\Sales\TenantSalesTax;
use App\ValueObjects\Sales\OfflineSaleContext;
use App\ValueObjects\Sales\QuotationSaleContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class RecordSaleAction
{
    private const MAX_MONEY_CENTS = 9_999_999_999;

    public function __construct(
        private readonly TenantSalesTax $tenantSalesTax,
        private readonly DeliveryLedger $deliveryLedger,
    ) {}

    public function execute(
        array $validated,
        User $cashier,
        ?OfflineSaleContext $offlineContext = null,
        ?QuotationSaleContext $quotationContext = null,
    ): Sale {
        if ($offlineContext !== null && $quotationContext !== null) {
            throw ValidationException::withMessages(['quotation' => 'Quotation conversion requires an online connection.']);
        }
        if (($validated['payment_method'] ?? null) !== 'cash') {
            throw ValidationException::withMessages([
                'payment_method' => 'This pilot accepts cash payments only.',
            ]);
        }

        $occurredAt = $offlineContext === null
            ? CarbonImmutable::now('UTC')
            : OfflineSaleContext::parseOccurredAt($validated['occurred_at'] ?? null);

        $quantities = collect($validated['cart_items'])
            ->groupBy('id')
            ->map(fn ($rows) => (int) $rows->sum('quantity'))
            ->sortKeys();

        if ($quantities->contains(fn (int $quantity) => $quantity < 1 || $quantity > 100_000)) {
            throw ValidationException::withMessages(['cart_items' => 'A product quantity is invalid.']);
        }

        return DB::connection('tenant')->transaction(function () use (
            $validated,
            $cashier,
            $quantities,
            $offlineContext,
            $occurredAt,
            $quotationContext,
        ): Sale {
            $taxBasisPoints = $this->tenantSalesTax->currentBasisPoints();
            $products = Product::query()
                ->whereIn('id', $quantities->keys())
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            if ($offlineContext !== null) {
                $conflicts = $this->offlineConflicts($quantities, $products, $offlineContext);
                if ($offlineContext->expectedTaxBasisPoints !== $taxBasisPoints) {
                    array_unshift($conflicts, [
                        'type' => 'tax_changed',
                        'expected_tax_basis_points' => $offlineContext->expectedTaxBasisPoints,
                        'current_tax_basis_points' => $taxBasisPoints,
                    ]);
                }
                if ($conflicts !== []) {
                    throw OfflineSaleConflict::sale($conflicts);
                }
            } elseif ($products->count() !== $quantities->count()) {
                throw ValidationException::withMessages(['cart_items' => 'One or more cart items are unavailable.']);
            }

            if ($quotationContext !== null) {
                if ($quotationContext->expectedTaxBasisPoints !== $taxBasisPoints) {
                    throw ValidationException::withMessages(['quotation' => 'This quotation includes a historical tax calculation. Create a new quotation before recording the sale.']);
                }
                if (count($quotationContext->lines) !== $quantities->count()) {
                    throw ValidationException::withMessages(['quotation' => 'The quotation no longer matches the current catalog. Create a revised quotation before converting it.']);
                }
                foreach ($products as $product) {
                    $line = $quotationContext->lines[$product->id] ?? null;
                    if ($line === null
                        || $line['unitPriceCents'] !== $this->moneyToCents($product->price, 'quotation')
                        || ! hash_equals($line['identityVersion'], ProductSaleIdentity::version($product))
                        || $line['tracksStock'] !== (bool) $product->tracks_stock) {
                        throw ValidationException::withMessages(['quotation' => 'A quoted item changed. Create a revised quotation before converting it.']);
                    }
                }
            }

            $subtotalCents = 0;
            $items = [];

            foreach ($quantities as $productId => $quantity) {
                $product = $products->get($productId);

                if (! $product->is_active || $product->is_draft || ($product->tracks_stock && $product->stock < $quantity)) {
                    throw ValidationException::withMessages(['cart_items' => 'One or more cart items are unavailable or out of stock.']);
                }

                $unitPriceCents = $this->moneyToCents($product->price, 'cart_items');
                if ($unitPriceCents > intdiv(self::MAX_MONEY_CENTS, $quantity)) {
                    throw ValidationException::withMessages(['cart_items' => 'The sale total exceeds the supported limit.']);
                }

                $lineTotalCents = $unitPriceCents * $quantity;
                if ($lineTotalCents > self::MAX_MONEY_CENTS - $subtotalCents) {
                    throw ValidationException::withMessages(['cart_items' => 'The sale total exceeds the supported limit.']);
                }

                $subtotalCents += $lineTotalCents;

                $items[] = compact('product', 'quantity', 'unitPriceCents', 'lineTotalCents');
            }

            $discountType = $validated['discount_type'] ?? 'amount';
            if (! in_array($discountType, ['amount', 'percent'], true)) {
                throw ValidationException::withMessages(['discount_type' => 'Choose a fixed amount or percentage discount.']);
            }
            $discountValue = $this->moneyToCents($validated['discount'] ?? '0', 'discount');
            if ($discountType === 'percent' && $discountValue > 10_000) {
                throw ValidationException::withMessages(['discount' => 'The percentage discount may not exceed 100%.']);
            }
            $discountCents = $discountType === 'percent'
                ? intdiv(($subtotalCents * $discountValue) + 5_000, 10_000)
                : $discountValue;
            if ($discountCents > $subtotalCents) {
                throw ValidationException::withMessages(['discount' => 'The discount may not exceed the subtotal.']);
            }

            $laborCents = $quotationContext?->laborCents ?? 0;
            if ($laborCents < 0 || $laborCents > self::MAX_MONEY_CENTS - ($subtotalCents - $discountCents)) {
                throw ValidationException::withMessages(['quotation' => 'The sale total exceeds the supported limit.']);
            }
            $taxBaseCents = $subtotalCents - $discountCents + $laborCents;
            $vatCents = intdiv(($taxBaseCents * $taxBasisPoints) + 5_000, 10_000);
            if ($vatCents > self::MAX_MONEY_CENTS - $taxBaseCents) {
                throw ValidationException::withMessages(['cart_items' => 'The sale total exceeds the supported limit.']);
            }

            $totalCents = $taxBaseCents + $vatCents;
            $submittedPaidCents = $this->moneyToCents($validated['amount_paid'], 'amount_paid');
            if ($submittedPaidCents < $totalCents) {
                throw ValidationException::withMessages(['amount_paid' => 'The amount paid is insufficient.']);
            }

            $amountPaidCents = $submittedPaidCents;
            $changeCents = $amountPaidCents - $totalCents;

            $sale = Sale::create([
                'cashier_id' => $cashier->id,
                'customer_id' => $quotationContext?->customerId,
                'purchaser_name' => trim((string) ($validated['customer_name'] ?? '')) ?: 'Walk-in',
                'quotation_id' => $quotationContext?->quotationId,
                'subtotal' => $this->centsToMoney($subtotalCents),
                'discount_amount' => $this->centsToMoney($discountCents),
                'labor_amount' => $this->centsToMoney($laborCents),
                'vat_amount' => $this->centsToMoney($vatCents),
                'total_amount' => $this->centsToMoney($totalCents),
                'amount_paid' => $this->centsToMoney($amountPaidCents),
                'change_amount' => $this->centsToMoney($changeCents),
                'payment_method' => $validated['payment_method'],
                'client_operation_id' => $offlineContext?->clientOperationId,
                'client_payload_hash' => $offlineContext?->payloadHash,
                'occurred_at' => $occurredAt,
            ]);

            foreach ($items as $item) {
                /** @var Product $product */
                $product = $item['product'];
                $snapshot = $quotationContext?->lines[$product->id] ?? null;

                SaleItem::create([
                    'sale_id' => $sale->id,
                    'product_id' => $product->id,
                    'name' => $snapshot['name'] ?? $product->name,
                    'uom' => $snapshot['uom'] ?? $product->uom,
                    'quantity' => $item['quantity'],
                    'unit_price' => $this->centsToMoney($item['unitPriceCents']),
                    'line_total' => $this->centsToMoney($item['lineTotalCents']),
                    'warranty_days' => (int) $product->warranty_days,
                ]);

                if (! $product->tracks_stock) {
                    continue;
                }

                $this->deliveryLedger->ensureOpening($product);
                $rows = collect($validated['cart_items'])->where('id', $product->id);
                $allocations = $rows->contains(fn (array $row) => array_key_exists('delivery_allocations', $row))
                    ? $rows->flatMap(fn (array $row) => $row['delivery_allocations'] ?? [])->groupBy('delivery_id')
                        ->map(fn ($picks, $deliveryId) => ['delivery_id' => (int) $deliveryId, 'quantity' => (int) $picks->sum('quantity')])->values()->all()
                    : null;
                if ($offlineContext !== null && $occurredAt === null && ($product->tracks_expiry
                    || $product->stockDeliveries()->where(fn ($query) => $query->whereNotNull('received_on')->orWhereNotNull('expires_on'))->lockForUpdate()->first(['id']) !== null)) {
                    throw OfflineSaleConflict::sale([['type' => 'delivery_sale_time_missing', 'product_id' => (int) $product->id,
                        'message' => 'This older saved sale has no checkout time. Keep it saved for manager review.']]);
                }

                $oldStock = (int) $product->stock;
                $newStock = $oldStock - $item['quantity'];
                $product->update(['stock' => $newStock]);

                $stockLog = StockLog::create([
                    'product_id' => $product->id,
                    'action_by' => $cashier->id,
                    'old_stock' => $oldStock,
                    'new_stock' => $newStock,
                    'qty_changed' => -$item['quantity'],
                    'action_type' => 'sale',
                    'note' => 'Sale #'.$sale->id,
                ]);
                try {
                    $this->deliveryLedger->consume($product, $stockLog, $allocations, $occurredAt, true);
                } catch (ValidationException $exception) {
                    if ($offlineContext === null) {
                        throw $exception;
                    }
                    throw OfflineSaleConflict::sale([['type' => 'delivery_allocation_conflict', 'product_id' => (int) $product->id,
                        'delivery_ids' => array_column($allocations ?? [], 'delivery_id'),
                        'delivery_id' => count($allocations ?? []) === 1 ? $allocations[0]['delivery_id'] : null,
                        'message' => collect($exception->errors())->flatten()->first()]]);
                }
            }

            return $sale;
        }, 3);
    }

    /**
     * @param  Collection<int, int>  $quantities
     * @param  Collection<int, Product>  $products
     * @return list<array<string, mixed>>
     */
    private function offlineConflicts(
        Collection $quantities,
        Collection $products,
        OfflineSaleContext $context,
    ): array {
        $conflicts = [];

        foreach ($quantities as $productId => $quantity) {
            /** @var Product|null $product */
            $product = $products->get($productId);
            if ($product === null) {
                $conflicts[] = [
                    'type' => 'product_unavailable',
                    'product_id' => (int) $productId,
                    'requested_quantity' => $quantity,
                ];

                continue;
            }

            $expectedUnitPriceCents = $context->expectedUnitPriceCents((int) $productId);
            $currentUnitPriceCents = $this->moneyToCents($product->price, 'cart_items');

            $expectedIdentity = $context->expectedIdentityVersion((int) $productId);
            if ($expectedIdentity === null || ! hash_equals(ProductSaleIdentity::version($product), $expectedIdentity)) {
                $conflicts[] = [
                    'type' => $expectedIdentity === null ? 'identity_unverified' : 'identity_changed',
                    'product_id' => (int) $productId,
                    'message' => $expectedIdentity === null
                        ? 'This older saved sale has no verified product name/unit snapshot. Keep it saved and export it for manager reconciliation.'
                        : 'The product name, selling unit, or warranty changed after checkout. Keep the original sale saved for review.',
                ];
            }

            if ($expectedUnitPriceCents !== $currentUnitPriceCents) {
                $conflicts[] = [
                    'type' => 'price_changed',
                    'product_id' => (int) $productId,
                    'expected_unit_price' => $this->centsToMoney($expectedUnitPriceCents),
                    'current_unit_price' => $this->centsToMoney($currentUnitPriceCents),
                ];
            }

            if (! $product->is_active || $product->is_draft) {
                $conflicts[] = [
                    'type' => 'product_inactive',
                    'product_id' => (int) $productId,
                    'requested_quantity' => $quantity,
                ];
            }

            if ($product->tracks_stock && $product->stock < $quantity) {
                $conflicts[] = [
                    'type' => 'insufficient_stock',
                    'product_id' => (int) $productId,
                    'requested_quantity' => $quantity,
                    'available_stock' => (int) $product->stock,
                ];
            }
        }

        return $conflicts;
    }

    private function moneyToCents(string|int|float $amount, string $field): int
    {
        $value = (string) $amount;
        if (preg_match('/\A(0|[1-9][0-9]*)(?:\.([0-9]{1,2}))?\z/', $value, $matches) !== 1) {
            throw ValidationException::withMessages([$field => 'Enter a non-negative amount with at most two decimal places.']);
        }

        $whole = ltrim($matches[1], '0');
        $whole = $whole === '' ? '0' : $whole;
        $fraction = str_pad($matches[2] ?? '', 2, '0');

        if (strlen($whole) > 8 || (strlen($whole) === 8 && $whole > '99999999')) {
            throw ValidationException::withMessages([$field => 'The amount may not exceed 99,999,999.99.']);
        }

        $cents = ((int) $whole * 100) + (int) $fraction;
        if ($cents > self::MAX_MONEY_CENTS) {
            throw ValidationException::withMessages([$field => 'The amount may not exceed 99,999,999.99.']);
        }

        return $cents;
    }

    private function centsToMoney(int $cents): string
    {
        return sprintf('%d.%02d', intdiv($cents, 100), $cents % 100);
    }
}
