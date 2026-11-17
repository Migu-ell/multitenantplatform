<?php

use App\Enums\SubscriptionTier;

test('subscription tiers expose the approved decimal database allowances', function (): void {
    expect(SubscriptionTier::Starter->label())->toBe('Starter')
        ->and(SubscriptionTier::Starter->databaseAllowanceBytes())->toBe(500_000_000)
        ->and(SubscriptionTier::Starter->databaseAllowanceLabel())->toBe('500 MB')
        ->and(SubscriptionTier::Plus->label())->toBe('Plus')
        ->and(SubscriptionTier::Plus->databaseAllowanceBytes())->toBe(1_000_000_000)
        ->and(SubscriptionTier::Plus->databaseAllowanceLabel())->toBe('1 GB')
        ->and(SubscriptionTier::Pro->label())->toBe('Pro')
        ->and(SubscriptionTier::Pro->databaseAllowanceBytes())->toBe(2_000_000_000)
        ->and(SubscriptionTier::Pro->databaseAllowanceLabel())->toBe('2 GB');
});
