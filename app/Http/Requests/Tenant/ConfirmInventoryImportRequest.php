<?php

declare(strict_types=1);

namespace App\Http\Requests\Tenant;

use App\Enums\InventoryImportDuplicateStrategy;
use App\Models\InventoryImportBatch;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class ConfirmInventoryImportRequest extends FormRequest
{
    public function authorize(): bool
    {
        $batch = $this->route('batch');

        return $batch instanceof InventoryImportBatch
            && ($this->user()?->can('update', $batch) ?? false);
    }

    public function rules(): array
    {
        return [
            'batch_version' => ['required', 'integer', 'min:0'],
            'confirmation_token' => ['required', 'uuid'],
            'duplicate_strategy' => ['required', Rule::enum(InventoryImportDuplicateStrategy::class)],
            'confirm_import' => ['accepted'],
        ];
    }

    public function messages(): array
    {
        return [
            'confirm_import.accepted' => 'Confirm that you reviewed the import summary before continuing.',
        ];
    }
}
