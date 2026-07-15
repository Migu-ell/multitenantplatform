<?php

namespace App\Actions\Imports;

use App\Models\Category;
use App\Models\Product;
use App\Models\StockLog;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ImportProductsAction
{
    public const FORMAT = 'CessNet legacy SQLite export v1';

    private const MAX_RECORDS = 5_000;

    private const SCHEMAS = [
        'categories' => ['id', 'name'],
        'products' => [
            'id', 'sku', 'name', 'price', 'stock', 'created_at', 'category',
            'uom', 'alt_uom', 'alt_factor', 'alt_price', 'cost', 'critical_stock',
        ],
    ];

    public function execute(string $sql, User $actor): array
    {
        foreach (self::SCHEMAS as $table => $columns) {
            $this->assertSchema($sql, $table, $columns);
        }

        $categories = $this->categories($sql);
        $products = $this->products($sql);

        if ($categories === [] && $products === []) {
            $this->invalid('The file contains no supported category or product records.');
        }

        if (count($categories) + count($products) > self::MAX_RECORDS) {
            $this->invalid('The import may contain at most '.self::MAX_RECORDS.' category and product records.');
        }

        DB::connection('tenant')->transaction(function () use ($categories, $products, $actor): void {
            foreach ($categories as $name) {
                Category::firstOrCreate(['name' => $name]);
            }

            foreach ($products as $row) {
                $category = $row['category_name'] === null
                    ? null
                    : Category::firstOrCreate(['name' => $row['category_name']]);

                $product = Product::create([
                    'category_id' => $category?->id,
                    'sku' => $row['sku'],
                    'name' => $row['name'],
                    'price' => $row['price'],
                    'cost' => $row['cost'],
                    'stock' => $row['stock'],
                    'low_stock_threshold' => $row['low_stock_threshold'],
                    'uom' => $row['uom'],
                    'alt_uom' => $row['alt_uom'],
                    'alt_factor' => $row['alt_factor'],
                    'alt_price' => $row['alt_price'],
                    'is_active' => true,
                ]);

                if ($product->stock > 0) {
                    StockLog::create([
                        'product_id' => $product->id,
                        'action_by' => $actor->id,
                        'old_stock' => 0,
                        'new_stock' => $product->stock,
                        'qty_changed' => $product->stock,
                        'action_type' => 'import',
                        'note' => 'Imported from '.self::FORMAT,
                    ]);
                }
            }
        });

        return ['categories' => count($categories), 'products' => count($products)];
    }

    private function assertSchema(string $sql, string $table, array $expected): void
    {
        $pattern = '~CREATE\s+TABLE\s+(?:IF\s+NOT\s+EXISTS\s+)?"'.preg_quote($table, '~').'"\s*\((.*?)\)\s*;~is';
        if (preg_match($pattern, $sql, $match) !== 1) {
            $this->invalid('Unsupported file format. Expected '.self::FORMAT.'.');
        }

        preg_match_all('/^\s*"([a-z_][a-z0-9_]*)"\s+/mi', $match[1], $columns);
        if (($columns[1] ?? []) !== $expected) {
            $this->invalid("Unsupported {$table} schema. Expected ".self::FORMAT.'.');
        }
    }

    private function categories(string $sql): array
    {
        return collect($this->rows($sql, 'categories'))->map(function (array $row): string {
            if (count($row) !== 2) {
                $this->invalid('A category record has an unexpected number of fields.');
            }

            $this->integer($row[0], 'category id');

            return $this->text($row[1], 'category name', false, 255);
        })->unique()->values()->all();
    }

    private function products(string $sql): array
    {
        return collect($this->rows($sql, 'products'))->map(function (array $row): array {
            if (count($row) !== 13) {
                $this->invalid('A product record has an unexpected number of fields.');
            }

            $this->integer($row[0], 'product id');

            return [
                'sku' => $this->text($row[1], 'product SKU', true, 255),
                'name' => $this->text($row[2], 'product name', false, 255),
                'price' => $this->decimal($row[3], 'price', 8),
                // Legacy v1 column 5 is stock; cost is column 12.
                'stock' => $this->integer($row[4], 'stock', 2_147_483_647),
                'category_name' => $this->text($row[6], 'category', true, 255),
                'uom' => $this->text($row[7], 'unit of measure', true, 255),
                'alt_uom' => $this->text($row[8], 'alternate unit', true, 255),
                'alt_factor' => $row[9]['value'] === null ? '1.00' : $this->decimal($row[9], 'alternate factor', 6),
                'alt_price' => $row[10]['value'] === null ? null : $this->decimal($row[10], 'alternate price', 8),
                'cost' => $this->decimal($row[11], 'cost', 8),
                'low_stock_threshold' => $this->wholeDecimal($row[12], 'critical stock', 2_147_483_647),
            ];
        })->values()->all();
    }

    private function rows(string $sql, string $table): array
    {
        $prefix = 'INSERT\s+INTO\s+"'.preg_quote($table, '~').'"\s+VALUES\s*';
        preg_match_all('~'.$prefix.'(\((?:[^\']|\'(?:\'\'|[^\'])*\')*?\))\s*;~is', $sql, $matches);
        $matched = count($matches[1] ?? []);
        $declared = preg_match_all('~'.$prefix.'~i', $sql);

        if ($matched !== $declared) {
            $this->invalid("A {$table} INSERT statement is malformed or unsupported.");
        }

        return array_map(fn (string $tuple): array => $this->tuple($tuple), $matches[1] ?? []);
    }

    private function tuple(string $tuple): array
    {
        $tokens = [];
        $buffer = '';
        $quoted = false;
        $inQuote = false;
        $length = strlen($tuple);

        for ($index = 1; $index < $length - 1; $index++) {
            $character = $tuple[$index];
            if ($character === "'") {
                if ($inQuote && ($tuple[$index + 1] ?? null) === "'") {
                    $buffer .= "'";
                    $index++;
                } else {
                    $inQuote = ! $inQuote;
                    $quoted = true;
                }
            } elseif ($character === ',' && ! $inQuote) {
                $tokens[] = $this->token($buffer, $quoted);
                $buffer = '';
                $quoted = false;
            } else {
                $buffer .= $character;
            }
        }

        if ($inQuote) {
            $this->invalid('An imported SQL string is not terminated.');
        }

        $tokens[] = $this->token($buffer, $quoted);

        return $tokens;
    }

    private function token(string $value, bool $quoted): array
    {
        $value = trim($value);

        return [
            'value' => ! $quoted && strcasecmp($value, 'NULL') === 0 ? null : $value,
            'quoted' => $quoted,
        ];
    }

    private function text(array $token, string $field, bool $nullable, int $max): ?string
    {
        if ($token['value'] === null) {
            if ($nullable) {
                return null;
            }

            $this->invalid("The {$field} is required.");
        }

        if (! $token['quoted']) {
            $this->invalid("The {$field} must be a quoted text value.");
        }

        $value = trim($token['value']);
        if ($value === '' && $nullable) {
            return null;
        }

        if ($value === '' || mb_strlen($value) > $max) {
            $this->invalid("The {$field} is empty or too long.");
        }

        return $value;
    }

    private function integer(array $token, string $field, int $max = PHP_INT_MAX): int
    {
        if ($token['quoted'] || $token['value'] === null || preg_match('/\A[0-9]+\z/', $token['value']) !== 1) {
            $this->invalid("The {$field} must be a non-negative integer.");
        }

        if (strlen($token['value']) > strlen((string) $max) || (int) $token['value'] > $max) {
            $this->invalid("The {$field} exceeds the supported limit.");
        }

        return (int) $token['value'];
    }

    private function decimal(array $token, string $field, int $wholeDigits): string
    {
        if ($token['quoted'] || $token['value'] === null || preg_match('/\A(0|[1-9][0-9]*)(?:\.([0-9]{1,2}))?\z/', $token['value'], $match) !== 1) {
            $this->invalid("The {$field} must be a non-negative decimal with at most two decimal places.");
        }

        if (strlen($match[1]) > $wholeDigits) {
            $this->invalid("The {$field} exceeds the supported limit.");
        }

        return $match[1].'.'.str_pad($match[2] ?? '', 2, '0');
    }

    private function wholeDecimal(array $token, string $field, int $max): int
    {
        $value = $this->decimal($token, $field, 10);
        [$whole, $fraction] = explode('.', $value);
        if ($fraction !== '00' || (int) $whole > $max) {
            $this->invalid("The {$field} must be a whole number within the supported limit.");
        }

        return (int) $whole;
    }

    private function invalid(string $message): never
    {
        throw ValidationException::withMessages(['sql_file' => $message]);
    }
}
