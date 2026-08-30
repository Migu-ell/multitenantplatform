<?php

declare(strict_types=1);

namespace App\Http\Requests\Tenant;

use App\Models\InventoryImportBatch;
use App\Services\Imports\InventoryHeaderAliasMapper;
use App\Services\Imports\InventoryImportSourceInspector;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;
use Throwable;

final class PrepareInventoryImportRequest extends FormRequest
{
    public function authorize(): bool
    {
        $batch = $this->route('batch');

        return $batch instanceof InventoryImportBatch
            && ($this->user()?->can('update', $batch) ?? false);
    }

    public function rules(): array
    {
        /** @var InventoryImportBatch $batch */
        $batch = $this->route('batch');
        $generic = in_array($batch->adapter, ['csv', 'xlsx'], true);
        $rules = [
            'batch_version' => ['required', 'integer', 'min:0'],
            'worksheet' => [$batch->adapter === 'xlsx' ? 'required' : 'nullable', 'string', 'max:128'],
            'mapping' => [$generic ? 'required' : 'prohibited', 'array'],
        ];

        foreach (InventoryHeaderAliasMapper::FIELDS as $field) {
            if (! $generic) {
                continue;
            }

            $rules["mapping.{$field}"] = [
                in_array($field, ['sku', 'name', 'price'], true) ? 'required' : 'nullable',
                'string',
                'max:4096',
            ];
        }

        return $rules;
    }

    /** @return array<int, callable(Validator): void> */
    public function after(): array
    {
        return [function (Validator $validator): void {
            /** @var InventoryImportBatch $batch */
            $batch = $this->route('batch');
            if (! in_array($batch->adapter, ['csv', 'xlsx'], true) || $validator->errors()->isNotEmpty()) {
                return;
            }

            try {
                $inspection = app(InventoryImportSourceInspector::class)->inspect(
                    $batch,
                    $this->string('worksheet')->trim()->value() ?: null,
                );
            } catch (Throwable) {
                $validator->errors()->add('inventory_file', 'The uploaded inventory source could not be inspected safely.');

                return;
            }

            $headers = $inspection['headers'];
            $mapping = $this->validatedMapping();
            foreach ($mapping as $field => $header) {
                if (! in_array($header, $headers, true)) {
                    $validator->errors()->add("mapping.{$field}", 'Choose a column from the selected source.');
                }
            }

            $normalized = array_map(
                static fn (string $header): string => mb_strtolower(trim($header)),
                array_values($mapping),
            );
            if (count($normalized) !== count(array_unique($normalized))) {
                $validator->errors()->add('mapping', 'Each source column can be mapped only once.');
            }
        }];
    }

    /** @return array<string, string> */
    public function validatedMapping(): array
    {
        $mapping = $this->input('mapping', []);
        if (! is_array($mapping)) {
            return [];
        }

        $allowed = array_flip(InventoryHeaderAliasMapper::FIELDS);

        return collect($mapping)
            ->filter(static fn (mixed $header, mixed $field): bool => is_string($field)
                && array_key_exists($field, $allowed)
                && is_string($header)
                && trim($header) !== '')
            ->map(static fn (string $header): string => trim($header))
            ->all();
    }
}
