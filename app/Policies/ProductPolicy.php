<?php

namespace App\Policies;

use App\Models\Product;
use App\Models\User;

class ProductPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->belongsToCurrentTenant() && $user->is_active && in_array($user->role, ['shop_admin', 'inventory_clerk'], true);
    }

    public function view(User $user, Product $product): bool
    {
        return $this->viewAny($user) && $product->belongsToCurrentTenant();
    }

    public function create(User $user): bool
    {
        return $user->permitsProductCreation();
    }

    public function update(User $user, Product $product): bool
    {
        return $this->view($user, $product) && ($user->role === 'shop_admin'
            || ($product->is_draft ? $user->permitsProductCreation() : (bool) $product->is_active));
    }

    public function managePricing(User $user, Product $product): bool
    {
        return $this->update($user, $product) && $user->permitsProductPricing();
    }

    public function activate(User $user, Product $product): bool
    {
        return $this->view($user, $product) && $user->role === 'shop_admin' && $product->is_draft;
    }

    public function restock(User $user, Product $product): bool
    {
        return $this->update($user, $product);
    }

    public function correctStock(User $user, Product $product): bool
    {
        return $this->restock($user, $product) && $user->role === 'shop_admin';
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
