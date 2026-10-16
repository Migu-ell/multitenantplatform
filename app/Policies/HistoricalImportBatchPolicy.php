<?php

namespace App\Policies;

use App\Models\HistoricalImportBatch;
use App\Models\User;

class HistoricalImportBatchPolicy
{
    public function create(User $user): bool
    {
        return $user->role === 'shop_admin' && $user->is_active;
    }

    public function view(User $user, HistoricalImportBatch $batch): bool
    {
        return $this->create($user);
    }

    public function update(User $user, HistoricalImportBatch $batch): bool
    {
        return $this->create($user);
    }
}
