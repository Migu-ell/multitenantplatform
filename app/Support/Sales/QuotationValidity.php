<?php

namespace App\Support\Sales;

use Carbon\CarbonImmutable;
use DateTimeInterface;

final class QuotationValidity
{
    private const TIMEZONE = 'Asia/Manila';

    public static function today(): string
    {
        return CarbonImmutable::now(self::TIMEZONE)->format('Y-m-d');
    }

    public static function isExpired(?DateTimeInterface $validUntil): bool
    {
        if ($validUntil === null) {
            return false;
        }

        $end = CarbonImmutable::createFromFormat('!Y-m-d', $validUntil->format('Y-m-d'), self::TIMEZONE)->endOfDay();

        return CarbonImmutable::now(self::TIMEZONE)->greaterThan($end);
    }
}
