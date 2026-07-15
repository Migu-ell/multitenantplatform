<?php

namespace App\Policies;

use App\Models\Sale;
use App\Models\User;

class SalePolicy
{
    public function viewAny(User $user): bool
    {
        return in_array($user->role, ['shop_admin', 'cashier'], true);
    }

    public function view(User $user, Sale $sale): bool
    {
        return $user->role === 'shop_admin' || ($user->role === 'cashier' && $sale->cashier_id === $user->id);
    }

    public function create(User $user): bool
    {
        return in_array($user->role, ['shop_admin', 'cashier'], true);
    }

    public function update(User $user, Sale $sale): bool
    {
        return false;
    }

    public function delete(User $user, Sale $sale): bool
    {
        return false;
    }
}
