<?php

declare(strict_types=1);

namespace App\Support\Tenancy;

use RuntimeException;

final class HostOnlySessionConfiguration
{
    public static function assertValid(?string $environment = null): void
    {
        $environment ??= app()->environment();

        if (in_array($environment, ['local', 'testing'], true)) {
            return;
        }

        $sessionDomain = config('session.domain');

        if ($sessionDomain !== null && $sessionDomain !== '') {
            throw new RuntimeException(
                'SESSION_DOMAIN must be empty so central and tenant sessions remain host-only.',
            );
        }
    }
}
