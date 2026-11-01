<?php

declare(strict_types=1);

use App\Jobs\CommitInventoryImport;
use App\Notifications\TenantPasswordCodeNotification;
use App\Support\Auth\TenantPasswordChallenge;
use App\Support\CacheStorageConfiguration;
use Illuminate\Bus\UniqueLock;
use Illuminate\Cache\CacheManager;
use Illuminate\Cache\RateLimiter as CacheRateLimiter;
use Illuminate\Cache\RedisStore;
use Illuminate\Console\Scheduling\CacheEventMutex;
use Illuminate\Console\Scheduling\CacheSchedulingMutex;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Session\SessionManager;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Stancl\Tenancy\CacheManager as TenantCacheManager;

test('fresh central schema has no SQL cache storage and every manager rejects its retired names', function (): void {
    expect(Schema::connection('central')->hasTable('cache'))->toBeFalse()
        ->and(Schema::connection('central')->hasTable('cache_locks'))->toBeFalse()
        ->and(config('cache.stores.database'))->toBeNull()
        ->and(config('cache.stores.failover'))->toBeNull();

    foreach ([
        app('cache'),
        new CacheManager(app()),
        new TenantCacheManager(app()),
        global_cache(),
    ] as $manager) {
        expect(fn () => $manager->store('database'))
            ->toThrow(InvalidArgumentException::class);
        expect(fn () => $manager->store('failover'))
            ->toThrow(InvalidArgumentException::class);
    }

    $original = config('password_codes.store');
    try {
        config()->set('password_codes.store', 'database');
        app()->forgetInstance('password-code.cache');
        expect(fn () => app('password-code.cache'))->toThrow(InvalidArgumentException::class);
    } finally {
        config()->set('password_codes.store', $original);
        app()->forgetInstance('password-code.cache');
    }
});

test('cache configuration refuses SQL aliases, unsafe failover graphs and invalid named roots before SQL', function (): void {
    $sqlStore = ['driver' => 'database', 'table' => 'cache'];
    $cases = [
        ['cache.stores.synthetic_sql_alias', $sqlStore, 'SQL cache storage is retired'],
        ['cache.stores.synthetic_sql_alias', ['driver' => 'DATABASE', 'table' => 'cache'], 'SQL cache storage is retired'],
        ['cache.stores.synthetic_failover', ['driver' => 'failover', 'stores' => ['redis', 'database']], 'Cache store [database] is not configured'],
        ['cache.stores.synthetic_cycle', ['driver' => 'failover', 'stores' => ['synthetic_cycle']], 'Cache failover stores must not contain cycles'],
        ['cache.stores.synthetic_cycle', ['driver' => 'Failover', 'stores' => ['synthetic_cycle']], 'Cache failover stores must not contain cycles'],
        ['cache.default', 'database', 'Cache store [database] is not configured'],
        ['cache.limiter', 'database', 'Cache store [database] is not configured'],
        ['password_codes.store', 'database', 'Cache store [database] is not configured'],
        ['session.store', 'database', 'Cache store [database] is not configured'],
        ['session.block_store', 'database', 'Cache store [database] is not configured'],
    ];

    foreach ($cases as [$key, $value, $message]) {
        $original = config($key);
        $sessionDriver = config('session.driver');
        try {
            if ($key === 'session.store') {
                config()->set('session.driver', 'redis');
            }
            config()->set($key, $value);
            expect(fn () => CacheStorageConfiguration::assertValid())
                ->toThrow(LogicException::class, $message);
        } finally {
            config()->set($key, $original);
            config()->set('session.driver', $sessionDriver);
        }
    }

    $originalAlias = config('cache.stores.synthetic_sql_alias');
    $originalFailover = config('cache.stores.synthetic_failover');
    try {
        config()->set('cache.stores.synthetic_sql_alias', $sqlStore);
        config()->set('cache.stores.synthetic_failover', ['driver' => 'failover', 'stores' => ['redis', 'synthetic_sql_alias']]);
        expect(fn () => CacheStorageConfiguration::assertValid())
            ->toThrow(LogicException::class, 'SQL cache storage is retired');
    } finally {
        config()->set('cache.stores.synthetic_sql_alias', $originalAlias);
        config()->set('cache.stores.synthetic_failover', $originalFailover);
    }

    $originalDriver = config('app.maintenance.driver');
    $originalStore = config('app.maintenance.store');
    try {
        config()->set('app.maintenance.driver', 'cache');
        config()->set('app.maintenance.store', 'database');
        expect(fn () => CacheStorageConfiguration::assertValid())
            ->toThrow(LogicException::class, 'Cache store [database] is not configured');
    } finally {
        config()->set('app.maintenance.driver', $originalDriver);
        config()->set('app.maintenance.store', $originalStore);
    }
    CacheStorageConfiguration::assertValid();
});

test('Redis retains shared locks, rate limits, sessions and tenant cache separation', function (): void {
    $original = sqlCacheRuntimeRedisConfig();
    $keys = [];
    try {
        $first = new CacheManager(app());
        $second = new CacheManager(app());
        $firstStore = $first->store('redis');
        $secondStore = $second->store('redis');
        expect($firstStore->getStore())->toBeInstanceOf(RedisStore::class)
            ->and($secondStore->getStore())->toBeInstanceOf(RedisStore::class);

        $lockKey = 'synthetic-retirement-lock-'.Str::lower(Str::random(14));
        $firstLock = $firstStore->lock($lockKey, 20);
        $secondLock = $secondStore->lock($lockKey, 20);
        $keys[] = $lockKey;
        try {
            expect($firstLock->get())->toBeTrue()
                ->and($secondLock->get())->toBeFalse();
            $firstLock->release();
            expect($secondLock->get())->toBeTrue();
        } finally {
            $firstLock->release();
            $secondLock->release();
        }

        $rateKey = 'synthetic-retirement-rate-'.Str::lower(Str::random(14));
        $keys[] = $rateKey;
        $keys[] = $rateKey.':timer';
        $firstLimiter = new CacheRateLimiter($firstStore);
        $secondLimiter = new CacheRateLimiter($secondStore);
        $firstLimiter->hit($rateKey, 60);
        expect($secondLimiter->tooManyAttempts($rateKey, 1))->toBeTrue();

        config()->set('session.driver', 'redis');
        config()->set('session.store', 'redis');
        config()->set('session.connection', 'default');
        $sessionId = 'synthetic-retirement-session-'.Str::lower(Str::random(14));
        $handler = (new SessionManager(app()))->driver('redis')->getHandler();
        $otherHandler = (new SessionManager(app()))->driver('redis')->getHandler();
        expect($handler->getCache()->getStore())->toBeInstanceOf(RedisStore::class);
        try {
            expect($handler->write($sessionId, 'synthetic-session'))->toBeTrue()
                ->and($otherHandler->read($sessionId))->toBe('synthetic-session');
        } finally {
            $handler->destroy($sessionId);
        }

        $suffix = Str::lower(Str::random(8));
        [$tenantA] = provisionTestTenant('cache_retirement_a_'.$suffix, 'cache-retirement-a-'.$suffix.'.test');
        [$tenantB] = provisionTestTenant('cache_retirement_b_'.$suffix, 'cache-retirement-b-'.$suffix.'.test');
        $tenantKey = 'synthetic-retirement-tenant-'.Str::lower(Str::random(14));
        try {
            initializeTestTenant($tenantA);
            Cache::put($tenantKey, 'first', 60);
            initializeTestTenant($tenantB);
            expect(Cache::get($tenantKey))->toBeNull();
            Cache::put($tenantKey, 'second', 60);
            initializeTestTenant($tenantA);
            expect(Cache::get($tenantKey))->toBe('first');
            initializeTestTenant($tenantB);
            expect(Cache::get($tenantKey))->toBe('second');
        } finally {
            foreach ([$tenantA, $tenantB] as $tenant) {
                initializeTestTenant($tenant);
                Cache::forget($tenantKey);
            }
            tenancy()->end();
        }
    } finally {
        foreach ($keys as $key) {
            (new CacheManager(app()))->store('redis')->forget($key);
        }
        sqlCacheRuntimeRestoreConfig($original);
    }
});

test('Redis password codes are consumed once with the independent security cache manager', function (): void {
    $original = sqlCacheRuntimeRedisConfig();
    config()->set('password_codes.store', 'redis');
    app()->forgetInstance('password-code.cache');
    Notification::fake();
    $keys = [];
    try {
        $suffix = Str::lower(Str::random(8));
        [$tenant, $admin] = provisionTestTenant('cache_otp_'.$suffix, 'cache-otp-'.$suffix.'.test');
        initializeTestTenant($tenant);
        $codes = app(TenantPasswordChallenge::class);
        $challenge = $codes->issue($admin, 'self_change', $admin);
        $notification = Notification::sent($admin, TenantPasswordCodeNotification::class)->sole();
        $message = implode(' ', $notification->toMail($admin)->introLines);
        expect(preg_match('/six-digit code is: ([0-9]{6})/', $message, $matches))->toBe(1);
        $code = $matches[1];
        $cache = app('password-code.cache');
        expect($cache->getStore())->toBeInstanceOf(RedisStore::class);
        $challengeKey = 'tenant-password-code:challenge:'.$tenant->id.':'.$challenge;
        $activeKey = 'tenant-password-code:active:'.$tenant->id.':self_change:'.$admin->id.':'.$admin->id;
        $hourKey = 'tenant-password-code:approver-hour:'.$tenant->id.':'.$admin->id;
        $keys = [$challengeKey, $activeKey, $activeKey.':resend', $activeKey.':lock', $hourKey, 'tenant-password-code:approver-lock:'.$tenant->id.':'.$admin->id];
        $payload = $cache->get($challengeKey);
        expect($payload)->toBeArray()
            ->and(in_array($code, array_values($payload), true))->toBeFalse();

        $writes = 0;
        $codes->complete($challenge, $code, $admin, 'self_change', $admin, function () use (&$writes): void {
            $writes++;
        });
        expect($writes)->toBe(1)
            ->and($cache->get($challengeKey))->toBeNull();
        expect(fn () => $codes->complete($challenge, $code, $admin, 'self_change', $admin, function () use (&$writes): void {
            $writes++;
        }))->toThrow(ValidationException::class);
        expect($writes)->toBe(1);
    } finally {
        if (isset($cache)) {
            foreach ($keys as $key) {
                $cache->forget($key);
            }
        }
        tenancy()->end();
        app()->forgetInstance('password-code.cache');
        sqlCacheRuntimeRestoreConfig($original);
    }
});

test('Redis keeps import uniqueness and scheduler exclusion after SQL cache retirement', function (): void {
    $original = sqlCacheRuntimeRedisConfig();
    $first = new CacheManager(app());
    $second = new CacheManager(app());
    $firstUnique = new UniqueLock($first->store('redis'));
    $secondUnique = new UniqueLock($second->store('redis'));
    $job = new CommitInventoryImport('synthetic-cache-lock', (string) Str::uuid(), (string) Str::uuid(), (string) Str::uuid(), 1, 'skip');
    $firstMutex = new CacheEventMutex($first);
    $secondMutex = new CacheEventMutex($second);
    $event = new Event($firstMutex, 'synthetic-cache-retirement-'.Str::uuid());
    $time = now();
    try {
        expect($firstUnique->acquire($job))->toBeTrue()
            ->and($secondUnique->acquire($job))->toBeFalse();
        $firstUnique->release($job);
        expect($secondUnique->acquire($job))->toBeTrue();

        expect($firstMutex->create($event))->toBeTrue()
            ->and($secondMutex->create($event))->toBeFalse();
        $firstMutex->forget($event);
        expect($secondMutex->create($event))->toBeTrue();

        expect((new CacheSchedulingMutex($first))->create($event, $time))->toBeTrue()
            ->and((new CacheSchedulingMutex($second))->create($event, $time))->toBeFalse();
    } finally {
        $firstUnique->release($job);
        $secondUnique->release($job);
        $firstMutex->forget($event);
        $first->store('redis')->getStore()->lock($event->mutexName().$time->format('Hi'))->forceRelease();
        sqlCacheRuntimeRestoreConfig($original);
    }
});

function sqlCacheRuntimeRedisConfig(): array
{
    $original = [
        'cache.default' => config('cache.default'),
        'cache.prefix' => config('cache.prefix'),
        'session.driver' => config('session.driver'),
        'session.store' => config('session.store'),
        'session.connection' => config('session.connection'),
        'password_codes.store' => config('password_codes.store'),
    ];
    config()->set('cache.default', 'redis');
    config()->set('cache.prefix', 'sql-cache-retirement-'.Str::lower(Str::random(16)).':');

    return $original;
}

function sqlCacheRuntimeRestoreConfig(array $original): void
{
    foreach ($original as $key => $value) {
        config()->set($key, $value);
    }
}
