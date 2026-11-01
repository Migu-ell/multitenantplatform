<?php

declare(strict_types=1);

use App\Support\Auth\PasswordBrokerConfiguration;
use Illuminate\Auth\Passwords\PasswordBroker;
use Illuminate\Auth\Passwords\PasswordBrokerManager;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;

test('default and named tenant brokers cannot resolve after Laravel merges its auth defaults', function (): void {
    expect(config('auth.defaults.passwords'))->toBe('users')
        ->and(config('auth.passwords.users'))->toBeNull()
        ->and(config('auth.passwords.central_users.provider'))->toBe('central_users')
        ->and(config('auth.passwords.central_users.connection'))->toBe('central');

    $queries = [];
    DB::connection('central')->listen(function ($query) use (&$queries): void {
        $queries[] = $query->sql;
    });

    foreach ([app('auth.password'), new PasswordBrokerManager(app())] as $manager) {
        expect(fn () => $manager->broker())
            ->toThrow(InvalidArgumentException::class, 'Password resetter [users] is not defined.');
        expect(fn () => $manager->broker('users'))
            ->toThrow(InvalidArgumentException::class, 'Password resetter [users] is not defined.');
        expect($manager->broker('central_users'))->toBeInstanceOf(PasswordBroker::class);
    }

    expect(fn () => Password::broker())
        ->toThrow(InvalidArgumentException::class, 'Password resetter [users] is not defined.');
    expect(fn () => Password::broker('users'))
        ->toThrow(InvalidArgumentException::class, 'Password resetter [users] is not defined.');
    expect($queries)->toBe([]);
});

test('password broker guard rejects revived tenant, aliased and misplaced central brokers', function (): void {
    $cases = [
        ['auth.defaults.passwords', 'central_users'],
        ['auth.passwords.users', [
            'provider' => 'users', 'table' => 'password_reset_tokens', 'connection' => 'tenant',
        ]],
        ['auth.passwords.synthetic_alias', [
            'provider' => 'users', 'table' => 'password_reset_tokens', 'connection' => 'tenant',
        ]],
        ['auth.passwords.central_users.connection', 'tenant'],
        ['auth.passwords.central_users.provider', 'users'],
    ];

    foreach ($cases as [$key, $value]) {
        $original = config($key);
        try {
            config()->set($key, $value);
            expect(fn () => PasswordBrokerConfiguration::assertValid())
                ->toThrow(LogicException::class, 'Only the explicit central password broker is supported; tenant recovery uses email codes.');
        } finally {
            config()->set($key, $original);
        }
    }

    PasswordBrokerConfiguration::assertValid();
});
