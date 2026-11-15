<?php

namespace App\Http\Requests\Tenant;

use App\Models\Category;
use App\Models\Product;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreProductRequest extends FormRequest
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
        return $this->user()?->can('create', Product::class) ?? false;
    }

    public function rules(): array
    {
        $rules = [
            'is_active' => ['missing'],
            'is_draft' => ['missing'],
            'tracks_stock' => ['sometimes', 'boolean'],
            'tracks_expiry' => ['sometimes', 'boolean', Rule::prohibitedIf(fn () => $this->has('tracks_stock') && ! $this->boolean('tracks_stock') && $this->boolean('tracks_expiry'))],
            'received_on' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:'.now('Asia/Manila')->toDateString(), Rule::prohibitedIf(fn () => (int) $this->input('stock') <= 0)],
            'expires_on' => ['nullable', 'date_format:Y-m-d', Rule::prohibitedIf(fn () => ! $this->boolean('tracks_expiry') || (int) $this->input('stock') <= 0)],
            'lot_code' => ['nullable', 'string', 'max:100', Rule::prohibitedIf(fn () => (int) $this->input('stock') <= 0)],
            'name' => ['required', 'string', 'max:100'],
            'category_id' => ['nullable', 'integer', Rule::exists(Category::class, 'id')],
            'category_name' => ['nullable', 'string', 'max:255'],
            'sku' => [
                'nullable',
                'string',
                'max:100',
                Rule::unique(Product::class, 'sku'),
                function (string $attribute, mixed $value, \Closure $fail): void {
                    if (is_string($value) && Product::query()
                        ->whereRaw('LOWER(TRIM(sku)) = ?', [mb_strtolower(trim($value))])
                        ->exists()) {
                        $fail('The SKU has already been taken.');
                    }
                },
            ],
            'price' => ['required', 'decimal:0,2', 'min:0', 'max:99999999.99'],
            'cost' => ['nullable', 'decimal:0,2', 'min:0', 'max:99999999.99'],
            'stock' => ['required', 'integer', 'min:0', 'max:2147483647', function (string $attribute, mixed $value, \Closure $fail): void {
                if ($this->has('tracks_stock') && ! $this->boolean('tracks_stock') && (int) $value !== 0) {
                    $fail('Services must start with zero stock. Keep physical materials as separate tracked products.');
                }
            }],
            'low_stock_threshold' => ['required', 'integer', 'min:0', 'max:2147483647'],
            'warranty_days' => ['prohibited'],
            'uom' => ['nullable', 'string', 'max:50'],
            'alt_uom' => ['nullable', 'string', 'max:50'],
            'alt_factor' => ['nullable', 'decimal:0,2', 'min:0', 'max:999999.99'],
            'alt_price' => ['nullable', 'decimal:0,2', 'min:0', 'max:99999999.99'],
        ];

        if ($this->user()?->role === 'inventory_clerk') {
            foreach (['alt_uom', 'alt_factor', 'alt_price'] as $field) {
                $rules[$field] = ['missing'];
            }
            if (! $this->user()->permitsProductPricing()) {
                $rules['price'] = ['missing'];
                $rules['cost'] = ['missing'];
            }
        }

        return $rules;
    }
}
