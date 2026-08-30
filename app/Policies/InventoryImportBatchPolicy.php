<?php

namespace App\Policies;

use App\Models\InventoryImportBatch;
use App\Models\User;

class InventoryImportBatchPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->role === 'shop_admin';
    }

    public function view(User $user, InventoryImportBatch $batch): bool
    {
        return $user->role === 'shop_admin';
    }

    public function create(User $user): bool
    {
        return $user->role === 'shop_admin';
    }

    public function update(User $user, InventoryImportBatch $batch): bool
    {
        return $user->role === 'shop_admin';
    }

    public function delete(User $user, InventoryImportBatch $batch): bool
    {
        return false;
    }
}
