<?php

declare(strict_types=1);

namespace App\Actions\Sales;

use Illuminate\Contracts\Auth\Authenticatable;
use LogicException;
use Stancl\Tenancy\Contracts\Tenant;

final class BuildOfflineOwnerKeyAction
{
    /**
     * Build a client-side partition key only. This value grants no authority.
     */
    public function execute(?Tenant $tenant, ?Authenticatable $user): string
    {
        if ($tenant === null || $user === null) {
            throw new LogicException('Offline owner context requires an initialized tenant and authenticated user.');
        }

        $tenantKey = $tenant->getTenantKey();
        $userIdentifier = $user->getAuthIdentifier();

        if ((! is_string($tenantKey) && ! is_int($tenantKey))
            || (! is_string($userIdentifier) && ! is_int($userIdentifier))
            || (string) $tenantKey === ''
            || (string) $userIdentifier === ''
        ) {
            throw new LogicException('Offline owner context requires stable tenant and user identifiers.');
        }

        $owner = json_encode([
            'tenant_key' => (string) $tenantKey,
            'user_identifier' => (string) $userIdentifier,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);

        return hash('sha256', $owner);
    }
}
