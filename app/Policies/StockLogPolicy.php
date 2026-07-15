<?php

namespace App\Policies;

use App\Models\StockLog;
use App\Models\User;

class StockLogPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->role === 'shop_admin';
    }

    public function view(User $user, StockLog $log): bool
    {
        return $user->role === 'shop_admin';
    }

    public function create(User $user): bool
    {
        return false;
    }

    public function update(User $user, StockLog $log): bool
    {
        return false;
    }

    public function delete(User $user, StockLog $log): bool
    {
        return false;
    }
}
