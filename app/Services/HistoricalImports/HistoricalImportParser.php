<?php

namespace App\Services\HistoricalImports;

use App\Services\Imports\Adapters\CessnetSqlInventoryImportAdapter;
use App\Services\Imports\Readers\SafeCsvInventoryReader;
use App\Services\Imports\Readers\SafeXlsxInventoryReader;
use App\ValueObjects\Imports\InventoryImportSource;
use App\ValueObjects\Imports\TabularImportData;
use Carbon\CarbonImmutable;
use DateTimeZone;
use InvalidArgumentException;
use Throwable;

final class HistoricalImportParser
{
    private const SALES_FIELDS = [
        'source_id' => 'Source sale ID', 'line_id' => 'Source line ID', 'sold_at' => 'Sold at',
        'sku' => 'SKU', 'quantity' => 'Quantity', 'unit_price' => 'Unit price',
        'line_total' => 'Line total', 'subtotal' => 'Subtotal', 'discount' => 'Discount',
        'tax' => 'Tax', 'labor' => 'Labor', 'total' => 'Total', 'paid' => 'Amount tendered',
        'change' => 'Change', 'payment_method' => 'Payment method',
        'product_name' => 'Product name', 'uom' => 'Unit', 'cashier_name' => 'Source cashier',
    ];

    private const REPAIR_FIELDS = [
        'source_id' => 'Source repair ID', 'device' => 'Device',
        'issue_description' => 'Issue description', 'technician_email' => 'Technician email',
        'status' => 'Status', 'estimated_cost' => 'Estimated cost', 'final_cost' => 'Final cost',
        'created_at' => 'Created at', 'completed_at' => 'Completed at',
        'technician_notes' => 'Technician notes', 'customer_email' => 'Customer email',
    ];

    /** @return array<string,string> */
    public function fields(string $kind): array
    {
        return match ($kind) {
            'sales' => self::SALES_FIELDS,
            'repairs' => self::REPAIR_FIELDS,
            default => throw new InvalidArgumentException('Unsupported historical import kind.'),
        };
    }

    /** @return array{headers:list<string>,worksheets:list<string>,worksheet:?string,adapter:string} */
    public function inspect(InventoryImportSource $source, string $kind): array
    {
        $this->fields($kind);
        if (in_array($source->extension, ['sql', 'txt'], true)) {
            if ($kind !== 'sales') {
                throw new InvalidArgumentException('Repair SQL import is unsupported.');
            }
            (new CessnetSalesSqlReader)->read($source->path);

            return ['headers' => [], 'worksheets' => [], 'worksheet' => null, 'adapter' => 'cessnet_sql_v1'];
        }
        $names = $source->extension === 'xlsx'
            ? (new SafeXlsxInventoryReader('imports.history'))->worksheetNames($source) : [];
        $data = $this->tabular($source);

        return [
            'headers' => $data->headers,
            'worksheets' => $names,
            'worksheet' => $source->selectedWorksheet ?? ($names[0] ?? null),
            'adapter' => $source->extension,
        ];
    }

    /** @param array<string,string> $mapping */
    public function parse(InventoryImportSource $source, string $kind, string $timezone, array $mapping = []): HistoricalImportDataset
    {
        $this->fields($kind);
        $zone = new DateTimeZone($timezone);
        if (in_array($source->extension, ['sql', 'txt'], true)) {
            if ($kind !== 'sales' || $mapping !== []) {
                throw new InvalidArgumentException('The fixed SQL adapter supports sales without mapping only.');
            }

            return $this->sqlSales($source, $zone);
        }

        if ($source->extension === 'csv') {
            $stream = (new SafeCsvInventoryReader('imports.history'))->stream($source);
            $first = $stream->current();
            $stream->next();
            $continued = (static function () use ($stream): \Generator {
                while ($stream->valid()) {
                    yield $stream->current();
                    $stream->next();
                }
            })();
            $rows = $this->mappedRowsFrom($first['headers'], $continued, $kind, $mapping);
        } else {
            $data = $this->tabular($source);
            $rows = $this->mappedRows($data, $kind, $mapping);
            unset($data);
        }
        if ($kind === 'repairs') {
            return $this->repairs($rows, $source->extension, $zone);
        }
        [$sales, $errors, $sourceRows] = $this->sales($rows);
        unset($rows);

        return $this->normalizeSales($sales, $source->extension, $zone, $errors, $sourceRows);
    }

    private function tabular(InventoryImportSource $source): TabularImportData
    {
        return match ($source->extension) {
            'csv' => (new SafeCsvInventoryReader('imports.history'))->read($source),
            'xlsx' => (new SafeXlsxInventoryReader('imports.history'))->read($source),
            default => throw new InvalidArgumentException('Unsupported historical import format.'),
        };
    }

    /** @param array<string,string> $mapping @return \Generator<int,array<string,mixed>> */
    private function mappedRows(TabularImportData $data, string $kind, array $mapping): \Generator
    {
        yield from $this->mappedRowsFrom($data->headers, $data->rows, $kind, $mapping);
    }

    /** @param list<string> $headers @param iterable<array{row:int,values:list<string|null>}> $sourceRows @param array<string,string> $mapping @return \Generator<int,array<string,mixed>> */
    private function mappedRowsFrom(array $headers, iterable $sourceRows, string $kind, array $mapping): \Generator
    {
        if (count($headers) !== count(array_unique(array_map('mb_strtolower', $headers)))) {
            throw new InvalidArgumentException('Duplicate source headers.');
        }
        $fields = $this->fields($kind);
        $columns = [];
        foreach ($fields as $field => $_label) {
            $header = array_key_exists($field, $mapping) ? $mapping[$field] : $field;
            if (! is_string($header)) {
                throw new InvalidArgumentException('Invalid column mapping.');
            }
            if ($header === '') {
                continue;
            }
            $index = array_search($header, $headers, true);
            if ($index !== false) {
                $columns[$field] = $index;
            }
        }
        foreach (array_keys($mapping) as $field) {
            if (! isset($fields[$field]) || ($mapping[$field] !== '' && ! isset($columns[$field]))) {
                throw new InvalidArgumentException('Invalid column mapping.');
            }
        }
        if (count($columns) !== count(array_unique(array_values($columns)))) {
            throw new InvalidArgumentException('One source column cannot map to multiple fields.');
        }
        $required = $kind === 'sales'
            ? ['source_id', 'sold_at', 'sku', 'quantity', 'unit_price', 'total', 'paid']
            : ['source_id', 'device', 'technician_email', 'status', 'created_at'];
        foreach ($required as $field) {
            if (! isset($columns[$field])) {
                throw new InvalidArgumentException('Missing required historical import column: '.$field);
            }
        }
        foreach ($sourceRows as $row) {
            $values = ['_row' => $row['row']];
            foreach ($columns as $field => $index) {
                $values[$field] = $row['values'][$index] ?? null;
            }
            yield $values;
        }
    }

    private function sqlSales(InventoryImportSource $source, DateTimeZone $zone): HistoricalImportDataset
    {
        $raw = (new CessnetSalesSqlReader)->read($source->path);
        $inventory = (new CessnetSqlInventoryImportAdapter('imports.history'))->parse($source);
        $productsBySourceId = [];
        $errors = [];
        foreach ($inventory->errors as $inventoryError) {
            $errors[] = $this->error($inventoryError->row, $inventoryError->field, $inventoryError->code);
        }
        $categoryIds = [];
        foreach ($raw['categories'] as $index => $category) {
            $id = $category['id'];
            if ($id === null || ! preg_match('/\A[0-9]+\z/', $id) || isset($categoryIds[$id])) {
                $errors[] = $this->error($index + 1, 'category_id', 'duplicate_or_invalid_id');
            } else {
                $categoryIds[$id] = true;
            }
        }
        foreach ($raw['products'] as $index => $product) {
            $id = $product['id'];
            if ($id === null || ! preg_match('/\A[0-9]+\z/', $id) || isset($productsBySourceId[$id])) {
                $errors[] = $this->error($index + 1, 'product_id', 'duplicate_or_invalid_id');

                continue;
            }
            $productsBySourceId[$id] = $product['sku'];
        }
        $sales = [];
        foreach ($raw['sales'] as $index => $row) {
            $id = $row['id'];
            if ($id === null || ! preg_match('/\A[0-9]+\z/', $id) || isset($sales[$id])) {
                $errors[] = $this->error($index + 1, 'source_id', 'duplicate_or_invalid_id');

                continue;
            }
            $sales[$id] = [
                '_row' => $index + 1, 'source_id' => $id,
                'sold_at' => $row['created_at'], 'subtotal' => $row['subtotal'],
                'discount' => $row['discount_amount'], 'tax' => $row['vat_amount'],
                'labor' => '0', 'total' => $row['total'], 'paid' => $row['paid'],
                'change' => $row['change_amount'], 'payment_method' => 'cash',
                'cashier_name' => $row['seller'], 'lines' => [],
            ];
        }
        $quotationIds = [];
        $linkedSales = [];
        foreach ($raw['quotations'] as $index => $quotation) {
            $id = $quotation['id'];
            if ($id === null || ! preg_match('/\A[0-9]+\z/', $id) || isset($quotationIds[$id])) {
                $errors[] = $this->error($index + 1, 'quotation_id', 'duplicate_or_invalid_id');

                continue;
            }
            $quotationIds[$id] = true;
            $saleId = $quotation['sale_id'];
            if ($saleId === null) {
                continue;
            }
            if (! preg_match('/\A[0-9]+\z/', $saleId) || ! isset($sales[$saleId])) {
                $errors[] = $this->error($index + 1, 'sale_id', 'invalid_quotation_link');

                continue;
            }
            if (isset($linkedSales[$saleId])) {
                $errors[] = $this->error($index + 1, 'sale_id', 'ambiguous_quotation_link');

                continue;
            }
            $linkedSales[$saleId] = true;
            $labor = $this->cents($quotation['labor']);
            if ($labor === null) {
                $errors[] = $this->error($index + 1, 'labor', 'invalid_amount');

                continue;
            }
            $sales[$saleId]['labor'] = $quotation['labor'];
        }
        $lineIds = [];
        foreach ($raw['sales_items'] as $index => $line) {
            $id = $line['id'];
            $saleId = $line['sale_id'];
            if ($id === null || ! preg_match('/\A[0-9]+\z/', $id) || isset($lineIds[$id])) {
                $errors[] = $this->error($index + 1, 'line_id', 'duplicate_or_invalid_id');

                continue;
            }
            $lineIds[$id] = true;
            if ($saleId === null || ! isset($sales[$saleId])) {
                $errors[] = $this->error($index + 1, 'source_id', 'missing_sale');

                continue;
            }
            $productId = $line['product_id'];
            if ($productId === null || ! isset($productsBySourceId[$productId])) {
                $errors[] = $this->error($index + 1, 'product_id', 'missing_product');
            }
            $sku = $line['sku'] ?: ($productsBySourceId[$productId ?? ''] ?? null);
            if ($productId !== null && isset($productsBySourceId[$productId]) && $sku !== $productsBySourceId[$productId]) {
                $errors[] = $this->error($index + 1, 'sku', 'product_sku_mismatch');
            }
            $sales[$saleId]['lines'][] = [
                'source_line_id' => $id, 'sku' => $sku, 'name' => $line['name'],
                'uom' => $line['uom'], 'quantity' => $line['qty'],
                'unit_price' => $line['unit_price'], 'line_total' => $line['line_total'],
            ];
        }
        $normalizedSales = array_values($sales);
        $dataset = $this->normalizeSales($normalizedSales, 'cessnet_sql_v1', $zone, $errors, count($raw['sales']) + count($raw['sales_items']));

        return new HistoricalImportDataset('sales', 'cessnet_sql_v1', $dataset->records, $inventory->products, $dataset->errors, $dataset->sourceRows);
    }

    /** @param iterable<array<string,mixed>> $rows @return array{list<array<string,mixed>>,list<array{row:int,field:string,code:string}>,int} */
    private function sales(iterable $rows): array
    {
        $grouped = [];
        $errors = [];
        $lineIds = [];
        $sourceRows = 0;
        foreach ($rows as $row) {
            $sourceRows++;
            $id = trim((string) ($row['source_id'] ?? ''));
            if ($id === '' || mb_strlen($id) > 191) {
                $errors[] = $this->error($row['_row'], 'source_id', 'required');

                continue;
            }
            $header = array_intersect_key($row, array_flip(['source_id', 'sold_at', 'subtotal', 'discount', 'tax', 'labor', 'total', 'paid', 'change', 'payment_method', 'cashier_name']));
            if (isset($grouped[$id])) {
                foreach ($header as $key => $value) {
                    if (($grouped[$id][$key] ?? null) !== $value) {
                        $errors[] = $this->error($row['_row'], $key, 'inconsistent_sale_header');
                    }
                }
            } else {
                $grouped[$id] = $header + ['_row' => $row['_row'], 'lines' => []];
                if (count($grouped) > (int) config('imports.history.max_records', 15_000)) {
                    return [[], [$this->error($row['_row'], 'source_id', 'record_limit')], $sourceRows];
                }
            }
            $lineId = trim((string) ($row['line_id'] ?? ''));
            if ($lineId !== '') {
                if (isset($lineIds[$lineId])) {
                    $errors[] = $this->error($row['_row'], 'line_id', 'duplicate_line_id');
                }
                $lineIds[$lineId] = true;
            }
            $grouped[$id]['lines'][] = [
                'source_line_id' => $lineId === '' ? null : $lineId,
                'sku' => $row['sku'] ?? null, 'name' => $row['product_name'] ?? null,
                'uom' => $row['uom'] ?? null, 'quantity' => $row['quantity'] ?? null,
                'unit_price' => $row['unit_price'] ?? null, 'line_total' => $row['line_total'] ?? null,
            ];
        }

        return [array_values($grouped), $errors, $sourceRows];
    }

    /** @param list<array<string,mixed>> $rows @param list<array{row:int,field:string,code:string}> $errors */
    private function normalizeSales(array &$rows, string $format, DateTimeZone $zone, array $errors, int $sourceRows): HistoricalImportDataset
    {
        $records = [];
        while ($rows !== []) {
            $index = array_key_first($rows);
            $row = $rows[$index];
            unset($rows[$index]);
            $sourceRow = $row['_row'];
            $soldAt = $this->date($row['sold_at'] ?? null, $zone);
            if ($soldAt === null) {
                $errors[] = $this->error($sourceRow, 'sold_at', 'invalid_date');
            }
            $lines = [];
            $lineSum = 0;
            foreach ($row['lines'] as $line) {
                $quantity = $this->quantity($line['quantity'] ?? null);
                $unitPrice = $this->cents($line['unit_price'] ?? null);
                $amount = $this->cents($line['line_total'] ?? null);
                if ($quantity === null || $unitPrice === null) {
                    $errors[] = $this->error($sourceRow, 'lines', 'invalid_line');

                    continue;
                }
                if ($line['line_total'] !== null && $amount === null) {
                    $errors[] = $this->error($sourceRow, 'line_total', 'invalid_amount');

                    continue;
                }
                $amount ??= $quantity * $unitPrice;
                if ($amount > 9_999_999_999 || $amount !== $quantity * $unitPrice) {
                    $errors[] = $this->error($sourceRow, 'line_total', 'amount_mismatch');
                }
                $sku = trim((string) ($line['sku'] ?? ''));
                if ($sku === '' || mb_strlen($sku) > 100) {
                    $errors[] = $this->error($sourceRow, 'sku', 'missing_product_key');
                }
                if (mb_strlen((string) ($line['name'] ?? '')) > 255 || mb_strlen((string) ($line['uom'] ?? '')) > 50) {
                    $errors[] = $this->error($sourceRow, 'lines', 'field_too_long');
                }
                $lineSum += $amount;
                $lines[] = [
                    'source_line_id' => $line['source_line_id'] ?? null, 'sku' => $sku,
                    'name' => $line['name'] ?? null, 'uom' => $line['uom'] ?? null,
                    'quantity' => $quantity, 'unit_price' => $this->money($unitPrice),
                    'line_total' => $this->money($amount),
                ];
            }
            $subtotal = $this->cents($row['subtotal'] ?? null) ?? $lineSum;
            $discount = $this->cents($row['discount'] ?? null) ?? 0;
            $labor = $this->cents($row['labor'] ?? null) ?? 0;
            $tax = $this->cents($row['tax'] ?? null) ?? 0;
            $total = $this->cents($row['total'] ?? null);
            $paid = $this->cents($row['paid'] ?? null);
            $change = $this->cents($row['change'] ?? null);
            foreach (['subtotal', 'discount', 'labor', 'tax', 'change'] as $optionalAmount) {
                if (($row[$optionalAmount] ?? null) !== null && $this->cents($row[$optionalAmount]) === null) {
                    $errors[] = $this->error($sourceRow, $optionalAmount, 'invalid_amount');
                }
            }
            if ($subtotal !== $lineSum || $discount < 0 || $labor < 0 || $tax < 0 || $total === null
                || $paid === null || $total !== $subtotal - $discount + $labor + $tax
                || $paid < $total || $total > 9_999_999_999 || $lineSum > 9_999_999_999
                || ($change !== null && $change !== $paid - $total)) {
                $errors[] = $this->error($sourceRow, 'total', 'amount_mismatch');
            }
            $method = trim((string) ($row['payment_method'] ?? 'cash')) ?: 'cash';
            if (! in_array($method, ['cash', 'gcash', 'card'], true) || $lines === []
                || mb_strlen((string) ($row['cashier_name'] ?? '')) > 255) {
                $errors[] = $this->error($sourceRow, 'payment_method', 'invalid_sale');
            }
            if ($soldAt !== null && $total !== null && $paid !== null) {
                $records[] = [
                    'source_id' => (string) $row['source_id'], 'sold_at' => $soldAt,
                    'subtotal' => $this->money($subtotal), 'discount' => $this->money($discount),
                    'labor' => $this->money($labor), 'tax' => $this->money($tax),
                    'total' => $this->money($total), 'paid' => $this->money($paid),
                    'change' => $this->money($change ?? ($paid - $total)),
                    'payment_method' => $method, 'cashier_name' => $row['cashier_name'] ?? null,
                    'lines' => $lines,
                ];
            }
        }
        if (count($records) > (int) config('imports.history.max_records', 15_000)) {
            $errors[] = $this->error(0, 'source_id', 'record_limit');
        }

        return new HistoricalImportDataset('sales', $format, $records, [], $errors, $sourceRows);
    }

    /** @param iterable<array<string,mixed>> $rows */
    private function repairs(iterable $rows, string $format, DateTimeZone $zone): HistoricalImportDataset
    {
        $records = [];
        $errors = [];
        $seen = [];
        $sourceRows = 0;
        foreach ($rows as $row) {
            $sourceRows++;
            $id = trim((string) ($row['source_id'] ?? ''));
            $created = $this->date($row['created_at'] ?? null, $zone);
            $completed = empty($row['completed_at']) ? null : $this->date($row['completed_at'], $zone);
            $status = trim((string) ($row['status'] ?? ''));
            $estimated = ($row['estimated_cost'] ?? null) === null ? null : $this->cents($row['estimated_cost']);
            $final = ($row['final_cost'] ?? null) === null ? null : $this->cents($row['final_cost']);
            if ($id === '' || mb_strlen($id) > 191 || isset($seen[$id]) || trim((string) ($row['device'] ?? '')) === ''
                || mb_strlen((string) ($row['device'] ?? '')) > 255
                || ! filter_var($row['technician_email'] ?? null, FILTER_VALIDATE_EMAIL)
                || mb_strlen((string) ($row['technician_email'] ?? '')) > 255
                || (($row['customer_email'] ?? null) !== null && ! filter_var($row['customer_email'], FILTER_VALIDATE_EMAIL))
                || mb_strlen((string) ($row['customer_email'] ?? '')) > 255
                || ! in_array($status, ['pending', 'in_progress', 'completed', 'released'], true)
                || $created === null || (! empty($row['completed_at']) && $completed === null)
                || ($estimated !== null && $estimated < 0) || ($final !== null && $final < 0)
                || (! empty($row['estimated_cost']) && $estimated === null)
                || (! empty($row['final_cost']) && $final === null)
                || ($completed !== null && $created !== null && $completed < $created)) {
                $errors[] = $this->error($row['_row'], 'repair', 'invalid_repair');

                continue;
            }
            $seen[$id] = true;
            $records[] = [
                'source_id' => $id, 'device' => $row['device'],
                'issue_description' => $row['issue_description'] ?? null,
                'technician_email' => $row['technician_email'], 'status' => $status,
                'estimated_cost' => $estimated === null ? null : $this->money($estimated),
                'final_cost' => $final === null ? null : $this->money($final),
                'created_at' => $created, 'completed_at' => $completed,
                'technician_notes' => $row['technician_notes'] ?? null,
                'customer_email' => $row['customer_email'] ?? null,
            ];
        }

        return new HistoricalImportDataset('repairs', $format, $records, [], $errors, $sourceRows);
    }

    private function date(?string $value, DateTimeZone $zone): ?string
    {
        if ($value === null || ! preg_match('/\A\d{4}-\d\d-\d\d[ T]\d\d:\d\d:\d\d(?:\.\d{1,3})?\z/', $value)) {
            return null;
        }
        try {
            $parsed = CarbonImmutable::parse($value, $zone);
            $normalized = str_replace('T', ' ', $value);
            $expected = substr($normalized, 0, 19);
            if (strlen($normalized) > 19) {
                $expected .= '.'.str_pad(substr($normalized, 20), 3, '0');
            }
            if ($parsed->format(strlen($normalized) > 19 ? 'Y-m-d H:i:s.v' : 'Y-m-d H:i:s') !== $expected) {
                return null;
            }

            return $parsed->utc()->format('Y-m-d H:i:s.v');
        } catch (Throwable) {
            return null;
        }
    }

    private function cents(?string $value): ?int
    {
        if ($value === null || ! preg_match('/\A(?:0|[1-9]\d{0,7})(?:\.(\d{1,2}))?\z/', $value, $matches)) {
            return null;
        }

        return (int) explode('.', $value)[0] * 100 + (int) str_pad($matches[1] ?? '', 2, '0');
    }

    private function quantity(?string $value): ?int
    {
        return $value !== null && preg_match('/\A[1-9]\d{0,8}\z/', $value) ? (int) $value : null;
    }

    private function money(int $cents): string
    {
        return sprintf('%d.%02d', intdiv($cents, 100), abs($cents % 100));
    }

    /** @return array{row:int,field:string,code:string} */
    private function error(int $row, string $field, string $code): array
    {
        return compact('row', 'field', 'code');
    }
}
