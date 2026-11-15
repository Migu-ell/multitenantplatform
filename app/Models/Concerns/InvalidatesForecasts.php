<?php

declare(strict_types=1);

namespace App\Models\Concerns;

use App\Models\Product;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Services\Forecasting\ForecastCache;
use Carbon\CarbonImmutable;

trait InvalidatesForecasts
{
    protected static function bootInvalidatesForecasts(): void
    {
        static::saved(static fn ($model) => $model->invalidateForecastIfRelevant());
        static::deleted(static fn ($model) => $model->invalidateForecastIfRelevant(true));
    }

    private function invalidateForecastIfRelevant(bool $deleted = false): void
    {
        if (! tenancy()->initialized || tenant() === null || ! ForecastCache::automaticInvalidationAllowed()) {
            return;
        }
        if ($this instanceof Product) {
            $relevant = $deleted || $this->wasChanged(['name', 'sku', 'is_active', 'is_draft', 'tracks_stock']);
        } elseif ($this instanceof SaleItem) {
            $time = $this->sale()->first()?->saleTime();
            $relevant = $time !== null && $time->setTimezone('Asia/Manila')->startOfDay()
                ->lt(CarbonImmutable::now('Asia/Manila')->startOfDay());
        } elseif ($this instanceof Sale) {
            $time = $this->saleTime();
            $relevant = ($deleted || $this->wasChanged('occurred_at'))
                && $time !== null && $time->setTimezone('Asia/Manila')->startOfDay()
                    ->lt(CarbonImmutable::now('Asia/Manila')->startOfDay());
        } else {
            $relevant = false;
        }
        if ($relevant) {
            app(ForecastCache::class)->invalidateTenant((string) tenant('id'));
        }
    }
}
