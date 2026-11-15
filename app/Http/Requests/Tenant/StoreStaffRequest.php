<?php

namespace App\Http\Requests\Tenant;

use App\Models\User;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreStaffRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('create', User::class) ?? false;
    }

    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:150'],
            'username' => ['required', 'string', 'min:3', 'max:50', 'regex:/\A[a-z0-9][a-z0-9._-]*\z/', Rule::unique(User::class, 'username')],
            'email' => ['nullable', 'email:rfc', 'max:150', Rule::unique(User::class, 'email')],
            'role' => ['required', Rule::in(User::STAFF_ROLES)],
            'can_create_products' => ['sometimes', Rule::prohibitedIf($this->input('role') !== 'inventory_clerk'), 'boolean'],
            'can_manage_pricing' => ['sometimes', Rule::prohibitedIf($this->input('role') !== 'inventory_clerk'), 'boolean'],
            'password' => ['required', 'string', 'min:12', 'max:255', 'confirmed'],
            'password_confirmation' => ['required'],
        ];
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('username'))) {
            $this->merge(['username' => strtolower(trim($this->input('username')))]);
        }
    }
}
