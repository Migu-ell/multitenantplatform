<?php

namespace App\Http\Requests\Auth;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rules\Password;

class ConfirmPasswordCodeRequest extends FormRequest
{
    public function authorize(): bool
    {
        return tenancy()->initialized && ($this->routeIs('password.store') || $this->user()?->role === 'shop_admin');
    }

    public function rules(): array
    {
        $rules = [
            'challenge_id' => ['required', 'uuid'],
            'code' => ['required', 'string', 'regex:/\A[0-9]{6}\z/'],
            'password' => ['required', Password::min(12), 'max:72'],
            'password_confirmation' => ['required', 'same:password'],
        ];
        if ($this->routeIs('password.store')) {
            $rules['email'] = ['required', 'email', 'max:255'];
        }

        return $rules;
    }
}
