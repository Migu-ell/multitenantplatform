<?php

namespace App\Http\Requests\Tenant;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ProductListRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'q' => ['nullable', 'string', 'max:100'],
            'stock_status' => ['nullable', 'string', Rule::in(['low'])],
            'sort' => ['nullable', 'string', Rule::in(['sku', 'name', 'category', 'price', 'cost', 'stock', 'uom', 'newest', 'oldest', 'name_asc', 'name_desc'])],
            'direction' => ['nullable', 'string', Rule::in(['asc', 'desc'])],
        ];
    }
}
