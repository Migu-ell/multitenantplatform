<?php

namespace App\Http\Requests\Tenant;

use App\Models\Product;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ResolveRmaClaimRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        if (is_array($this->input('delivery_allocations'))) {
            $this->merge(['delivery_allocations' => array_filter($this->input('delivery_allocations'), fn ($pick) => ! is_array($pick) || ! in_array($pick['quantity'] ?? null, [null, '', 0, '0'], true))]);
        }
        if ($this->input('decision') === 'replaced' && ! $this->filled('replacement_source') && $this->filled('replacement_product_id')) {
            $this->merge(['replacement_source' => 'shop_stock']);
        }
    }

    public function authorize(): bool
    {
        return $this->user()?->can('update', $this->route('claim')) ?? false;
    }

    public function rules(): array
    {
        return [
            'decision' => ['required', Rule::in(['rejected', 'refunded', 'replaced'])],
            'refund_amount' => ['required_if:decision,refunded', 'prohibited_unless:decision,refunded', 'nullable', 'numeric', 'decimal:0,2', 'gt:0', 'max:99999999.99'],
            'replacement_source' => ['required_if:decision,replaced', 'prohibited_unless:decision,replaced', 'nullable', Rule::in(['shop_stock', 'manufacturer'])],
            'replacement_product_id' => ['required_if:replacement_source,shop_stock', 'prohibited_unless:replacement_source,shop_stock', 'nullable', 'integer', Rule::exists(Product::class, 'id')->where('is_active', true)->where('tracks_stock', true)],
            'resolution_notes' => ['required', 'string', 'max:2000'],
            'delivery_allocations' => ['nullable', 'array'],
            'delivery_allocations.*.delivery_id' => ['required', 'integer', 'min:1', 'distinct'],
            'delivery_allocations.*.quantity' => ['required', 'integer', 'min:1'],
        ];
    }
}
