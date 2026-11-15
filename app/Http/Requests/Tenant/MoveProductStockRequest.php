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
        $ability = $this->input('movement_type') === 'restock' ? 'restock' : 'correctStock';

        return $this->user()?->can($ability, $this->route('product')) ?? false;
    }

    public function rules(): array
    {
        return [
            'movement_type' => ['required', Rule::in(['restock', 'count_correction'])],
            'quantity' => ['required', 'integer', $this->input('movement_type') === 'restock' ? 'min:1' : 'min:0', 'max:2147483647'],
            'expected_stock' => ['required', 'integer', 'min:0', 'max:2147483647'],
            'reason' => ['required', 'string', 'min:3', 'max:1000'],
            'received_on' => ['nullable', 'date_format:Y-m-d'],
            'expires_on' => ['nullable', 'date_format:Y-m-d'],
            'lot_code' => ['nullable', 'string', 'max:100'],
            'delivery_allocations' => ['nullable', 'array'],
            'delivery_allocations.*.delivery_id' => ['required', 'integer', 'min:1', 'distinct'],
            'delivery_allocations.*.quantity' => ['required', 'integer', 'min:1'],
        ];
    }
}
