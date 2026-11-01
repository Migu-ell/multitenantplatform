<?php

declare(strict_types=1);

namespace App\Services\Forecasting;

use Carbon\CarbonImmutable;

final class ForecastResult
{
    public static function points(array $result, array $history, int $horizon): ?array
    {
        $count = count($history);
        if ($count < 56 || $count > 365 || ! array_is_list($history) || $horizon < 1 || $horizon > 30
            || ($result['model_version'] ?? null) !== config('services.forecasting.model_version')
            || ($result['data_points'] ?? null) !== $count
            || ($result['history_start'] ?? null) !== ($history[0]['date'] ?? null)
            || ($result['history_end'] ?? null) !== ($history[$count - 1]['date'] ?? null)
            || ! is_array($result['models'] ?? null)
            || count($result['models']) !== 2) {
            return null;
        }
        $baseline = $result['models']['baseline'] ?? null;
        $prophet = $result['models']['prophet'] ?? null;
        $winner = $result['winner'] ?? null;
        if (! is_array($baseline) || ! is_array($prophet)) {
            return null;
        }
        if ($winner === 'prophet') {
            if (($prophet['status'] ?? null) !== 'selected' || ($baseline['status'] ?? null) !== 'standby'
                || array_key_exists('forecasts', $baseline)) {
                return null;
            }
        } elseif ($winner === 'baseline') {
            if (($baseline['status'] ?? null) !== 'selected' || ($prophet['status'] ?? null) !== 'unavailable'
                || ($prophet['error'] ?? null) !== 'Model is currently unavailable.'
                || array_key_exists('forecasts', $prophet)) {
                return null;
            }
        } else {
            return null;
        }
        $forecasts = $result['models'][$winner]['forecasts'] ?? null;
        if (! is_array($forecasts) || ! array_is_list($forecasts) || count($forecasts) !== $horizon) {
            return null;
        }
        $start = CarbonImmutable::parse($history[$count - 1]['date'])->addDay();
        $points = [];
        foreach ($forecasts as $index => $row) {
            if (! is_array($row) || ($row['date'] ?? null) !== $start->addDays($index)->toDateString()
                || ! self::quantity($row['predicted_qty'] ?? null)) {
                return null;
            }
            $hasLower = array_key_exists('lower_bound', $row);
            $hasUpper = array_key_exists('upper_bound', $row);
            if ($winner === 'baseline' && ($hasLower || $hasUpper)) {
                return null;
            }
            if ($winner === 'prophet' && (! $hasLower || ! $hasUpper
                || ! self::quantity($row['lower_bound']) || ! self::quantity($row['upper_bound'])
                || $row['lower_bound'] > $row['predicted_qty'] || $row['upper_bound'] < $row['predicted_qty'])) {
                return null;
            }
            $points[] = array_intersect_key($row, array_flip(['date', 'predicted_qty', 'lower_bound', 'upper_bound']));
        }

        return $points;
    }

    private static function quantity(mixed $value): bool
    {
        return (is_int($value) || is_float($value)) && is_finite((float) $value) && $value >= 0 && $value <= 1000000;
    }
}
