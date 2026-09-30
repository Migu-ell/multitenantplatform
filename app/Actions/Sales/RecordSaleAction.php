<?php

namespace App\Actions\Sales;

use App\Exceptions\Sales\OfflineSaleConflict;
use App\Models\Product;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\StockLog;
use App\Models\User;
use App\Support\Sales\TenantSalesTax;
use App\ValueObjects\Sales\OfflineSaleContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class RecordSaleAction
{
    private const MAX_MONEY_CENTS = 9_999_999_999;

    public function __construct(
        private readonly TenantSalesTax $tenantSalesTax,
    ) {}

    public function execute(
        array $validated,
        User $cashier,
        ?OfflineSaleContext $offlineContext = null,
    ): Sale {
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

            $subtotalCents = 0;
            $items = [];

            foreach ($quantities as $productId => $quantity) {
                $product = $products->get($productId);

                if (! $product->is_active || $product->stock < $quantity) {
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

            $taxBaseCents = $subtotalCents - $discountCents;
            $vatCents = intdiv(($taxBaseCents * $taxBasisPoints) + 5_000, 10_000);
            if ($vatCents > self::MAX_MONEY_CENTS - $taxBaseCents) {
                throw ValidationException::withMessages(['cart_items' => 'The sale total exceeds the supported limit.']);
            }

            $totalCents = $taxBaseCents + $vatCents;
            $submittedPaidCents = $this->moneyToCents($validated['amount_paid'], 'amount_paid');
            $isCash = $validated['payment_method'] === 'cash';

            if ($isCash && $submittedPaidCents < $totalCents) {
                throw ValidationException::withMessages(['amount_paid' => 'The amount paid is insufficient.']);
            }

            $amountPaidCents = $isCash ? $submittedPaidCents : $totalCents;
            $changeCents = $isCash ? $amountPaidCents - $totalCents : 0;

            $sale = Sale::create([
                'cashier_id' => $cashier->id,
                'customer_id' => null,
                'subtotal' => $this->centsToMoney($subtotalCents),
                'discount_amount' => $this->centsToMoney($discountCents),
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
                $newStock = $product->stock - $item['quantity'];

                SaleItem::create([
                    'sale_id' => $sale->id,
                    'product_id' => $product->id,
                    'name' => $product->name,
                    'uom' => $product->uom,
                    'quantity' => $item['quantity'],
                    'unit_price' => $this->centsToMoney($item['unitPriceCents']),
                    'line_total' => $this->centsToMoney($item['lineTotalCents']),
                ]);

                $product->update(['stock' => $newStock]);

                StockLog::create([
                    'product_id' => $product->id,
                    'action_by' => $cashier->id,
                    'old_stock' => $product->stock + $item['quantity'],
                    'new_stock' => $newStock,
                    'qty_changed' => -$item['quantity'],
                    'action_type' => 'sale',
                    'note' => 'Sale #'.$sale->id,
                ]);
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

            if ($expectedUnitPriceCents !== $currentUnitPriceCents) {
                $conflicts[] = [
                    'type' => 'price_changed',
                    'product_id' => (int) $productId,
                    'expected_unit_price' => $this->centsToMoney($expectedUnitPriceCents),
                    'current_unit_price' => $this->centsToMoney($currentUnitPriceCents),
                ];
            }

            if (! $product->is_active) {
                $conflicts[] = [
                    'type' => 'product_inactive',
                    'product_id' => (int) $productId,
                    'requested_quantity' => $quantity,
                ];
            }

            if ($product->stock < $quantity) {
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
