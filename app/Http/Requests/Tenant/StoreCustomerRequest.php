<?php

namespace App\Http\Requests\Tenant;

use App\Models\Customer;
use App\Support\Philippines\PhilippineMobileNumber;
use Illuminate\Foundation\Http\FormRequest;

class StoreCustomerRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('create', Customer::class) ?? false;
    }

    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:150'],
            'email' => ['nullable', 'email:rfc', 'max:150'],
            'contact_number' => ['nullable', 'string', 'regex:/\A09[0-9]{9}\z/'],
        ];
    }

    protected function prepareForValidation(): void
    {
        $contactNumber = $this->input('contact_number');

        if (! is_string($contactNumber)) {
            return;
        }

        $normalized = PhilippineMobileNumber::normalize($contactNumber);

        if ($normalized !== null) {
            $this->merge(['contact_number' => $normalized]);
        }
    }

    public function messages(): array
    {
        return [
            'email.email' => 'Enter a valid email address.',
            'contact_number.regex' => 'Enter a Philippine mobile number such as 09171234567 or +63 917 123 4567.',
        ];
    }
}
