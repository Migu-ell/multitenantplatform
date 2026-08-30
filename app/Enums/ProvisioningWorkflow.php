<?php

declare(strict_types=1);

namespace App\Enums;

enum ProvisioningWorkflow: string
{
    case Provisioning = 'provisioning';
    case LegacyCopy = 'legacy_copy';
}
