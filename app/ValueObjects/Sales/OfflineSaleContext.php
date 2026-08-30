<?php

declare(strict_types=1);

namespace App\ValueObjects\Sales;

use LogicException;

final readonly class OfflineSaleContext
{
    /**
     * @param  array<int, int>  $expectedUnitPriceCents
     */
    public function __construct(
        public string $clientOperationId,
        public string $payloadHash,
        private array $expectedUnitPriceCents,
    ) {}

    public function expectedUnitPriceCents(int $productId): int
    {
        if (! array_key_exists($productId, $this->expectedUnitPriceCents)) {
            throw new LogicException('The offline sale is missing an expected product price.');
        }

        return $this->expectedUnitPriceCents[$productId];
    }
}
