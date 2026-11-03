<?php

namespace App\Support\Auth;

final class AuthenticatedPageIdentity
{
    public static function current(): string
    {
        $guard = tenancy()->initialized ? 'web' : 'central';
        $user = auth($guard)->user();

        return hash_hmac('sha256', json_encode([
            $guard, tenancy()->initialized ? tenant('id') : null,
            $user?->getKey(), $user?->role, $user?->is_active,
            $user?->getAuthPassword(), $user?->password_change_required,
        ], JSON_THROW_ON_ERROR), config('app.key'));
    }
}
