<?php

declare(strict_types=1);

namespace App\Actions\Sales;

use App\Exceptions\Sales\OfflineSaleConflict;
use App\Models\Sale;
use App\Models\User;
use App\Support\Sales\TenantSalesTax;
use App\ValueObjects\Sales\OfflineSaleContext;
use App\ValueObjects\Sales\OfflineSaleSyncResult;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class SyncOfflineSaleAction
{
    private const MAX_MONEY_CENTS = 9_999_999_999;

    public function __construct(
        private readonly RecordSaleAction $recordSale,
    ) {}

    public function execute(array $validated, User $cashier): OfflineSaleSyncResult
    {
        if (($validated['payment_method'] ?? null) !== 'cash') {
            throw ValidationException::withMessages([
                'payment_method' => 'Offline sales must use cash payment.',
            ]);
        }

        $clientOperationId = Str::lower((string) ($validated['client_operation_id'] ?? ''));
        if (! Str::isUuid($clientOperationId)) {
            throw ValidationException::withMessages([
                'client_operation_id' => 'The client operation ID must be a valid UUID.',
            ]);
        }

        $occurredAt = OfflineSaleContext::parseOccurredAt($validated['occurred_at'] ?? null);
        [$payloadHash, $preTimestampPayloadHash, $legacyPayloadHash, $expectedTaxBasisPoints, $expectedUnitPriceCents, $expectedIdentityVersions] = $this->canonicalPayload($validated, $cashier, $occurredAt?->format('Y-m-d\TH:i:s.v\Z'));
        $context = new OfflineSaleContext(
            $clientOperationId,
            $payloadHash,
            $expectedTaxBasisPoints,
            $expectedUnitPriceCents,
            $expectedIdentityVersions,
        );

        if ($existing = $this->findExisting($clientOperationId)) {
            return $this->replay($existing, $cashier, $payloadHash, $preTimestampPayloadHash, $legacyPayloadHash);
        }

        try {
            $sale = $this->recordSale->execute($validated, $cashier, $context);

            return new OfflineSaleSyncResult($this->loadItems($sale), false);
        } catch (OfflineSaleConflict|UniqueConstraintViolationException|ValidationException $exception) {
            if ($existing = $this->findExisting($clientOperationId)) {
                return $this->replay($existing, $cashier, $payloadHash, $preTimestampPayloadHash, $legacyPayloadHash);
            }

            throw $exception;
        }
    }

    /**
     * @return array{0: string, 1: string, 2: ?string, 3: int, 4: array<int, int>, 5: array<int, ?string>}
     */
    private function canonicalPayload(array $validated, User $cashier, ?string $occurredAt): array
    {
        $expectedTax = $validated['expected_tax_basis_points'] ?? TenantSalesTax::DEFAULT_BASIS_POINTS;
        if ((! is_int($expectedTax) && (! is_string($expectedTax) || preg_match('/\A(0|[1-9][0-9]*)\z/', $expectedTax) !== 1))
            || (int) $expectedTax < 0
            || (int) $expectedTax > 10_000
        ) {
            throw ValidationException::withMessages([
                'expected_tax_basis_points' => 'The expected tax basis points must be an integer from 0 to 10000.',
            ]);
        }
        $expectedTaxBasisPoints = (int) $expectedTax;
        $quantities = [];
        $expectedUnitPriceCents = [];
        $expectedIdentityVersions = [];
        $hasIdentity = false;
        $allocations = [];
        $hasAllocations = false;

        foreach ($validated['cart_items'] ?? [] as $index => $row) {
            if (! is_array($row)) {
                throw ValidationException::withMessages([
                    "cart_items.{$index}" => 'Each cart item must be an object.',
                ]);
            }

            $productId = (int) ($row['id'] ?? 0);
            if (array_key_exists('delivery_allocations', $row)) {
                $hasAllocations = true;
                foreach ($row['delivery_allocations'] as $pick) {
                    $deliveryId = (int) ($pick['delivery_id'] ?? 0);
                    $picked = (int) ($pick['quantity'] ?? 0);
                    if ($deliveryId < 1 || $picked < 1 || $picked > 100_000) {
                        throw ValidationException::withMessages(['cart_items' => 'Choose valid delivery quantities.']);
                    }
                    $allocations[$productId][$deliveryId] = ($allocations[$productId][$deliveryId] ?? 0) + $picked;
                }
            }
            $quantity = (int) ($row['quantity'] ?? 0);
            if ($productId < 1 || $quantity < 1) {
                throw ValidationException::withMessages([
                    "cart_items.{$index}" => 'Each cart item must have a valid product and quantity.',
                ]);
            }

            $expectedPrice = $this->moneyToCents(
                $row['expected_unit_price'] ?? '',
                "cart_items.{$index}.expected_unit_price",
            );

            if (isset($expectedUnitPriceCents[$productId])
                && $expectedUnitPriceCents[$productId] !== $expectedPrice
            ) {
                throw ValidationException::withMessages([
                    'cart_items' => 'Repeated products must use the same expected unit price.',
                ]);
            }

            $expectedUnitPriceCents[$productId] = $expectedPrice;
            $identity = $row['expected_identity_version'] ?? null;
            if (array_key_exists('expected_identity_version', $row)) {
                if (! is_string($identity) || preg_match('/\Av1:[a-f0-9]{64}\z/D', $identity) !== 1) {
                    throw ValidationException::withMessages([
                        "cart_items.{$index}.expected_identity_version" => 'Use the product identity from the saved catalog.',
                    ]);
                }
                $hasIdentity = true;
            }
            if (array_key_exists($productId, $expectedIdentityVersions) && $expectedIdentityVersions[$productId] !== $identity) {
                throw ValidationException::withMessages([
                    'cart_items' => 'Repeated products must use the same expected product identity.',
                ]);
            }
            $expectedIdentityVersions[$productId] = $identity;
            $quantities[$productId] = ($quantities[$productId] ?? 0) + $quantity;
            if ($quantities[$productId] > 100_000) {
                throw ValidationException::withMessages([
                    'cart_items' => 'A product quantity is invalid.',
                ]);
            }
        }

        if ($quantities === []) {
            throw ValidationException::withMessages([
                'cart_items' => 'Add at least one product to the sale.',
            ]);
        }

        ksort($quantities, SORT_NUMERIC);
        ksort($expectedUnitPriceCents, SORT_NUMERIC);

        $items = [];
        foreach ($quantities as $productId => $quantity) {
            $items[] = [
                'product_id' => (int) $productId,
                'quantity' => $quantity,
                'expected_unit_price_cents' => $expectedUnitPriceCents[$productId],
            ];
            if ($hasIdentity) {
                $items[array_key_last($items)]['expected_identity_version'] = $expectedIdentityVersions[$productId];
            }
        }

        if ($hasAllocations) {
            foreach ($items as &$item) {
                $picks = $allocations[$item['product_id']] ?? [];
                ksort($picks, SORT_NUMERIC);
                $item['delivery_allocations'] = [];
                foreach ($picks as $deliveryId => $quantity) {
                    $item['delivery_allocations'][] = ['delivery_id' => (int) $deliveryId, 'quantity' => $quantity];
                }
            }
            unset($item);
        }

        $canonical = [
            'cashier_id' => (int) $cashier->getKey(),
            'payment_method' => 'cash',
            'amount_paid_cents' => $this->moneyToCents($validated['amount_paid'] ?? '', 'amount_paid'),
            'discount_cents' => $this->moneyToCents($validated['discount'] ?? '0', 'discount'),
            'items' => $items,
        ];

        $discountType = $validated['discount_type'] ?? 'amount';
        if (! in_array($discountType, ['amount', 'percent'], true)) {
            throw ValidationException::withMessages(['discount_type' => 'Choose a fixed amount or percentage discount.']);
        }
        if ($discountType === 'percent') {
            if ($canonical['discount_cents'] > 10_000) {
                throw ValidationException::withMessages(['discount' => 'The percentage discount may not exceed 100%.']);
            }
            $canonical['discount_type'] = 'percent';
        }

        $customerName = trim((string) ($validated['customer_name'] ?? ''));
        if ($customerName !== '') {
            $canonical['customer_name'] = $customerName;
        }

        $legacyPayloadHash = $expectedTaxBasisPoints === TenantSalesTax::DEFAULT_BASIS_POINTS && $discountType === 'amount'
            ? hash('sha256', json_encode($canonical, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES))
            : null;
        $canonical['expected_tax_basis_points'] = $expectedTaxBasisPoints;
        $preTimestampPayloadHash = hash('sha256', json_encode($canonical, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
        if ($occurredAt !== null) {
            $canonical['occurred_at'] = $occurredAt;
        }

        return [
            hash('sha256', json_encode($canonical, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)),
            $preTimestampPayloadHash,
            $legacyPayloadHash,
            $expectedTaxBasisPoints,
            $expectedUnitPriceCents,
            $expectedIdentityVersions,
        ];
    }

    private function findExisting(string $clientOperationId): ?Sale
    {
        return Sale::query()
            ->with(['items' => fn ($query) => $query->orderBy('id')])
            ->where('client_operation_id', $clientOperationId)
            ->first();
    }

    private function replay(Sale $sale, User $cashier, string $payloadHash, string $preTimestampPayloadHash, ?string $legacyPayloadHash): OfflineSaleSyncResult
    {
        $storedHash = (string) $sale->client_payload_hash;

        if ((int) $sale->cashier_id !== (int) $cashier->getKey()
            || mb_strlen($storedHash) !== 64
            || (! hash_equals($storedHash, $payloadHash)
                && ! ($sale->occurred_at === null
                    && (hash_equals($storedHash, $preTimestampPayloadHash)
                        || ($legacyPayloadHash !== null && hash_equals($storedHash, $legacyPayloadHash)))))
        ) {
            throw OfflineSaleConflict::idempotency();
        }

        return new OfflineSaleSyncResult($this->loadItems($sale), true);
    }

    private function loadItems(Sale $sale): Sale
    {
        if (! $sale->relationLoaded('items')) {
            $sale->load(['items' => fn ($query) => $query->orderBy('id')]);
        }

        return $sale;
    }

    private function moneyToCents(string|int|float $amount, string $field): int
    {
        $value = (string) $amount;
        if (preg_match('/\A(0|[1-9][0-9]*)(?:\.([0-9]{1,2}))?\z/', $value, $matches) !== 1) {
            throw ValidationException::withMessages([
                $field => 'Enter a non-negative amount with at most two decimal places.',
            ]);
        }

        $whole = ltrim($matches[1], '0');
        $whole = $whole === '' ? '0' : $whole;
        $fraction = str_pad($matches[2] ?? '', 2, '0');

        if (mb_strlen($whole) > 8 || (mb_strlen($whole) === 8 && $whole > '99999999')) {
            throw ValidationException::withMessages([
                $field => 'The amount may not exceed 99,999,999.99.',
            ]);
        }

        $cents = ((int) $whole * 100) + (int) $fraction;
        if ($cents > self::MAX_MONEY_CENTS) {
            throw ValidationException::withMessages([
                $field => 'The amount may not exceed 99,999,999.99.',
            ]);
        }

        return $cents;
    }
}
