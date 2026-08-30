<?php

namespace App\Http\Requests\SuperAdmin;

class UpdateTenantRequest extends StoreTenantRequest
{
    public function rules(): array
    {
        return [
            'shop_name' => ['required', 'string', 'max:100'],
            'business_address' => ['nullable', 'string', 'max:255'],
            'owner_name' => ['required', 'string', 'max:100'],
            'phone_number' => ['nullable', 'string', 'regex:/\A09[0-9]{9}\z/D'],
            'username' => ['nullable', 'string', 'max:50'],
            'status' => ['required', 'in:active,inactive'],
        ];
    }
}
