<?php

declare(strict_types=1);

namespace App\Http\Requests\Tenant;

use App\Models\HistoricalImportBatch;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class UploadHistoricalImportRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('create', HistoricalImportBatch::class) ?? false;
    }

    public function rules(): array
    {
        return [
            'history_file' => ['required', 'file', 'max:'.(int) ceil(config('imports.history.max_file_bytes') / 1024)],
            'kind' => ['required', Rule::in(['sales', 'repairs'])],
            'source_system' => ['nullable', 'string', 'max:64', 'regex:/\A[a-zA-Z0-9_ .-]+\z/'],
            'timezone' => ['required', Rule::in(['Asia/Manila', 'UTC'])],
            'include_inventory' => ['nullable', 'boolean'],
            'upload_token' => ['required', 'uuid'],
        ];
    }
}
