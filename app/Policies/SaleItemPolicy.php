<?php

namespace App\Policies;

use App\Models\SaleItem;
use App\Models\User;

class SaleItemPolicy
{
    public function view(User $user, SaleItem $item): bool
    {
        return $user->can('view', $item->sale);
    }

    public function create(User $user): bool
    {
        return false;
    }

    public function update(User $user, SaleItem $item): bool
    {
        return false;
    }

    public function delete(User $user, SaleItem $item): bool
    {
        return false;
    }
}
