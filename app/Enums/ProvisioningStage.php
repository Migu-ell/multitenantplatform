<?php

namespace App\Enums;

enum ProvisioningStage: string
{
    case Pending = 'pending';
    case Claimed = 'claimed';
    case DatabaseCreated = 'database_created';
    case Migrated = 'migrated';
    case RuntimeGranted = 'runtime_granted';
    case AdminCreated = 'admin_created';
    case DataCopied = 'data_copied';
    case Verified = 'verified';
}
