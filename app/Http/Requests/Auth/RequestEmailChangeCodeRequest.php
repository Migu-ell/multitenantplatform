<?php

namespace App\Http\Requests\Auth;

use App\Models\User;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class RequestEmailChangeCodeRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        if (is_string($this->input('new_email'))) {
            $this->merge(['new_email' => Str::lower(trim($this->input('new_email')))]);
        }
    }

    public function authorize(): bool
    {
        return $this->user()?->role === 'shop_admin';
    }

    public function rules(): array
    {
        return ['new_email' => ['required', 'email', 'max:255', Rule::unique(User::class, 'email')->ignore($this->user()->id)]];
    }
}
