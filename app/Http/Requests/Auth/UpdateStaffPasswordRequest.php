<?php

namespace App\Http\Requests\Auth;

use App\Models\User;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rules\Password;

class UpdateStaffPasswordRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user('web');

        return tenancy()->initialized
            && $user?->belongsToCurrentTenant()
            && $user->is_active
            && in_array($user->role, User::STAFF_ROLES, true);
    }

    public function rules(): array
    {
        return [
            'current_password' => ['required', 'string', 'current_password:web'],
            'password' => ['required', 'string', 'confirmed', 'different:current_password', Password::min(12), 'max:72'],
        ];
    }
}
