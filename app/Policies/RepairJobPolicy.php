<?php

namespace App\Policies;

use App\Models\RepairJob;
use App\Models\User;

class RepairJobPolicy
{
    public function viewAny(User $user): bool
    {
        return in_array($user->role, ['shop_admin', 'technician'], true);
    }

    public function view(User $user, RepairJob $job): bool
    {
        return $user->role === 'shop_admin' || ($user->role === 'technician' && $job->technician_id === $user->id);
    }

    public function create(User $user): bool
    {
        return $user->role === 'shop_admin';
    }

    public function update(User $user, RepairJob $job): bool
    {
        return $job->status !== 'completed' && $this->view($user, $job);
    }

    public function delete(User $user, RepairJob $job): bool
    {
        return $job->status !== 'completed' && $user->role === 'shop_admin';
    }
}
