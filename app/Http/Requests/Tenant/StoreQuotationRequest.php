<?php

namespace App\Http\Requests\Tenant;

use App\Models\Customer;
use App\Models\Product;
use App\Models\Quotation;
use App\Support\Sales\QuotationValidity;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreQuotationRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('create', Quotation::class) ?? false;
    }

    public function rules(): array
    {
        return [
            'customer_id' => ['nullable', 'integer', Rule::exists(Customer::class, 'id')],
            'customer_name' => ['required_without:customer_id', 'nullable', 'string', 'max:255'],
            'cart_items' => ['required', 'array', 'min:1', 'max:100'],
            'cart_items.*' => ['required', 'array:id,quantity'],
            'cart_items.*.id' => ['required', 'integer', 'distinct', Rule::exists(Product::class, 'id')],
            'cart_items.*.quantity' => ['required', 'integer', 'min:1', 'max:100000'],
            'discount' => ['nullable', 'decimal:0,2', 'min:0', 'max:99999999.99'],
            'discount_type' => ['sometimes', 'required', Rule::in(['amount', 'percent'])],
            'labor' => ['nullable', 'decimal:0,2', 'min:0', 'max:99999999.99'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'valid_until' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:'.QuotationValidity::today()],
        ];
    }
}
