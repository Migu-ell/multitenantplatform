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
        $tenant = tenant();
        if (! $tenant instanceof Tenant) {
            throw new LogicException('A tenant is required to record a sale.');
        }

        $current = $tenant->fresh();
        if (! $current instanceof Tenant) {
            throw new LogicException('The current tenant is unavailable.');
        }

        $basisPoints = $current->getAttribute('sales_tax_basis_points');
        if ($basisPoints === null) {
            return self::DEFAULT_BASIS_POINTS;
        }

        if (! is_int($basisPoints) || $basisPoints < 0 || $basisPoints > 10_000) {
            throw new LogicException('The tenant sales tax setting must be an integer from 0 to 10000.');
        }

        return $basisPoints;
    }
}
