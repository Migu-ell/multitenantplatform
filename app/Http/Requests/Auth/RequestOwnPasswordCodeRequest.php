<?php

namespace App\Http\Requests\Auth;

use Illuminate\Foundation\Http\FormRequest;

class RequestOwnPasswordCodeRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->role === 'shop_admin';
    }

    public function rules(): array
    {
        return ['current_password' => ['required', 'current_password:web']];
    }
}
