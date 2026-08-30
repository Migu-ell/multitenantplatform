<?php

declare(strict_types=1);

namespace App\Services\Imports;

use App\Exceptions\Imports\InventoryImportWorkflowException;
use App\ValueObjects\Imports\CanonicalInventoryProduct;
use App\ValueObjects\Imports\InventoryImportDataset;
use Illuminate\Support\Str;
use JsonException;

final class InventoryImportDatasetCodec
{
    private const SCHEMA = 'magjp.inventory-import.v1';

    public function encode(InventoryImportDataset $dataset): string
    {
        if (! $dataset->isValid()) {
            throw InventoryImportWorkflowException::for('validation_failed');
        }

        $products = array_map(static fn (CanonicalInventoryProduct $product): array => [
            'source_row' => $product->sourceRow,
            'sku' => $product->sku,
            'name' => $product->name,
            'price' => $product->price,
            'category' => $product->category,
            'cost' => $product->cost,
            'opening_stock' => $product->openingStock,
            'low_stock_threshold' => $product->lowStockThreshold,
            'uom' => $product->uom,
            'alt_uom' => $product->altUom,
            'alt_factor' => $product->altFactor,
            'alt_price' => $product->altPrice,
        ], $dataset->products);

        return json_encode([
            'schema' => self::SCHEMA,
            'format' => $dataset->format,
            'products' => $products,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    public function decode(string $contents): InventoryImportDataset
    {
        try {
            $payload = json_decode($contents, true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw InventoryImportWorkflowException::for('staged_invalid');
        }

        if (! is_array($payload)
            || array_keys($payload) !== ['schema', 'format', 'products']
            || $payload['schema'] !== self::SCHEMA
            || ! is_string($payload['format'])
            || ! is_array($payload['products'])
        ) {
            throw InventoryImportWorkflowException::for('staged_invalid');
        }

        $products = [];
        $categories = [];

        foreach ($payload['products'] as $row) {
            if (! is_array($row) || array_keys($row) !== [
                'source_row', 'sku', 'name', 'price', 'category', 'cost',
                'opening_stock', 'low_stock_threshold', 'uom', 'alt_uom',
                'alt_factor', 'alt_price',
            ]) {
                throw InventoryImportWorkflowException::for('staged_invalid');
            }

            $product = $this->product($row);
            $products[] = $product;
            if ($product->category !== null) {
                $categories[Str::lower($product->category)] = $product->category;
            }
        }

        return new InventoryImportDataset(
            $payload['format'],
            [],
            [],
            array_values($categories),
            $products,
            [],
            count($products),
        );
    }

    /** @param array<string, mixed> $row */
    private function product(array $row): CanonicalInventoryProduct
    {
        if (! is_int($row['source_row']) || $row['source_row'] < 1
            || ! $this->nullableText($row['sku'], 100)
            || ! $this->requiredText($row['name'], 100)
            || ! $this->nullableText($row['category'], 255)
            || ! $this->nullableText($row['uom'], 50)
            || ! $this->nullableText($row['alt_uom'], 50)
            || ! $this->decimal($row['price'], 8)
            || ! $this->decimal($row['cost'], 8)
            || ! $this->decimal($row['alt_factor'], 6)
            || ($row['alt_price'] !== null && ! $this->decimal($row['alt_price'], 8))
            || ! is_int($row['opening_stock']) || $row['opening_stock'] < 0
            || ! is_int($row['low_stock_threshold']) || $row['low_stock_threshold'] < 0
        ) {
            throw InventoryImportWorkflowException::for('staged_invalid');
        }

        return new CanonicalInventoryProduct(
            $row['source_row'],
            $row['sku'],
            $row['name'],
            $row['price'],
            $row['category'],
            $row['cost'],
            $row['opening_stock'],
            $row['low_stock_threshold'],
            $row['uom'],
            $row['alt_uom'],
            $row['alt_factor'],
            $row['alt_price'],
        );
    }

    private function requiredText(mixed $value, int $max): bool
    {
        return is_string($value) && trim($value) === $value && $value !== '' && mb_strlen($value) <= $max;
    }

    private function nullableText(mixed $value, int $max): bool
    {
        return $value === null || $this->requiredText($value, $max);
    }

    private function decimal(mixed $value, int $wholeDigits): bool
    {
        return is_string($value)
            && preg_match('/\A(?:0|[1-9][0-9]{0,'.($wholeDigits - 1).'})\.[0-9]{2}\z/', $value) === 1;
    }
}
