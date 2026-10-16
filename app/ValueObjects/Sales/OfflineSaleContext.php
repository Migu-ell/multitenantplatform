<?php

declare(strict_types=1);

namespace App\ValueObjects\Sales;

use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;
use LogicException;

final readonly class OfflineSaleContext
{
    public static function parseOccurredAt(mixed $value): ?CarbonImmutable
    {
        if ($value === null) {
            return null;
        }

        if (! is_string($value)
            || preg_match('/\A[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2}\.[0-9]{3}Z\z/D', $value) !== 1
            || (int) substr($value, 0, 4) < 1000
        ) {
            throw ValidationException::withMessages([
                'occurred_at' => 'Use a valid UTC sale time in YYYY-MM-DDTHH:mm:ss.SSSZ format.',
            ]);
        }

        try {
            $occurredAt = CarbonImmutable::createFromFormat('!Y-m-d\TH:i:s.v\Z', $value, 'UTC');
        } catch (\Throwable) {
            $occurredAt = null;
        }

        if (! $occurredAt instanceof CarbonImmutable || $occurredAt->format('Y-m-d\TH:i:s.v\Z') !== $value) {
            throw ValidationException::withMessages([
                'occurred_at' => 'Use a valid UTC sale time in YYYY-MM-DDTHH:mm:ss.SSSZ format.',
            ]);
        }

        if ($occurredAt->greaterThan(CarbonImmutable::now('UTC')->addMinutes(5))) {
            throw ValidationException::withMessages([
                'occurred_at' => 'The sale time is too far in the future. Check your device clock and review this saved sale.',
            ]);
        }

        return $occurredAt;
    }

    /**
     * @param  array<int, int>  $expectedUnitPriceCents
     */
    public function __construct(
        public string $clientOperationId,
        public string $payloadHash,
        public int $expectedTaxBasisPoints,
        private array $expectedUnitPriceCents,
        private array $expectedIdentityVersions = [],
    ) {}

    public function expectedIdentityVersion(int $productId): ?string
    {
        return $this->expectedIdentityVersions[$productId] ?? null;
    }

    public function expectedUnitPriceCents(int $productId): int
    {
        if (! array_key_exists($productId, $this->expectedUnitPriceCents)) {
            throw new LogicException('The offline sale is missing an expected product price.');
        }

        return $this->expectedUnitPriceCents[$productId];
    }
}
