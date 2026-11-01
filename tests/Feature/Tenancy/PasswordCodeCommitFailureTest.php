<?php

declare(strict_types=1);

use App\Models\User;
use App\Notifications\TenantPasswordCodeNotification;
use App\Support\Auth\TenantPasswordChallenge;
use Illuminate\Cache\RedisStore;
use Illuminate\Cache\Repository;
use Illuminate\Database\Events\TransactionCommitting;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

test('a retryable commit failure after Redis consumption never replays the password mutation', function (): void {
    withRealRedisPasswordCode(function (array $fixture): void {
        [$tenant, $admin, $staff, $challenge, $code, $cache, $challengeKey, $activeKey] = $fixture;
        $connection = DB::connection('tenant');
        $originalDispatcher = $connection->getEventDispatcher();
        $dispatcher = clone $originalDispatcher;
        $writes = 0;
        $commits = 0;
        $oldPassword = $staff->getAuthPassword();
        $dispatcher->listen(TransactionCommitting::class, function (TransactionCommitting $event) use ($connection, $cache, $challengeKey, $activeKey, &$commits): void {
            if ($event->connection !== $connection) {
                return;
            }
            $commits++;
            expect($cache->get($challengeKey))->toBeNull()
                ->and($cache->get($activeKey))->toBeNull()
                ->and($connection->getPdo()->inTransaction())->toBeTrue();
            $connection->getPdo()->rollBack();
            throw new PDOException('Synthetic serialization failure after Redis code consumption.', 40001);
        });
        $connection->setEventDispatcher($dispatcher);
        $mutation = function (User $target) use (&$writes): void {
            $writes++;
            $target->update(['password' => 'Synthetic changed password 123!']);
        };
        $caught = null;
        try {
            app(TenantPasswordChallenge::class)->complete($challenge, $code, $staff, 'staff_reset', $admin, $mutation);
        } catch (Throwable $exception) {
            $caught = $exception;
        } finally {
            $connection->setEventDispatcher($originalDispatcher);
        }

        expect($writes)->toBe(1)
            ->and($caught)->toBeInstanceOf(PDOException::class)
            ->and($caught->getMessage())->toBe('Synthetic serialization failure after Redis code consumption.')
            ->and($commits)->toBe(1)
            ->and($connection->transactionLevel())->toBe(0)
            ->and($staff->fresh()->getAuthPassword())->toBe($oldPassword)
            ->and($cache->get($challengeKey))->toBeNull()
            ->and($cache->get($activeKey))->toBeNull();
        expect(fn () => app(TenantPasswordChallenge::class)->complete(
            $challenge, $code, $staff, 'staff_reset', $admin, $mutation,
        ))->toThrow(ValidationException::class);
        expect($writes)->toBe(1);
    });
});

test('a Redis consumption failure before commit rolls back the password mutation', function (): void {
    withRealRedisPasswordCode(function (array $fixture): void {
        [, $admin, $staff, $challenge, $code, $cache, $challengeKey, $activeKey] = $fixture;
        $oldPassword = $staff->getAuthPassword();
        $writes = 0;
        $failing = Mockery::mock(Repository::class);
        $failing->shouldReceive('lock')->andReturnUsing(fn (...$arguments) => $cache->lock(...$arguments));
        $failing->shouldReceive('get')->andReturnUsing(fn (...$arguments) => $cache->get(...$arguments));
        $failing->shouldReceive('forget')->andReturnUsing(function (string $key) use ($cache, $challengeKey): bool {
            return $key === $challengeKey ? false : $cache->forget($key);
        });
        app()->instance('password-code.cache', $failing);
        $mutation = function (User $target) use (&$writes): void {
            $writes++;
            $target->update(['password' => 'Synthetic changed password 123!']);
        };
        try {
            expect(fn () => app(TenantPasswordChallenge::class)->complete(
                $challenge, $code, $staff, 'staff_reset', $admin, $mutation,
            ))->toThrow(LogicException::class, 'The security code could not be consumed.');
        } finally {
            app()->instance('password-code.cache', $cache);
        }

        expect($writes)->toBe(1)
            ->and(DB::connection('tenant')->transactionLevel())->toBe(0)
            ->and($staff->fresh()->getAuthPassword())->toBe($oldPassword)
            ->and($cache->get($challengeKey))->not->toBeNull()
            ->and($cache->get($activeKey))->toBe($challenge)
            ->and(Hash::check('Synthetic changed password 123!', $staff->fresh()->password))->toBeFalse();
    });
});

function withRealRedisPasswordCode(callable $callback): mixed
{
    $originalStore = config('password_codes.store');
    $originalPrefix = config('cache.prefix');
    $prefix = 'otp-commit-failure-'.Str::lower(Str::random(16)).':';
    $keys = [];
    $cache = null;
    config()->set('password_codes.store', 'redis');
    config()->set('cache.prefix', $prefix);
    app()->forgetInstance('password-code.cache');
    Notification::fake();
    try {
        $suffix = Str::lower(Str::random(8));
        [$tenant, $admin] = provisionTestTenant('otp_commit_'.$suffix, 'otp-commit-'.$suffix.'.test');
        initializeTestTenant($tenant);
        $staff = User::query()->create([
            'name' => 'Synthetic cashier', 'email' => 'otp-commit-'.$suffix.'@example.test',
            'password' => 'Synthetic original password 123!', 'role' => 'cashier', 'is_active' => true,
        ]);
        $service = app(TenantPasswordChallenge::class);
        $challenge = $service->issue($staff, 'staff_reset', $admin);
        $notice = Notification::sent($admin, TenantPasswordCodeNotification::class)->sole();
        $message = implode(' ', $notice->toMail($admin)->introLines);
        expect(preg_match('/six-digit code is: ([0-9]{6})/', $message, $matches))->toBe(1);
        $code = $matches[1];
        $cache = app('password-code.cache');
        expect($cache->getStore())->toBeInstanceOf(RedisStore::class);
        $challengeKey = 'tenant-password-code:challenge:'.$tenant->id.':'.$challenge;
        $activeKey = 'tenant-password-code:active:'.$tenant->id.':staff_reset:'.$staff->id.':'.$admin->id;
        $keys = [
            $challengeKey, $activeKey, $activeKey.':resend', $activeKey.':lock',
            'tenant-password-code:approver-hour:'.$tenant->id.':'.$admin->id,
            'tenant-password-code:approver-lock:'.$tenant->id.':'.$admin->id,
        ];

        return $callback([$tenant, $admin, $staff, $challenge, $code, $cache, $challengeKey, $activeKey]);
    } finally {
        if ($cache !== null) {
            foreach ($keys as $key) {
                $cache->forget($key);
            }
        }
        tenancy()->end();
        config()->set('password_codes.store', $originalStore);
        config()->set('cache.prefix', $originalPrefix);
        app()->forgetInstance('password-code.cache');
    }
}
