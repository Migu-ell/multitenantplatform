<?php

namespace App\Http\Requests\SuperAdmin;

use App\Enums\SubscriptionTier;
use App\Support\Philippines\PhilippineMobileNumber;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreTenantRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user('central');

        return $user !== null
            && $user->role === 'super_admin'
            && $user->is_active;
    }

    public function rules(): array
    {
        return [
            'shop_name' => ['required', 'string', 'max:100', 'unique:central.tenants,shop_name'],
            'business_address' => ['nullable', 'string', 'max:255'],
            'owner_name' => ['required', 'string', 'max:100'],
            'email' => ['required', 'email:rfc', 'max:255', 'unique:central.tenants,email'],
            'phone_number' => ['required', 'string', 'regex:/\A09[0-9]{9}\z/D'],
            'password' => ['required', 'string', 'min:8', 'max:255'],
            'status' => ['required', 'in:active,inactive'],
            'subscription_tier' => ['required', Rule::enum(SubscriptionTier::class)],
        ];
    }

    protected function prepareForValidation(): void
    {
        $phoneNumber = $this->input('phone_number');

        if (! is_string($phoneNumber)) {
            return;
        }

        $normalized = PhilippineMobileNumber::normalize($phoneNumber);

        if ($normalized !== null) {
            $this->merge(['phone_number' => $normalized]);
        }
    }

    public function messages(): array
    {
        return [
            'email.email' => 'Enter a valid email address.',
            'phone_number.required' => 'Enter a contact number.',
            'phone_number.regex' => 'Enter a Philippine mobile number such as 09171234567 or +63 917 123 4567.',
        ];
    }
}
