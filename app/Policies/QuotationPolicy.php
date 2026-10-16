<?php

namespace App\Policies;

use App\Models\Quotation;
use App\Models\User;

class QuotationPolicy
{
    public function viewAny(User $user): bool
    {
        return in_array($user->role, ['shop_admin', 'cashier'], true);
    }

    public function create(User $user): bool
    {
        return $user->role === 'shop_admin';
    }

    public function view(User $user, Quotation $quotation): bool
    {
        return $this->viewAny($user) && $quotation->belongsToCurrentTenant();
    }

    public function convert(User $user, Quotation $quotation): bool
    {
        return $this->view($user, $quotation);
    }
}
