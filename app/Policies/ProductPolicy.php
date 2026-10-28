<?php

namespace App\Policies;

use App\Models\Product;
use App\Models\User;

class ProductPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->role === 'shop_admin';
    }

    public function view(User $user, Product $product): bool
    {
        return $user->role === 'shop_admin';
    }

    public function create(User $user): bool
    {
        return $user->role === 'shop_admin';
    }

    public function update(User $user, Product $product): bool
    {
        return $user->role === 'shop_admin';
    }

    public function delete(User $user, Product $product): bool
    {
        return $user->role === 'shop_admin';
    }

    public function restore(User $user, Product $product): bool
    {
        return false;
    }

    public function forceDelete(User $user, Product $product): bool
    {
        return false;
    }

    public function import(User $user): bool
    {
        return $user->role === 'shop_admin';
    }

    public function export(User $user): bool
    {
        return $user->role === 'shop_admin';
    }
}
