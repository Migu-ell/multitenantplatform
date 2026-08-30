<?php

namespace App\Services\Imports;

use App\ValueObjects\Imports\CanonicalInventoryProduct;
use App\ValueObjects\Imports\InventoryImportDataset;
use App\ValueObjects\Imports\InventoryImportRowError;
use App\ValueObjects\Imports\TabularImportData;
use Illuminate\Support\Str;

final class CanonicalInventoryDatasetFactory
{
    public function __construct(private readonly InventoryHeaderAliasMapper $headerMapper) {}

    /** @param array<string, string> $explicitMapping */
    public function fromTabular(
        string $format,
        TabularImportData $data,
        array $explicitMapping = [],
    ): InventoryImportDataset {
        $mapping = $this->headerMapper->map($data->headers, $explicitMapping);
        $errors = $mapping->errors;
        $products = [];

        if ($mapping->errors === []) {
            foreach ($data->rows as $sourceRow) {
                $rowErrors = [];
                $product = $this->product($sourceRow['row'], $sourceRow['values'], $mapping->columns, $rowErrors);
                array_push($errors, ...$rowErrors);

                if ($product !== null) {
                    $products[] = $product;
                }
            }
        }

        $errors = [...$errors, ...$this->duplicateSkuErrors($products)];
        $categories = [];
        foreach ($products as $product) {
            if ($product->category !== null) {
                $categories[Str::lower($product->category)] = $product->category;
            }
        }

        return new InventoryImportDataset(
            $format,
            $data->headers,
            $mapping->columns,
            array_values($categories),
            $products,
            $errors,
            count($data->rows),
        );
    }

    /**
     * @param  list<string|null>  $values
     * @param  array<string, int>  $mapping
     * @param  list<InventoryImportRowError>  $errors
     */
    private function product(int $row, array $values, array $mapping, array &$errors): ?CanonicalInventoryProduct
    {
        $sku = $this->requiredText($this->cell($values, $mapping, 'sku'), $row, 'sku', $errors, 100);
        $name = $this->requiredText($this->cell($values, $mapping, 'name'), $row, 'name', $errors, 100);
        $price = $this->decimal($this->cell($values, $mapping, 'price'), $row, 'price', $errors, null, 8);
        $category = $this->optionalText($this->cell($values, $mapping, 'category'), $row, 'category', $errors, 255);
        $cost = $this->decimal($this->cell($values, $mapping, 'cost'), $row, 'cost', $errors, '0.00', 8);
        $openingStock = $this->integer($this->cell($values, $mapping, 'opening_stock'), $row, 'opening_stock', $errors, 0);
        $lowStockThreshold = $this->integer($this->cell($values, $mapping, 'low_stock_threshold'), $row, 'low_stock_threshold', $errors, 10);
        $uom = $this->optionalText($this->cell($values, $mapping, 'uom'), $row, 'uom', $errors, 50);
        $altUom = $this->optionalText($this->cell($values, $mapping, 'alt_uom'), $row, 'alt_uom', $errors, 50);
        $altFactor = $this->decimal($this->cell($values, $mapping, 'alt_factor'), $row, 'alt_factor', $errors, '1.00', 6);
        $altPrice = $this->decimal($this->cell($values, $mapping, 'alt_price'), $row, 'alt_price', $errors, null, 8, true);

        if ($errors !== []) {
            return null;
        }

        return new CanonicalInventoryProduct(
            $row,
            $sku,
            $name,
            $price,
            $category,
            $cost,
            $openingStock,
            $lowStockThreshold,
            $uom,
            $altUom,
            $altFactor,
            $altPrice,
        );
    }

    /** @param list<string|null> $values @param array<string, int> $mapping */
    private function cell(array $values, array $mapping, string $field): ?string
    {
        if (! array_key_exists($field, $mapping)) {
            return null;
        }

        return $values[$mapping[$field]] ?? null;
    }

    /** @param list<InventoryImportRowError> $errors */
    private function requiredText(
        ?string $value,
        int $row,
        string $field,
        array &$errors,
        int $maximumCharacters,
    ): ?string {
        $value = $value === null ? null : trim($value);
        if ($value === null || $value === '') {
            $errors[] = new InventoryImportRowError($row, $field, 'required');

            return null;
        }

        if (mb_strlen($value) > $maximumCharacters) {
            $errors[] = new InventoryImportRowError($row, $field, 'too_long');

            return null;
        }

        return $value;
    }

    /** @param list<InventoryImportRowError> $errors */
    private function optionalText(
        ?string $value,
        int $row,
        string $field,
        array &$errors,
        int $maximumCharacters,
    ): ?string {
        if ($value === null || trim($value) === '') {
            return null;
        }

        return $this->requiredText($value, $row, $field, $errors, $maximumCharacters);
    }

    /** @param list<InventoryImportRowError> $errors */
    private function decimal(
        ?string $value,
        int $row,
        string $field,
        array &$errors,
        ?string $default,
        int $wholeDigits,
        bool $nullable = false,
    ): ?string {
        $value = $value === null ? '' : trim($value);
        if ($value === '') {
            if ($nullable) {
                return null;
            }

            if ($default !== null) {
                return $default;
            }

            $errors[] = new InventoryImportRowError($row, $field, 'required');

            return null;
        }

        if (preg_match('/\A(0|[1-9][0-9]*)(?:\.([0-9]{1,2}))?\z/', $value, $match) !== 1
            || mb_strlen($match[1] ?? '') > $wholeDigits) {
            $errors[] = new InventoryImportRowError($row, $field, 'invalid_decimal');

            return null;
        }

        return $match[1].'.'.str_pad($match[2] ?? '', 2, '0');
    }

    /** @param list<InventoryImportRowError> $errors */
    private function integer(?string $value, int $row, string $field, array &$errors, int $default): ?int
    {
        $value = $value === null ? '' : trim($value);
        if ($value === '') {
            return $default;
        }

        if (preg_match('/\A[0-9]+\z/', $value) !== 1
            || mb_strlen($value) > 10
            || (int) $value > 2_147_483_647) {
            $errors[] = new InventoryImportRowError($row, $field, 'invalid_integer');

            return null;
        }

        return (int) $value;
    }

    /**
     * @param  list<CanonicalInventoryProduct>  $products
     * @return list<InventoryImportRowError>
     */
    private function duplicateSkuErrors(array $products): array
    {
        $rowsBySku = [];
        foreach ($products as $product) {
            if ($product->sku === null) {
                continue;
            }

            $rowsBySku[Str::lower($product->sku)][] = $product->sourceRow;
        }

        $errors = [];
        foreach ($rowsBySku as $rows) {
            if (count($rows) < 2) {
                continue;
            }

            foreach ($rows as $row) {
                $errors[] = new InventoryImportRowError($row, 'sku', 'duplicate_sku');
            }
        }

        return $errors;
    }
}
