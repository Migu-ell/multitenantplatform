<?php

namespace App\Http\Requests\Tenant;

use App\Models\InventoryImportBatch;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;

class ImportProductsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('create', InventoryImportBatch::class) ?? false;
    }

    public function rules(): array
    {
        $maximumKilobytes = (int) ceil(
            (int) config('imports.inventory.max_file_bytes', 10 * 1024 * 1024) / 1024,
        );

        return [
            'upload_token' => ['required', 'uuid'],
            'inventory_file' => [
                'required',
                'file',
                "max:{$maximumKilobytes}",
                'mimes:csv,xlsx,sql,txt',
                'mimetypes:text/plain,text/csv,application/csv,application/vnd.ms-excel,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet,application/zip,application/sql,application/x-sql',
            ],
        ];
    }

    protected function prepareForValidation(): void
    {
        if (! $this->hasFile('inventory_file') && $this->hasFile('sql_file')) {
            $this->files->set('inventory_file', $this->file('sql_file'));
        }

        if (! $this->filled('upload_token')) {
            $this->merge(['upload_token' => (string) Str::uuid()]);
        }
    }

    public function messages(): array
    {
        return [
            'inventory_file.required' => 'Choose a CSV, XLSX, or supported CESSNET export.',
            'inventory_file.mimes' => 'Use a CSV, XLSX, SQL, or TXT inventory file.',
            'inventory_file.mimetypes' => 'The file contents do not match a supported inventory format.',
            'inventory_file.max' => 'The inventory file must not be larger than 10 MB.',
        ];
    }
}
