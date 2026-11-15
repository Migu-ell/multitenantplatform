<?php

namespace App\Support\Tenancy;

final class StockMovementThreshold
{
    public const DEFAULT = 50;

    public const MIN = 2;

    public const MAX = 1000000;

    public static function current(): int
    {
        $value = tenant('stock_movement_threshold');

        return is_int($value) && $value >= self::MIN && $value <= self::MAX ? $value : self::DEFAULT;
    }
}
