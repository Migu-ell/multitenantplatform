<?php

declare(strict_types=1);

namespace App\Support;

use LogicException;

final class CacheStorageConfiguration
{
    public static function assertValid(): void
    {
        $stores = config('cache.stores', []);
        if (! is_array($stores)) {
            throw new LogicException('Cache stores must be configured as an array.');
        }

        foreach ($stores as $name => $store) {
            if ($store !== null) {
                self::assertStore($name, $stores);
            }
        }

        $required = [config('cache.default'), config('password_codes.store')];
        foreach (['cache.limiter', 'session.block_store'] as $key) {
            if (config($key) !== null) {
                $required[] = config($key);
            }
        }

        if (in_array(config('session.driver'), ['redis', 'memcached', 'dynamodb'], true)) {
            $required[] = config('session.store') ?: config('session.driver');
        }
        if (config('app.maintenance.driver') === 'cache') {
            $required[] = config('app.maintenance.store');
        }

        foreach ($required as $name) {
            self::assertStore($name, $stores);
        }
    }

    private static function assertStore(mixed $name, array $stores, array $parents = []): void
    {
        if (! is_string($name) || $name === '') {
            throw new LogicException('A cache store name is required.');
        }
        if (in_array($name, $parents, true)) {
            throw new LogicException('Cache failover stores must not contain cycles.');
        }

        $store = $stores[$name] ?? null;
        if (! is_array($store) || ! is_string($store['driver'] ?? null)) {
            throw new LogicException("Cache store [{$name}] is not configured.");
        }
        $driver = strtolower($store['driver']);
        if ($driver === 'database') {
            throw new LogicException('SQL cache storage is retired; configure a non-SQL cache store.');
        }

        if ($driver === 'failover') {
            $children = $store['stores'] ?? null;
            if (! is_array($children) || $children === []) {
                throw new LogicException('Cache failover requires configured stores.');
            }
            foreach ($children as $child) {
                self::assertStore($child, $stores, [...$parents, $name]);
            }
        }
    }
}
