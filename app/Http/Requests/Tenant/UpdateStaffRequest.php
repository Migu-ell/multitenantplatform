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
        $this->member = User::whereIn('role', ['cashier', 'technician'])->find($this->route('staff'));

        return $this->member !== null && ($this->user()?->can('update', $this->member) ?? false);
    }

    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:150'],
            'email' => ['required', 'email', 'max:150', Rule::unique(User::class, 'email')->ignore($this->member)],
            'role' => ['required', Rule::in(['cashier', 'technician'])],
            'password' => ['nullable', 'string', 'min:12', 'max:255'],
        ];
    }
}
