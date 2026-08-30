<?php

namespace App\Services\Imports;

use App\Exceptions\Imports\InventoryImportException;
use App\ValueObjects\Imports\InventoryHeaderMapping;
use App\ValueObjects\Imports\InventoryImportRowError;
use Illuminate\Support\Str;

final class InventoryHeaderAliasMapper
{
    public const FIELDS = [
        'sku', 'name', 'price', 'category', 'cost', 'opening_stock',
        'low_stock_threshold', 'uom', 'alt_uom', 'alt_factor', 'alt_price',
    ];

    private const REQUIRED = ['sku', 'name', 'price'];

    private const ALIASES = [
        'sku' => ['sku', 'item_code', 'item_no', 'product_code', 'stock_code'],
        'name' => ['name', 'product_name', 'item_name', 'description'],
        'price' => ['price', 'selling_price', 'retail_price', 'unit_price'],
        'category' => ['category', 'product_category', 'group', 'department'],
        'cost' => ['cost', 'cost_price', 'purchase_price', 'unit_cost'],
        'opening_stock' => ['opening_stock', 'stock', 'quantity', 'qty', 'qoh', 'quantity_on_hand'],
        'low_stock_threshold' => ['low_stock_threshold', 'critical_stock', 'reorder_level', 'minimum_stock'],
        'uom' => ['uom', 'unit', 'unit_of_measure', 'base_unit'],
        'alt_uom' => ['alt_uom', 'alternate_uom', 'alternate_unit', 'secondary_unit'],
        'alt_factor' => ['alt_factor', 'alternate_factor', 'conversion_factor'],
        'alt_price' => ['alt_price', 'alternate_price', 'secondary_price'],
    ];

    /**
     * Explicit mappings use canonical field names as keys and uploaded headings as values.
     *
     * @param  list<string>  $headers
     * @param  array<string, string>  $explicit
     */
    public function map(array $headers, array $explicit = []): InventoryHeaderMapping
    {
        if (array_diff(array_keys($explicit), self::FIELDS) !== []) {
            throw InventoryImportException::for('mapping_invalid');
        }

        $normalizedHeaders = array_map($this->normalize(...), $headers);
        $indexByHeader = [];
        $duplicateHeaders = false;

        foreach ($normalizedHeaders as $index => $header) {
            if ($header === '') {
                continue;
            }

            if (array_key_exists($header, $indexByHeader)) {
                $duplicateHeaders = true;
            }

            $indexByHeader[$header][] = $index;
        }

        $columns = [];
        $errors = [];
        $assignedFieldsByColumn = [];

        if ($duplicateHeaders) {
            $errors[] = new InventoryImportRowError(1, 'headers', 'duplicate_header');
        }

        foreach (self::FIELDS as $field) {
            $candidates = [];
            if (array_key_exists($field, $explicit)) {
                $requestedHeader = $this->normalize($explicit[$field]);
                if ($requestedHeader === '' || ! array_key_exists($requestedHeader, $indexByHeader)) {
                    throw InventoryImportException::for('mapping_invalid');
                }

                $candidates = $indexByHeader[$requestedHeader];
            } else {
                foreach (self::ALIASES[$field] as $alias) {
                    foreach ($indexByHeader[$alias] ?? [] as $index) {
                        $candidates[] = $index;
                    }
                }
            }

            $candidates = array_values(array_unique($candidates));
            if (count($candidates) === 1) {
                $column = $candidates[0];
                if (array_key_exists($column, $assignedFieldsByColumn)) {
                    if (array_key_exists($field, $explicit)
                        || array_key_exists($assignedFieldsByColumn[$column], $explicit)) {
                        throw InventoryImportException::for('mapping_invalid');
                    }

                    $errors[] = new InventoryImportRowError(1, $field, 'source_column_reused');
                } else {
                    $columns[$field] = $column;
                    $assignedFieldsByColumn[$column] = $field;
                }
            } elseif (count($candidates) > 1) {
                $errors[] = new InventoryImportRowError(1, $field, 'ambiguous_header');
            } elseif (in_array($field, self::REQUIRED, true)) {
                $errors[] = new InventoryImportRowError(1, $field, 'missing_header');
            }
        }

        return new InventoryHeaderMapping($columns, $errors);
    }

    private function normalize(string $header): string
    {
        return (string) Str::of($header)
            ->replaceStart("\xEF\xBB\xBF", '')
            ->trim()
            ->lower()
            ->replaceMatches('/[^a-z0-9]+/u', '_')
            ->trim('_');
    }
}
