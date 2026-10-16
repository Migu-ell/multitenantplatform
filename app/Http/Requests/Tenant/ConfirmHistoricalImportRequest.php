<?php

declare(strict_types=1);

namespace App\Http\Requests\Tenant;

use App\Models\HistoricalImportBatch;
use Illuminate\Foundation\Http\FormRequest;

final class ConfirmHistoricalImportRequest extends FormRequest
{
    public function authorize(): bool
    {
        $batch = $this->route('batch');

        return $batch instanceof HistoricalImportBatch && ($this->user()?->can('update', $batch) ?? false);
    }

    public function rules(): array
    {
        return [
            'batch_version' => ['required', 'integer', 'min:1'],
            'confirmation_token' => ['required', 'uuid'],
            'confirm_import' => ['accepted'],
        ];
    }
}
