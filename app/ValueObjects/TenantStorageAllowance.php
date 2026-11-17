<?php

declare(strict_types=1);

namespace App\ValueObjects;

use App\Enums\SubscriptionTier;

final readonly class TenantStorageAllowance
{
    public function __construct(public ?SubscriptionTier $tier, public int $extraGigabytes) {}

    public function bytes(): int
    {
        return ($this->tier ?? SubscriptionTier::Starter)->databaseAllowanceBytes() + $this->extraGigabytes * 1_000_000_000;
    }

    public function label(): string
    {
        $bytes = $this->bytes();

        return match (true) {
            $bytes === 0 => 'Not assigned',
            $bytes < 1_000_000_000 => ($bytes / 1_000_000).' MB',
            default => ($bytes / 1_000_000_000).' GB',
        };
    }
}
