<?php

declare(strict_types=1);

namespace App\Http\Requests\SuperAdmin;

use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class UpdateAdministratorEmailRequest extends FormRequest
{
    protected $errorBag = 'administratorEmail';

    protected function failedValidation(Validator $validator): void
    {
        $this->session()->flash('administrator_id', (int) $this->route('administrator'));
        throw new ValidationException($validator, redirect()->to($this->getRedirectUrl())
            ->withErrors($validator, $this->errorBag)
            ->withInput($this->except(['current_password', 'code'])), $this->errorBag);
    }

    protected function getRedirectUrl(): string
    {
        return route('admin.tenants.show', $this->route('tenant')).'#administrator-email';
    }

    public function authorize(): bool
    {
        $actor = $this->user('central');

        return $actor !== null && $actor->role === 'super_admin' && $actor->is_active;
    }

    public function rules(): array
    {
        return [
            'email' => ['required', 'string', 'email:rfc', 'max:255', 'confirmed'],
            'expected_email' => ['required', 'string', 'email:rfc', 'max:255'],
            'expected_tenant_email' => ['required', 'string', 'email:rfc', 'max:255'],
            'current_password' => ['required', 'string', 'current_password:central'],
            'challenge_id' => ['required', 'uuid'],
            'code' => ['required', 'string', 'regex:/\A[0-9]{6}\z/'],
        ];
    }

    protected function prepareForValidation(): void
    {
        foreach (['email', 'email_confirmation'] as $field) {
            if (is_string($this->input($field))) {
                $this->merge([$field => Str::lower(trim($this->input($field)))]);
            }
        }
    }
}
