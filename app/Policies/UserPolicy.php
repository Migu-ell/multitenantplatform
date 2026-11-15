<?php

namespace App\Policies;

use App\Models\User;

class UserPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->role === 'shop_admin';
    }

    public function view(User $user, User $member): bool
    {
        return $user->role === 'shop_admin' && in_array($member->role, User::STAFF_ROLES, true);
    }

    public function create(User $user): bool
    {
        return $user->role === 'shop_admin';
    }

    public function update(User $user, User $member): bool
    {
        return $this->view($user, $member);
    }

    public function delete(User $user, User $member): bool
    {
        return $this->view($user, $member);
    }
}
