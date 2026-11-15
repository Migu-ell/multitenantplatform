<?php

namespace App\Support\Tenancy;

use App\Models\StockDelivery;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

final class StockReviewRules
{
    public const DEFAULT_AGE = 90;

    public const DEFAULT_WARNING = 30;

    public const MAX_DAYS = 3650;

    public function __construct(
        public readonly int $ageDays,
        public readonly int $warningDays,
        public readonly CarbonImmutable $today,
    ) {}

    public static function current(): self
    {
        return new self(
            self::days('stock_age_days', 1, self::DEFAULT_AGE),
            self::days('expiry_warning_days', 0, self::DEFAULT_WARNING),
            CarbonImmutable::now('Asia/Manila')->startOfDay(),
        );
    }

    private static function days(string $key, int $minimum, int $default): int
    {
        $days = tenant($key);

        return is_int($days) && $days >= $minimum && $days <= self::MAX_DAYS ? $days : $default;
    }

    public function filter(Builder $deliveries, string $status): Builder
    {
        $today = $this->today->toDateString();

        return match ($status) {
            'aged' => $deliveries->where('received_on', '<=', $this->today->subDays($this->ageDays)->toDateString()),
            'near' => $deliveries->whereBetween('expires_on', [$today, $this->today->addDays($this->warningDays)->toDateString()]),
            'expired' => $deliveries->where('expires_on', '<', $today),
            'missing_received' => $deliveries->whereNull('received_on'),
            'missing_expiry' => $deliveries->whereNull('expires_on')->whereHas('product', fn (Builder $q) => $q->where('tracks_expiry', true)),
            'clearance' => $deliveries->where('clearance_review', true)
                ->where(fn (Builder $q) => $q->whereNull('expires_on')->orWhere('expires_on', '>=', $today))
                ->whereHas('product', fn (Builder $q) => $q->where('is_active', true)->where('is_draft', false))
                ->where(fn (Builder $q) => $q->whereNotNull('expires_on')->orWhereHas('product', fn (Builder $p) => $p->where('tracks_expiry', false))),
            default => $deliveries,
        };
    }

    public function isAged(StockDelivery $delivery): bool
    {
        return $delivery->received_on !== null && $delivery->received_on->toDateString() <= $this->today->subDays($this->ageDays)->toDateString();
    }

    public function isExpired(StockDelivery $delivery): bool
    {
        return $delivery->expires_on !== null && $delivery->expires_on->toDateString() < $this->today->toDateString();
    }

    public function isNearExpiry(StockDelivery $delivery): bool
    {
        return $delivery->expires_on !== null && ! $this->isExpired($delivery)
            && $delivery->expires_on->toDateString() <= $this->today->addDays($this->warningDays)->toDateString();
    }

    public function canMarkForClearance(StockDelivery $delivery): bool
    {
        $product = $delivery->product;

        return $delivery->remaining_quantity > 0 && $product->is_active && ! $product->is_draft
            && ! $this->isExpired($delivery) && (! $product->tracks_expiry || $delivery->expires_on !== null)
            && ($this->isAged($delivery) || $this->isNearExpiry($delivery));
    }
}
