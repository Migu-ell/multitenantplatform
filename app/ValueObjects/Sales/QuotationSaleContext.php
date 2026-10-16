<?php

namespace App\ValueObjects\Sales;

final readonly class QuotationSaleContext
{
    public function __construct(
        public int $quotationId,
        public ?int $customerId,
        public int $laborCents,
        public int $expectedTaxBasisPoints,
        public array $lines,
    ) {}
}
