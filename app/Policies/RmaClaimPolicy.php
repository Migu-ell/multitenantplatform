<?php

namespace App\Policies;

use App\Models\RmaClaim;
use App\Models\User;

class RmaClaimPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->role === 'shop_admin';
    }

    public function create(User $user): bool
    {
        return $this->viewAny($user);
    }

    public function view(User $user, RmaClaim $claim): bool
    {
        return $this->viewAny($user) && $claim->belongsToCurrentTenant();
    }

    public function update(User $user, RmaClaim $claim): bool
    {
        return $this->view($user, $claim);
    }
}
