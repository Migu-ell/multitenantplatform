<?php

declare(strict_types=1);

namespace App\Http\Requests\Tenant;

use App\Models\HistoricalImportBatch;
use Illuminate\Foundation\Http\FormRequest;

final class PrepareHistoricalImportRequest extends FormRequest
{
    public function authorize(): bool
    {
        $batch = $this->route('batch');

        return $batch instanceof HistoricalImportBatch && ($this->user()?->can('update', $batch) ?? false);
    }

    public function rules(): array
    {
        return [
            'batch_version' => ['required', 'integer', 'min:0'],
            'worksheet' => ['nullable', 'string', 'max:128'],
            'mapping' => ['nullable', 'array'],
            'mapping.*' => ['nullable', 'string', 'max:4096'],
        ];
    }

    /** @return array<string,string> */
    public function mapping(): array
    {
        return collect($this->validated('mapping', []))
            ->map(static fn (mixed $value): string => is_string($value) ? trim($value) : '')
            ->all();
    }
}
