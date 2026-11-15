<?php

namespace App\Http\Requests\Tenant;

use App\Models\Product;
use App\Models\Sale;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreSaleRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        if (is_string($this->input('cart_items'))) {
            $decoded = json_decode($this->input('cart_items'), true);
            $this->merge(['cart_items' => json_last_error() === JSON_ERROR_NONE ? $decoded : null]);
        }
    }

    public function authorize(): bool
    {
        return $this->user()?->can('create', Sale::class) ?? false;
    }

    public function rules(): array
    {
        return [
            'payment_method' => ['required', Rule::in(['cash'])],
            'customer_name' => ['nullable', 'string', 'max:255'],
            'amount_paid' => ['required', 'decimal:0,2', 'min:0', 'max:99999999.99'],
            'discount' => ['nullable', 'decimal:0,2', 'min:0', 'max:99999999.99'],
            'discount_type' => ['sometimes', 'required', Rule::in(['amount', 'percent'])],
            'cart_items' => ['required', 'array', 'min:1', 'max:100'],
            'cart_items.*' => ['required', 'array:id,quantity,delivery_allocations'],
            'cart_items.*.id' => ['required', 'integer', Rule::exists(Product::class, 'id')],
            'cart_items.*.quantity' => ['required', 'integer', 'min:1', 'max:100000'],
            'cart_items.*.delivery_allocations' => ['sometimes', 'array', 'max:100'],
            'cart_items.*.delivery_allocations.*' => ['required', 'array:delivery_id,quantity'],
            'cart_items.*.delivery_allocations.*.delivery_id' => ['required', 'integer', 'min:1'],
            'cart_items.*.delivery_allocations.*.quantity' => ['required', 'integer', 'min:1', 'max:100000'],
        ];
    }
}
