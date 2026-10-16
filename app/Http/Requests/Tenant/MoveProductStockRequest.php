<?php

namespace App\Http\Requests\Tenant;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class MoveProductStockRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        if (is_string($this->input('reason'))) {
            $this->merge(['reason' => trim($this->input('reason'))]);
        }
    }

    public function authorize(): bool
    {
        return $this->user()?->can('update', $this->route('product')) ?? false;
    }

    public function rules(): array
    {
        return [
            'movement_type' => ['required', Rule::in(['restock', 'count_correction'])],
            'quantity' => ['required', 'integer', $this->input('movement_type') === 'restock' ? 'min:1' : 'min:0', 'max:2147483647'],
            'expected_stock' => ['required', 'integer', 'min:0', 'max:2147483647'],
            'reason' => ['required', 'string', 'min:3', 'max:1000'],
        ];
    }
}
