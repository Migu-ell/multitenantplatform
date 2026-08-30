<?php

namespace App\Enums;

enum InventoryImportBatchStatus: string
{
    case Uploaded = 'uploaded';
    case Validating = 'validating';
    case Ready = 'ready';
    case Importing = 'importing';
    case Completed = 'completed';
    case Failed = 'failed';
    case Expired = 'expired';
}
