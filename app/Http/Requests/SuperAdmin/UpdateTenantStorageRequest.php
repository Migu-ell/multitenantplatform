<?php

namespace App\Http\Requests\SuperAdmin;

use App\Enums\SubscriptionTier;
use Illuminate\Validation\Rule;

class UpdateTenantStorageRequest extends GrantTenantStorageRequest
{
    public function rules(): array
    {
        return [
            ...parent::rules(),
            'total_gb' => ['required', 'numeric', 'decimal:0,3', 'min:0', 'max:2147483647', 'multiple_of:0.5'],
            'expected_extra_gb' => ['required', 'integer', 'min:0'],
            'expected_tier' => ['present', 'nullable', Rule::enum(SubscriptionTier::class)],
        ];
    }

    public function attributes(): array
    {
        return ['total_gb' => 'total storage'];
    }
}
