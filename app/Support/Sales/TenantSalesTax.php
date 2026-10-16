<?php

declare(strict_types=1);

namespace App\Support\Sales;

use App\Models\Tenant;
use LogicException;

final class TenantSalesTax
{
    public const DEFAULT_BASIS_POINTS = 1200;

    public function currentBasisPoints(): int
    {
        if (! tenant() instanceof Tenant) {
            throw new LogicException('A tenant is required to record a sale.');
        }

        return 0;
    }
}
