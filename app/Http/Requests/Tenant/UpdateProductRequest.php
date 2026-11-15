<?php

namespace App\Http\Requests\Tenant;

use App\Models\Category;
use App\Models\Product;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateProductRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        if (is_string($this->input('category_name'))) {
            $this->merge(['category_name' => trim($this->input('category_name'))]);
        }
        $sku = $this->input('sku');
        if (is_string($sku)) {
            $this->merge(['sku' => trim($sku) === '' ? null : trim($sku)]);
        }
    }

    public function authorize(): bool
    {
        return $this->user()?->can('update', $this->route('product')) ?? false;
    }

    public function rules(): array
    {
        /** @var Product $product */
        $product = $this->route('product');

        if ($this->user()?->role === 'inventory_clerk') {
            $rules = [
                'name' => ['required', 'string', 'max:100'],
                'category_id' => ['nullable', 'integer', Rule::exists(Category::class, 'id')],
                'category_name' => ['nullable', 'string', 'max:255'],
                'low_stock_threshold' => ['required', 'integer', 'min:0', 'max:2147483647'],
                'sku' => ['missing'], 'price' => ['missing'], 'cost' => ['missing'],
                'stock' => ['missing'], 'tracks_stock' => ['missing'], 'tracks_expiry' => ['missing'], 'is_active' => ['missing'],
                'warranty_days' => ['missing'], 'uom' => ['missing'], 'alt_uom' => ['missing'],
                'alt_factor' => ['missing'], 'alt_price' => ['missing'],
                'is_draft' => ['missing'], 'activate' => ['missing'], 'expected_review' => ['missing'],
            ];
            if ($this->user()->permitsProductPricing()) {
                $rules['price'] = ['required', 'decimal:0,2', 'min:0', 'max:99999999.99'];
                $rules['cost'] = ['nullable', 'decimal:0,2', 'min:0', 'max:99999999.99'];
                $rules['alt_price'] = ['sometimes', 'nullable', 'decimal:0,2', 'min:0', 'max:99999999.99'];
            }

            return $rules;
        }

        return [
            'is_active' => ['missing'],
            'is_draft' => ['missing'],
            'activate' => ['sometimes', 'accepted'],
            'expected_review' => [Rule::requiredIf($product->is_draft || $this->boolean('activate')), 'string', 'size:64'],
            'stock' => ['prohibited'],
            'tracks_stock' => ['sometimes', 'boolean'],
            'tracks_expiry' => ['sometimes', 'boolean'],
            'name' => ['required', 'string', 'max:100'],
            'category_id' => ['nullable', 'integer', Rule::exists(Category::class, 'id')],
            'category_name' => ['nullable', 'string', 'max:255'],
            'sku' => [
                'nullable',
                'string',
                'max:100',
                Rule::unique(Product::class, 'sku')->ignore($product),
                function (string $attribute, mixed $value, \Closure $fail) use ($product): void {
                    if (is_string($value) && Product::query()
                        ->whereKeyNot($product->getKey())
                        ->whereRaw('LOWER(TRIM(sku)) = ?', [mb_strtolower(trim($value))])
                        ->exists()) {
                        $fail('The SKU has already been taken.');
                    }
                },
            ],
            'price' => ['required', 'decimal:0,2', 'min:0', 'max:99999999.99'],
            'cost' => ['nullable', 'decimal:0,2', 'min:0', 'max:99999999.99'],
            'low_stock_threshold' => ['required', 'integer', 'min:0', 'max:2147483647'],
            'warranty_days' => ['prohibited'],
            'uom' => ['nullable', 'string', 'max:50'],
            'alt_uom' => ['nullable', 'string', 'max:50'],
            'alt_factor' => ['nullable', 'decimal:0,2', 'min:0', 'max:999999.99'],
            'alt_price' => ['nullable', 'decimal:0,2', 'min:0', 'max:99999999.99'],
        ];
    }
}
