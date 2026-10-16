<?php

namespace App\Http\Requests\Tenant;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class RecordManufacturerReviewRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('update', $this->route('claim')) ?? false;
    }

    public function rules(): array
    {
        return [
            'manufacturer_status' => ['required', Rule::in(['awaiting_review', 'approved', 'rejected'])],
            'manufacturer_name' => ['required', 'string', 'max:255'],
            'manufacturer_reference' => ['nullable', 'string', 'max:255'],
            'manufacturer_notes' => ['nullable', 'string', 'max:2000'],
        ];
    }
}
