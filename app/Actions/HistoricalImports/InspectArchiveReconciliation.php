<?php

declare(strict_types=1);

namespace App\Actions\HistoricalImports;

use Illuminate\Database\Connection;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

final class InspectArchiveReconciliation
{
    public function execute(Connection $connection): array
    {
        $schema = Schema::connection($connection->getName());
        $hasHeaders = $schema->hasTable('historical_sales');
        $hasLines = $schema->hasTable('historical_sale_items');
        if ($hasHeaders !== $hasLines) {
            throw new RuntimeException('Archive inspection refuses a partial historical archive schema.');
        }
        foreach (['historical_import_batches',
            'historical_import_records', 'sales', 'sale_items', 'products'] as $table) {
            if (! $schema->hasTable($table)) {
                throw new RuntimeException('Archive inspection requires retained archive and native tables.');
            }
        }

        $headers = $hasHeaders ? $connection->table('historical_sales')->count() : 0;
        $lines = $hasLines ? $connection->table('historical_sale_items')->count() : 0;
        $batches = $connection->table('historical_import_batches')->count();
        $records = $connection->table('historical_import_records')->count();
        $result = [
            'archive_storage' => $hasHeaders ? 'present' : 'absent',
            'counts' => compact('headers', 'lines', 'batches', 'records'),
            'integrity' => $hasHeaders ? [
                'headers_without_batch' => $connection->table('historical_sales as h')
                    ->leftJoin('historical_import_batches as b', 'b.id', '=', 'h.batch_id')
                    ->whereNull('b.id')->count(),
                'lines_without_header' => $connection->table('historical_sale_items as l')
                    ->leftJoin('historical_sales as h', 'h.id', '=', 'l.historical_sale_id')
                    ->whereNull('h.id')->count(),
                'lines_without_product' => $connection->table('historical_sale_items as l')
                    ->leftJoin('products as p', 'p.id', '=', 'l.product_id')
                    ->whereNotNull('l.product_id')->whereNull('p.id')->count(),
                'headers_without_lines' => $connection->table('historical_sales as h')
                    ->leftJoin('historical_sale_items as l', 'l.historical_sale_id', '=', 'h.id')
                    ->whereNull('l.id')->count(),
            ] : array_fill_keys(['headers_without_batch', 'lines_without_header', 'lines_without_product', 'headers_without_lines'], 0),
            'header_blockers' => [
                'missing_required' => 0, 'non_php_currency' => 0,
                'missing_total' => 0, 'non_native_total_precision_or_range' => 0,
                'line_sum_mismatch' => 0,
            ],
            'line_blockers' => [
                'missing_required' => 0, 'missing_product_link' => 0,
                'mapping_status_not_matched' => 0, 'missing_source_product_identity' => 0,
                'missing_unit' => 0, 'nonpositive_quantity' => 0,
                'fractional_or_out_of_range_quantity' => 0,
                'missing_money' => 0, 'non_native_money_precision_or_range' => 0,
            ],
            'provenance_candidates' => [
                'source_identity_linked_to_native_sale' => 0,
                'source_identity_without_sales_record' => 0,
                'source_identity_with_non_sales_record' => 0,
                'source_identity_with_missing_native_sale' => 0,
                'multiple_archive_sources_to_one_native_sale' => 0,
            ],
            'unverified_gates' => [
                'source_completeness', 'financial_and_payment_semantics', 'warranty_and_customer_semantics',
                'lossless_provenance_and_recovery', 'forecast_coverage_and_duplicate_prevention',
            ],
            'retirement_eligible' => false,
        ];

        if (! $hasHeaders) {
            return $result;
        }

        $sumByHeader = $connection->table('historical_sale_items')
            ->select('historical_sale_id')
            ->selectRaw('COUNT(*) AS line_count, SUM(line_total) AS line_sum, SUM(CASE WHEN line_total IS NULL THEN 1 ELSE 0 END) AS missing_totals')
            ->groupBy('historical_sale_id');
        $archive = $connection->table('historical_sales as h')
            ->leftJoinSub($sumByHeader, 'totals', 'totals.historical_sale_id', '=', 'h.id')
            ->leftJoin('historical_import_records as r', function ($join): void {
                $join->on('r.source_system', '=', 'h.source_system')
                    ->on('r.source_id', '=', 'h.source_sale_id')
                    ->where('r.kind', '=', 'sales');
            })
            ->leftJoin('sales as s', 's.id', '=', 'r.target_id')
            ->select('h.id', 'h.source_system', 'h.source_sale_id', 'h.payload_sha256',
                'h.sold_at', 'h.source_timestamp', 'h.currency', 'h.total',
                'totals.line_count', 'totals.line_sum', 'totals.missing_totals',
                'r.id as record_id', 'r.target_id', 's.id as native_id');

        foreach ($archive->orderBy('h.id')->cursor() as $row) {
            if (blank($row->source_system) || blank($row->source_sale_id)
                || ! $this->digest($row->payload_sha256) || blank($row->source_timestamp)
                || $row->sold_at === null || blank($row->currency)) {
                $result['header_blockers']['missing_required']++;
            }
            if (strtoupper((string) $row->currency) !== 'PHP') {
                $result['header_blockers']['non_php_currency']++;
            }
            if ($row->total === null) {
                $result['header_blockers']['missing_total']++;
            } elseif (! $this->nativeMoney((string) $row->total)) {
                $result['header_blockers']['non_native_total_precision_or_range']++;
            }
            if ($row->total !== null && $row->line_count !== null
                && (int) $row->missing_totals === 0
                && $this->fourDecimals((string) $row->total) !== $this->fourDecimals((string) $row->line_sum)) {
                $result['header_blockers']['line_sum_mismatch']++;
            }
            if ($row->record_id === null) {
                $result['provenance_candidates']['source_identity_without_sales_record']++;
            } elseif ($row->native_id === null) {
                $result['provenance_candidates']['source_identity_with_missing_native_sale']++;
            } else {
                $result['provenance_candidates']['source_identity_linked_to_native_sale']++;
            }
        }

        $result['provenance_candidates']['source_identity_with_non_sales_record'] = $connection
            ->table('historical_sales as h')->whereExists(function ($query): void {
                $query->selectRaw('1')->from('historical_import_records as r')
                    ->whereColumn('r.source_system', 'h.source_system')
                    ->whereColumn('r.source_id', 'h.source_sale_id')
                    ->where('r.kind', '<>', 'sales');
            })->count();

        $targetCounts = $connection->table('historical_sales as h')
            ->join('historical_import_records as r', function ($join): void {
                $join->on('r.source_system', '=', 'h.source_system')
                    ->on('r.source_id', '=', 'h.source_sale_id')
                    ->where('r.kind', '=', 'sales');
            })
            ->select('r.target_id')->selectRaw('COUNT(*) AS source_count')
            ->groupBy('r.target_id')->havingRaw('COUNT(*) > 1');
        $result['provenance_candidates']['multiple_archive_sources_to_one_native_sale'] = (int) $connection
            ->query()->fromSub($targetCounts, 'reused')->sum('source_count');

        foreach ($connection->table('historical_sale_items')
            ->select('source_system', 'source_line_id', 'name', 'source_product_id', 'product_id',
                'mapping_status', 'quantity', 'uom', 'unit_price', 'line_total')
            ->orderBy('id')->cursor() as $line) {
            if (blank($line->source_system) || blank($line->source_line_id) || blank($line->name)) {
                $result['line_blockers']['missing_required']++;
            }
            if ($line->product_id === null) {
                $result['line_blockers']['missing_product_link']++;
            }
            if (blank($line->source_product_id)) {
                $result['line_blockers']['missing_source_product_identity']++;
            }
            if ($line->mapping_status !== 'matched') {
                $result['line_blockers']['mapping_status_not_matched']++;
            }
            if (blank($line->uom)) {
                $result['line_blockers']['missing_unit']++;
            }
            if (! is_numeric($line->quantity) || (float) $line->quantity <= 0) {
                $result['line_blockers']['nonpositive_quantity']++;
            } elseif (! $this->nativeQuantity((string) $line->quantity)) {
                $result['line_blockers']['fractional_or_out_of_range_quantity']++;
            }
            if ($line->unit_price === null || $line->line_total === null) {
                $result['line_blockers']['missing_money']++;
            } elseif (! $this->nativeMoney((string) $line->unit_price)
                || ! $this->nativeMoney((string) $line->line_total)) {
                $result['line_blockers']['non_native_money_precision_or_range']++;
            }
        }

        return $result;
    }

    private function digest(?string $value): bool
    {
        return is_string($value) && preg_match('/\A[a-f0-9]{64}\z/D', $value) === 1;
    }

    private function nativeMoney(string $value): bool
    {
        if (preg_match('/\A-?(\d{1,8})(?:\.(\d{1,4}))?\z/D', $value, $match) !== 1) {
            return false;
        }

        return strlen($match[2] ?? '') <= 2 || substr($match[2], 2) === '00';
    }

    private function nativeQuantity(string $value): bool
    {
        if (preg_match('/\A(\d+)(?:\.(\d{1,4}))?\z/D', $value, $match) !== 1
            || (isset($match[2]) && trim($match[2], '0') !== '')) {
            return false;
        }

        return (int) $match[1] > 0 && (int) $match[1] <= 2147483647;
    }

    private function fourDecimals(string $value): string
    {
        [$whole, $fraction] = array_pad(explode('.', $value, 2), 2, '');

        return ltrim($whole, '0').'.'.str_pad($fraction, 4, '0');
    }
}
