<?php

namespace App\Enums;

enum ProvisioningAttemptState: string
{
    case Pending = 'pending';
    case Running = 'running';
    case Succeeded = 'succeeded';
    case Failed = 'failed';
}
