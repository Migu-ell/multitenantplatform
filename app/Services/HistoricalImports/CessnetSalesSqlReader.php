<?php

namespace App\Services\HistoricalImports;

use RuntimeException;

/** Parses only the documented CESSNET SQLite dump literals; never executes source SQL. */
final class CessnetSalesSqlReader
{
    private const COLUMNS = [
        'categories' => ['id', 'name'],
        'products' => ['id', 'sku', 'name', 'price', 'stock', 'created_at', 'category', 'uom', 'alt_uom', 'alt_factor', 'alt_price', 'cost', 'critical_stock'],
        'sales' => ['id', 'total', 'seller', 'amount_paid', 'vat_amount', 'created_at', 'subtotal', 'discount_pct', 'discount_amount', 'subtotal_after_discount', 'vat', 'paid', 'change_amount', 'vat_enabled'],
        'sales_items' => ['id', 'sale_id', 'product_id', 'sku', 'name', 'qty', 'price', 'line_total', 'uom', 'unit_price'],
        'quotations' => ['id', 'quote_no', 'customer', 'validity', 'notes', 'discount', 'labor', 'subtotal', 'total', 'status', 'created_at', 'inclusive', 'terms', 'sale_id'],
    ];

    /** @return array{sales:list<array<string,string|null>>,sales_items:list<array<string,string|null>>,products:list<array<string,string|null>>,categories:list<array<string,string|null>>,quotations:list<array{id:?string,sale_id:?string,labor:?string}>} */
    public function read(string $path): array
    {
        $limit = (int) config('imports.history.max_file_bytes', 10_485_760);
        if (filesize($path) === false || filesize($path) > $limit) {
            throw new RuntimeException('file_too_large');
        }
        $sql = file_get_contents($path);
        if ($sql === false || str_contains($sql, "\0") || ! mb_check_encoding($sql, 'UTF-8')) {
            throw new RuntimeException('invalid_encoding');
        }
        $rows = ['sales' => [], 'sales_items' => [], 'products' => [], 'categories' => [], 'quotations' => []];
        $schemas = [];
        foreach ($this->statements($sql) as $statement) {
            $statement = trim(preg_replace('/\A(?:\s*--[^\r\n]*(?:\r\n|\r|\n|\z))+/u', '', $statement) ?? $statement);
            if ($statement === '' || preg_match('/\A(?:BEGIN TRANSACTION|COMMIT|PRAGMA\s+foreign_keys\s*=\s*OFF)\s*;\z/i', $statement)) {
                continue;
            }
            if (preg_match('/\ACREATE\s+TABLE\s+(?:IF\s+NOT\s+EXISTS\s+)?"([a-z_]+)"\s*\((.*)\)\s*;\z/is', $statement, $matches)) {
                $table = $matches[1];
                if (isset(self::COLUMNS[$table])) {
                    preg_match_all('/^\s*"([a-z_][a-z0-9_]*)"\s+/mi', $matches[2], $columns);
                    if (($columns[1] ?? []) !== self::COLUMNS[$table]) {
                        throw new RuntimeException('invalid_cessnet_schema');
                    }
                    if (isset($schemas[$table])) {
                        throw new RuntimeException('invalid_cessnet_schema');
                    }
                    $schemas[$table] = true;
                }

                continue;
            }
            if (preg_match('/\AINSERT\s+INTO\s+"([a-z_]+)"\s+VALUES\s*\((.*)\)\s*;\z/is', $statement, $matches)) {
                $table = $matches[1];
                if (! isset(self::COLUMNS[$table])) {
                    continue; // Accounts and unrelated legacy data are never decoded.
                }
                $values = $this->literals($matches[2]);
                if (count($values) !== count(self::COLUMNS[$table])) {
                    throw new RuntimeException('malformed_record');
                }
                if ($table === 'quotations') {
                    // Keep only reconciliation fields; private customer and notes never leave this reader.
                    $rows[$table][] = ['id' => $values[0], 'sale_id' => $values[13], 'labor' => $values[6]];
                } else {
                    $rows[$table][] = array_combine(self::COLUMNS[$table], $values);
                }
                if (array_sum(array_map('count', $rows)) > (int) config('imports.history.max_rows', 25_000)) {
                    throw new RuntimeException('record_limit');
                }

                continue;
            }
            if (preg_match('/\ACREATE\s+(?:UNIQUE\s+)?INDEX\s+/i', $statement)) {
                continue;
            }
            throw new RuntimeException('unsupported_sql_statement');
        }
        foreach (['categories', 'products', 'sales', 'sales_items'] as $requiredTable) {
            if (! isset($schemas[$requiredTable])) {
                throw new RuntimeException('invalid_cessnet_schema');
            }
        }
        if (($rows['quotations'] !== [] && ! isset($schemas['quotations']))
            || $rows['sales'] === [] || $rows['sales_items'] === []) {
            throw new RuntimeException('invalid_cessnet_schema');
        }

        return $rows;
    }

    /** @return \Generator<int,string> */
    private function statements(string $sql): \Generator
    {
        $start = 0;
        $quoted = false;
        $length = strlen($sql);
        $max = (int) config('imports.history.max_line_bytes', 65_536);
        for ($i = 0; $i < $length; $i++) {
            if ($sql[$i] === "'") {
                if ($quoted && ($sql[$i + 1] ?? '') === "'") {
                    $i++;

                    continue;
                }
                $quoted = ! $quoted;
            } elseif ($sql[$i] === ';' && ! $quoted) {
                if ($i - $start + 1 > $max) {
                    throw new RuntimeException('cell_limit');
                }
                yield substr($sql, $start, $i - $start + 1);
                $start = $i + 1;
            }
            if ($i - $start > $max) {
                throw new RuntimeException('cell_limit');
            }
        }
        if ($quoted || trim(substr($sql, $start)) !== '') {
            throw new RuntimeException('malformed_record');
        }
    }

    /** @return list<string|null> */
    private function literals(string $body): array
    {
        $values = [];
        $parts = [];
        $quoted = false;
        $buffer = '';
        for ($i = 0, $length = strlen($body); $i < $length; $i++) {
            $char = $body[$i];
            if ($char === "'") {
                if ($quoted && ($body[$i + 1] ?? '') === "'") {
                    $buffer .= "''";
                    $i++;

                    continue;
                }
                $quoted = ! $quoted;
            } elseif ($char === ',' && ! $quoted) {
                $parts[] = trim($buffer);
                $buffer = '';

                continue;
            }
            $buffer .= $char;
        }
        if ($quoted) {
            throw new RuntimeException('malformed_record');
        }
        $parts[] = trim($buffer);
        foreach ($parts as $part) {
            if (mb_strlen($part) > (int) config('imports.history.max_cell_characters', 4_096) + 2) {
                throw new RuntimeException('cell_limit');
            }
            if (preg_match("/\A'((?:[^']|'')*)'\z/s", $part, $match)) {
                $values[] = str_replace("''", "'", $match[1]);
            } elseif (strcasecmp($part, 'NULL') === 0) {
                $values[] = null;
            } elseif (preg_match('/\A[+-]?(?:[0-9]+(?:\.[0-9]*)?|\.[0-9]+)\z/', $part)) {
                $values[] = $part;
            } else {
                throw new RuntimeException('unsupported_sql_literal');
            }
        }

        return $values;
    }
}
