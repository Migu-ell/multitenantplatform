<?php

declare(strict_types=1);

namespace App\Enums;

enum TenantDomainAccessState: string
{
    case Ready = 'ready';
    case Pending = 'pending';
    case Provisioning = 'provisioning';
    case Failed = 'failed';
    case Inactive = 'inactive';
    case Unavailable = 'unavailable';
    case Unknown = 'unknown';
}
