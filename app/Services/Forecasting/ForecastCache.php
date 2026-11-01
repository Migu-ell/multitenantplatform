<?php

declare(strict_types=1);

namespace App\Services\Forecasting;

use Carbon\CarbonImmutable;
use Illuminate\Cache\RedisStore;
use Illuminate\Cache\Repository;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

final class ForecastCache
{
    public const HORIZON = 7;

    private static int $automaticInvalidationSuspensions = 0;

    public static function withoutAutomaticInvalidation(callable $callback): mixed
    {
        self::$automaticInvalidationSuspensions++;
        try {
            return $callback();
        } finally {
            self::$automaticInvalidationSuspensions--;
        }
    }

    public static function automaticInvalidationAllowed(): bool
    {
        return self::$automaticInvalidationSuspensions === 0;
    }

    public function store(): Repository
    {
        $connection = (string) config('services.forecasting.cache_connection', 'cache');
        if (in_array($connection, config('tenancy.redis.prefixed_connections', []), true)) {
            throw new RuntimeException('Forecast cache requires unprefixed Redis.');
        }

        return new Repository(new RedisStore(app('redis'), (string) config('cache.prefix').'forecast:', $connection));
    }

    public function key(string $tenantId, string $productId, array $history, int $horizon): string
    {
        return hash('sha256', json_encode([$tenantId, $productId, $history, $horizon, config('services.forecasting.model_version')], JSON_THROW_ON_ERROR));
    }

    public function revision(string $tenantId): string
    {
        if (! tenancy()->initialized || (string) tenant('id') !== $tenantId) {
            throw new RuntimeException('Forecast tenant context missing.');
        }

        return (string) (DB::connection('tenant')->table('forecast_revisions')->where('id', 1)->value('revision') ?? 'initial');
    }

    public function invalidateTenant(string $tenantId): void
    {
        if (! tenancy()->initialized || (string) tenant('id') !== $tenantId) {
            throw new RuntimeException('Forecast tenant context missing.');
        }
        DB::connection('tenant')->table('forecast_revisions')
            ->upsert([['id' => 1, 'revision' => (string) Str::uuid()]], ['id'], ['revision']);
    }

    public function batchId(string $tenantId, string $targetDate, string $revision): string
    {
        return hash('sha256', json_encode([$tenantId, $targetDate, self::HORIZON, $revision, config('services.forecasting.model_version')], JSON_THROW_ON_ERROR));
    }

    public function isCurrentDay(string $targetDate): bool
    {
        return $targetDate === CarbonImmutable::now('Asia/Manila')->toDateString();
    }

    public function expiresAt(string $targetDate, ?int $maximumSeconds = null): CarbonImmutable
    {
        $midnight = CarbonImmutable::parse($targetDate, 'Asia/Manila')->startOfDay()->addDay();

        return $maximumSeconds === null ? $midnight : $midnight->min(CarbonImmutable::now('Asia/Manila')->addSeconds($maximumSeconds));
    }

    public function batchExpiresAt(array $state): CarbonImmutable
    {
        $maximumSeconds = ($state['status'] ?? null) !== 'complete' ? 3600
            : (($state['progress']['unavailable'] ?? 0) > 0 ? 300 : null);

        return $this->expiresAt($state['target_date'], $maximumSeconds);
    }

    public function batchKey(string $batchId): string
    {
        return 'batch:'.$batchId;
    }
}
