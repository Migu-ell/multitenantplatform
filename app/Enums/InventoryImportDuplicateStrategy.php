<?php

namespace App\Enums;

enum InventoryImportDuplicateStrategy: string
{
    case Fail = 'fail';
    case Skip = 'skip';
    case Update = 'update';
}
