<?php

declare(strict_types=1);

namespace App\Support\Auth;

use LogicException;

final class PasswordBrokerConfiguration
{
    public static function assertValid(): void
    {
        $brokers = config('auth.passwords');
        if (! is_array($brokers)
            || config('auth.defaults.passwords') !== 'users'
            || ! array_key_exists('users', $brokers)
            || $brokers['users'] !== null
            || config('auth.passwords.central_users.provider') !== 'central_users'
            || config('auth.passwords.central_users.connection') !== 'central'
            || array_keys(array_filter($brokers, static fn ($broker): bool => $broker !== null)) !== ['central_users']) {
            throw new LogicException('Only the explicit central password broker is supported; tenant recovery uses email codes.');
        }
    }
}
