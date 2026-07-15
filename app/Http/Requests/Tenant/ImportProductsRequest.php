<?php

namespace App\Http\Requests\Tenant;

use App\Models\Product;
use Illuminate\Foundation\Http\FormRequest;

class ImportProductsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('import', Product::class) ?? false;
    }

    public function rules(): array
    {
        return [
            'sql_file' => [
                'required',
                'file',
                'max:2048',
                'mimetypes:text/plain,application/sql,application/x-sql',
            ],
        ];
    }
}
