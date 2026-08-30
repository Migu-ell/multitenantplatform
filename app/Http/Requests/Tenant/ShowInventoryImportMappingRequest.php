<?php

declare(strict_types=1);

namespace App\Http\Requests\Tenant;

use App\Models\InventoryImportBatch;
use Illuminate\Foundation\Http\FormRequest;

final class ShowInventoryImportMappingRequest extends FormRequest
{
    public function authorize(): bool
    {
        $batch = $this->route('batch');

        return $batch instanceof InventoryImportBatch
            && ($this->user()?->can('view', $batch) ?? false);
    }

    public function rules(): array
    {
        return [
            'worksheet' => ['nullable', 'string', 'max:128'],
        ];
    }
}
