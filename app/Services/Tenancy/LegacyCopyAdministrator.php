<?php

declare(strict_types=1);

namespace App\Services\Tenancy;

use App\Enums\ProvisioningErrorCode;
use App\Exceptions\TenantProvisioningException;
use Illuminate\Support\Facades\DB;

final class LegacyCopyAdministrator
{
    /** @return array{id: int, password_hash: string} */
    public function resolve(string $tenantId, string $sourceConnection): array
    {
        $administrator = DB::connection($sourceConnection)
            ->table('users')
            ->where('tenant_id', $tenantId)
            ->where('role', 'shop_admin')
            ->where('is_active', true)
            ->orderBy('id')
            ->first(['id', 'password']);
        $passwordHash = (string) ($administrator->password ?? '');

        if ($administrator === null
            || (int) $administrator->id < 1
            || mb_strlen($passwordHash) > 255
            || (password_get_info($passwordHash)['algoName'] ?? 'unknown') === 'unknown'
        ) {
            throw new TenantProvisioningException(ProvisioningErrorCode::CopyPreflightFailed);
        }

        return [
            'id' => (int) $administrator->id,
            'password_hash' => $passwordHash,
        ];
    }
}
