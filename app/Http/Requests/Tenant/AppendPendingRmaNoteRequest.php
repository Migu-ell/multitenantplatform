<?php

namespace App\Http\Requests\Tenant;

use Illuminate\Foundation\Http\FormRequest;

class AppendPendingRmaNoteRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('update', $this->route('claim')) ?? false;
    }

    public function rules(): array
    {
        return ['note' => ['required', 'string', 'max:500']];
    }
}
