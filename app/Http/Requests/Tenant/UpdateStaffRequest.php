<?php

namespace App\Http\Requests\Tenant;

use App\Models\User;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateStaffRequest extends FormRequest
{
    private ?User $member = null;

    public function authorize(): bool
    {
        $this->member = User::whereIn('role', User::STAFF_ROLES)->find($this->route('staff'));

        return $this->member !== null && ($this->user()?->can('update', $this->member) ?? false);
    }

    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:150'],
            'username' => ['required', 'string', 'min:3', 'max:50', 'regex:/\A[a-z0-9][a-z0-9._-]*\z/', Rule::unique(User::class, 'username')->ignore($this->member)],
            'email' => ['nullable', 'email:rfc', 'max:150', Rule::unique(User::class, 'email')->ignore($this->member)],
            'role' => ['required', Rule::in(User::STAFF_ROLES)],
            'can_create_products' => ['sometimes', Rule::prohibitedIf($this->input('role') !== 'inventory_clerk'), 'boolean'],
            'can_manage_pricing' => ['sometimes', Rule::prohibitedIf($this->input('role') !== 'inventory_clerk'), 'boolean'],
            'password' => ['prohibited'],
        ];
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('username'))) {
            $this->merge(['username' => strtolower(trim($this->input('username')))]);
        }
    }
}
