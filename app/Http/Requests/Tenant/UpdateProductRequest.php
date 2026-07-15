<?php

namespace App\Http\Requests\Tenant;

use App\Models\Category;
use App\Models\Product;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateProductRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('update', $this->route('product')) ?? false;
    }

    public function rules(): array
    {
        /** @var Product $product */
        $product = $this->route('product');

        return [
            'name' => ['required', 'string', 'max:100'],
            'category_id' => ['nullable', 'integer', Rule::exists(Category::class, 'id')],
            'sku' => ['nullable', 'string', 'max:100', Rule::unique(Product::class, 'sku')->ignore($product)],
            'price' => ['required', 'decimal:0,2', 'min:0', 'max:99999999.99'],
            'cost' => ['nullable', 'decimal:0,2', 'min:0', 'max:99999999.99'],
            'low_stock_threshold' => ['required', 'integer', 'min:0', 'max:2147483647'],
            'uom' => ['nullable', 'string', 'max:50'],
            'alt_uom' => ['nullable', 'string', 'max:50'],
            'alt_factor' => ['nullable', 'decimal:0,2', 'min:0', 'max:999999.99'],
            'alt_price' => ['nullable', 'decimal:0,2', 'min:0', 'max:99999999.99'],
        ];
    }
}
