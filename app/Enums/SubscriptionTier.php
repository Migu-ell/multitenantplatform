<?php

declare(strict_types=1);

namespace App\Enums;

enum SubscriptionTier: string
{
    case Starter = 'starter';
    case Plus = 'plus';
    case Pro = 'pro';

    public function label(): string
    {
        return match ($this) {
            self::Starter => 'Starter',
            self::Plus => 'Plus',
            self::Pro => 'Pro',
        };
    }

    public function featuresDescription(): string
    {
        return match ($this) {
            self::Starter => 'POS and offline sales, inventory, stock age and expiry, sales history and receipts',
            self::Plus => 'Starter features plus repair jobs and warranty claims',
            self::Pro => 'Plus features plus the Analytics page and demand forecasting',
        };
    }

    public function databaseAllowanceBytes(): int
    {
        return match ($this) {
            self::Starter => 500_000_000,
            self::Plus => 1_000_000_000,
            self::Pro => 2_000_000_000,
        };
    }

    public function databaseAllowanceLabel(): string
    {
        return match ($this) {
            self::Starter => '500 MB',
            self::Plus => '1 GB',
            self::Pro => '2 GB',
        };
    }
}
