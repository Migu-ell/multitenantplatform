<?php

namespace App\Http\Requests\Tenant;

use App\Models\Customer;
use App\Models\RepairJob;
use App\Models\User;
use App\Support\Philippines\PhilippineMobileNumber;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreRepairJobRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('create', RepairJob::class) ?? false;
    }

    public function rules(): array
    {
        return [
            'customer_id' => ['nullable', Rule::exists(Customer::class, 'id')],
            'new_customer_name' => ['required_without:customer_id', 'nullable', 'string', 'max:150'],
            'new_customer_contact_number' => ['required_without_all:customer_id,new_customer_email', 'nullable', 'string', 'regex:/\A09[0-9]{9}\z/'],
            'new_customer_email' => ['required_without_all:customer_id,new_customer_contact_number', 'nullable', 'email:rfc', 'max:150'],
            'new_customer_address' => ['nullable', 'string', 'max:255'],
            'technician_id' => ['nullable', Rule::exists(User::class, 'id')->where('role', 'technician')->where('is_active', true)],
            'device' => ['required', 'string', 'max:150'],
            'issue_description' => ['nullable', 'string'],
            'status' => ['required', Rule::in(['pending', 'in_progress', 'completed', 'released'])],
            'estimated_cost' => ['nullable', 'numeric', 'min:0'],
        ];
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('new_customer_contact_number'))) {
            $normalized = PhilippineMobileNumber::normalize($this->input('new_customer_contact_number'));
            if ($normalized !== null) {
                $this->merge(['new_customer_contact_number' => $normalized]);
            }
        }
    }

    public function messages(): array
    {
        return [
            'new_customer_contact_number.required_without_all' => 'Add a phone number or email so the shop can contact this customer.',
            'new_customer_email.required_without_all' => 'Add a phone number or email so the shop can contact this customer.',
            'new_customer_contact_number.regex' => 'Enter a Philippine mobile number such as 09171234567 or +63 917 123 4567.',
        ];
    }
}
