<?php

namespace App\Http\Requests\SuperAdmin;

use App\Enums\SubscriptionTier;
use Illuminate\Validation\Rule;

class UpdateTenantRequest extends StoreTenantRequest
{
    public function rules(): array
    {
        return [
            'shop_name' => ['required', 'string', 'max:100'],
            'business_address' => ['nullable', 'string', 'max:255'],
            'owner_name' => ['required', 'string', 'max:100'],
            'phone_number' => ['required', 'string', 'regex:/\A09[0-9]{9}\z/D'],
            'status' => ['required', 'in:active,inactive'],
            'subscription_tier' => ['sometimes', 'required', Rule::enum(SubscriptionTier::class)],
        ];
    }
}
