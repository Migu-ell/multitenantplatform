<?php

namespace App\Enums;

enum TenantDatabaseOwnerKind: string
{
    case Provisioning = 'provisioning';
    case LegacyCopy = 'legacy_copy';
}
