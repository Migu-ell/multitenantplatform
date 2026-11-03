<?php

declare(strict_types=1);

namespace App\Support\Auth;

use App\Models\User;
use LogicException;

final class TenantSessionFingerprint
{
    public const SESSION_KEY = 'tenant_password_fingerprint';

    public static function for(User $user): string
    {
        if ($user->originDatabaseName() === null || ! is_string(config('app.key')) || config('app.key') === '') {
            throw new LogicException('An authenticated tenant account is required.');
        }

        return hash_hmac('sha256', json_encode([
            $user->originDatabaseName(), (string) $user->getKey(), $user->getAuthPassword(), (string) $user->email,
        ], JSON_THROW_ON_ERROR), config('app.key'));
    }
}
