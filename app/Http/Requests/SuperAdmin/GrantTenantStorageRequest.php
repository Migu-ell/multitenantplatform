<?php

namespace App\Http\Requests\SuperAdmin;

use Illuminate\Foundation\Http\FormRequest;

class GrantTenantStorageRequest extends FormRequest
{
    public function authorize(): bool
    {
        $operator = $this->user('central');

        return $operator?->role === 'super_admin' && $operator->is_active;
    }

    public function rules(): array
    {
        return ['request_id' => ['required', 'uuid']];
    }
}
