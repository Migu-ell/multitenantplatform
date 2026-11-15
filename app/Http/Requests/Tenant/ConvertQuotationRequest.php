<?php

namespace App\Http\Requests\Tenant;

use Illuminate\Foundation\Http\FormRequest;

class ConvertQuotationRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('convert', $this->route('quotation')) ?? false;
    }

    public function rules(): array
    {
        return [
            'confirmed' => ['accepted'], 'amount_paid' => ['required', 'decimal:0,2', 'min:0', 'max:99999999.99'],
            'delivery_allocations' => ['sometimes', 'array', 'max:100'],
            'delivery_allocations.*' => ['array', 'max:100'],
            'delivery_allocations.*.*' => ['array:delivery_id,quantity'],
            'delivery_allocations.*.*.delivery_id' => ['required', 'integer', 'min:1'],
            'delivery_allocations.*.*.quantity' => ['required', 'integer', 'min:0', 'max:100000'],
        ];
    }
}
