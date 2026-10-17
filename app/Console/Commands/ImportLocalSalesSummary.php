<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Tenant;
use App\Models\User;
use App\Support\Tenancy\MySqlTenantIdentifier;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

final class ImportLocalSalesSummary extends Command
{
    private const TENANT_ID = 'cessnet-computers-5nm5dl7ki3s4';

    private const SOURCE_SYSTEM = 'cessnet_sales_report_2026';

    private const HEADERS = [
        'Sale ID', 'Date & Time', 'Cashier / Seller', 'Subtotal', 'Discount %',
        'Discount Amount', 'Subtotal after Discount', 'VAT (12%)', 'Total',
        'Amount Paid', 'Change', 'VAT Enabled',
    ];

    protected $signature = 'local:import-sales-summary
        {path : CSV inside storage/app/private/sales-source}
        {--commit : Write reviewed historical sale summaries}
        {--sha256= : Expected source hash from the preview}';

    protected $description = 'Preview or import Cessnet sale headers without inventing lines or changing stock';

    public function handle(): int
    {
        try {
            if (! app()->environment('local')) {
                throw new RuntimeException('This importer is local-only.');
            }

            $root = realpath(base_path('storage/app/private/sales-source'));
            $path = realpath((string) $this->argument('path'));
            if ($root === false || $path === false || ! str_starts_with($path, $root.DIRECTORY_SEPARATOR)
                || is_link((string) $this->argument('path')) || ! is_file($path)
                || filesize($path) < 1 || filesize($path) > 10 * 1024 * 1024
                || (fileperms($root) & 0777) !== 0700
                || (fileperms($path) & 0777) !== 0600) {
                throw new RuntimeException('The private CSV path is invalid.');
            }

            $sourceHash = hash_file('sha256', $path);
            $rows = $this->readRows($path);
            $tenant = Tenant::query()->with('domains')->findOrFail(self::TENANT_ID);
            if (! $tenant->domains->contains('domain', self::TENANT_ID.'.localhost')) {
                throw new RuntimeException('The local Cessnet tenant domain does not match.');
            }

            tenancy()->initialize($tenant);
            if (DB::connection('tenant')->getDatabaseName() !== MySqlTenantIdentifier::databaseNameFor($tenant)) {
                throw new RuntimeException('The tenant database does not match.');
            }

            $existing = DB::connection('tenant')->table('historical_sales')
                ->where('source_system', self::SOURCE_SYSTEM)
                ->pluck('payload_sha256', 'source_sale_id');
            $newCount = 0;
            foreach ($rows as $row) {
                $prior = $existing->get($row['id']);
                if ($prior !== null && ! hash_equals((string) $prior, $row['hash'])) {
                    throw new RuntimeException('A previously imported sale has changed. No records were written.');
                }
                $newCount += $prior === null ? 1 : 0;
            }

            $summary = [
                'tenant' => self::TENANT_ID,
                'source_sha256' => $sourceHash,
                'source_rows' => count($rows),
                'new_rows' => $newCount,
                'unchanged_rows' => count($rows) - $newCount,
                'total_php' => number_format(array_sum(array_column($rows, 'cents')) / 100, 2, '.', ''),
                'mode' => $this->option('commit') ? 'commit' : 'preview',
            ];
            if (! $this->option('commit')) {
                $this->line(json_encode($summary, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));

                return self::SUCCESS;
            }
            if (! is_string($this->option('sha256'))
                || ! hash_equals($sourceHash, (string) $this->option('sha256'))
                || ! hash_equals($sourceHash, (string) hash_file('sha256', $path))) {
                throw new RuntimeException('The reviewed source hash is missing or changed.');
            }
            if ($newCount === 0) {
                $this->line(json_encode($summary, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));

                return self::SUCCESS;
            }

            $actor = User::query()->where('role', 'shop_admin')->where('is_active', true)->sole();
            DB::connection('tenant')->transaction(function () use ($rows, $existing, $newCount, $sourceHash, $actor): void {
                $batchId = (string) Str::uuid();
                $now = now();
                DB::connection('tenant')->table('historical_import_batches')->insert([
                    'id' => $batchId,
                    'actor_id' => $actor->getKey(),
                    'confirmer_id' => $actor->getKey(),
                    'kind' => 'sales_summary',
                    'format' => 'sales_summary_csv',
                    'source_system' => self::SOURCE_SYSTEM,
                    'timezone' => 'Asia/Manila',
                    'status' => 'completed',
                    'source_sha256' => $sourceHash,
                    'original_filename' => 'sales_report_January_to_Oct1_2026.csv',
                    'source_rows' => count($rows),
                    'record_count' => count($rows),
                    'created_count' => $newCount,
                    'skipped_count' => count($rows) - $newCount,
                    'confirmed_at' => $now,
                    'completed_at' => $now,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);

                foreach ($rows as $row) {
                    if ($existing->has($row['id'])) {
                        continue;
                    }
                    $saleId = DB::connection('tenant')->table('historical_sales')->insertGetId([
                        'batch_id' => $batchId,
                        'source_system' => self::SOURCE_SYSTEM,
                        'source_sale_id' => $row['id'],
                        'payload_sha256' => $row['hash'],
                        'sold_at' => $row['sold_at'],
                        'source_timestamp' => $row['source_timestamp'],
                        'currency' => 'PHP',
                        'total' => $row['total'],
                        'financials' => json_encode($row['financials'], JSON_THROW_ON_ERROR),
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);
                    DB::connection('tenant')->table('historical_import_records')->insert([
                        'batch_id' => $batchId,
                        'kind' => 'sales_summary',
                        'source_system' => self::SOURCE_SYSTEM,
                        'source_id' => $row['id'],
                        'payload_sha256' => $row['hash'],
                        'target_id' => $saleId,
                        'metadata' => json_encode(['summary_only' => true], JSON_THROW_ON_ERROR),
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);
                }
            }, 1);

            $this->line(json_encode($summary, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));

            return self::SUCCESS;
        } catch (Throwable $exception) {
            $this->components->error($exception->getMessage());

            return self::FAILURE;
        } finally {
            if (tenancy()->initialized) {
                tenancy()->end();
            }
        }
    }

    private function readRows(string $path): array
    {
        $file = fopen($path, 'rb');
        if ($file === false) {
            throw new RuntimeException('The CSV could not be opened.');
        }

        try {
            $headers = fgetcsv($file, 0, ',', '"', '');
            if (! is_array($headers)) {
                throw new RuntimeException('The CSV is empty.');
            }
            $headers[0] = preg_replace('/\A\xEF\xBB\xBF/', '', $headers[0]);
            if ($headers !== self::HEADERS) {
                throw new RuntimeException('The sales report headings do not match the reviewed format.');
            }

            $rows = [];
            while (($cells = fgetcsv($file, 0, ',', '"', '')) !== false) {
                if (count($cells) !== count(self::HEADERS) || count($rows) >= 15000) {
                    throw new RuntimeException('The sales report has an invalid row or exceeds the limit.');
                }
                $source = array_combine(self::HEADERS, $cells);
                $id = $source['Sale ID'];
                if (preg_match('/\A[1-9][0-9]{0,18}\z/D', $id) !== 1 || isset($rows[$id])) {
                    throw new RuntimeException('The sales report has a missing or duplicate sale ID.');
                }
                $timestamp = $source['Date & Time'];
                if (preg_match('/\A\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}\z/D', $timestamp) !== 1) {
                    throw new RuntimeException('A sale timestamp is invalid.');
                }
                $soldAt = CarbonImmutable::createFromFormat('!Y-m-d H:i:s', $timestamp, 'Asia/Manila');
                if ($soldAt === false || $soldAt->format('Y-m-d H:i:s') !== $timestamp) {
                    throw new RuntimeException('A sale timestamp is invalid.');
                }
                $seller = trim($source['Cashier / Seller']);
                if (preg_match('/\A[a-zA-Z0-9 ._-]{1,150}\z/D', $seller) !== 1
                    || preg_match('/\A\d+(?:\.\d{1,2})?%\z/D', $source['Discount %']) !== 1
                    || ! in_array($source['VAT Enabled'], ['Yes', 'No'], true)) {
                    throw new RuntimeException('A sale header field is invalid.');
                }
                $financials = ['cashier_name' => $seller, 'summary_only' => true];
                foreach (['Subtotal', 'Discount Amount', 'Subtotal after Discount', 'VAT (12%)', 'Total', 'Amount Paid', 'Change'] as $field) {
                    $financials[$field] = $this->money($source[$field], $field === 'Discount Amount');
                }
                $financials['discount_percent'] = $source['Discount %'];
                $financials['vat_enabled'] = $source['VAT Enabled'];
                $rows[$id] = [
                    'id' => $id,
                    'hash' => hash('sha256', json_encode($source, JSON_THROW_ON_ERROR)),
                    'source_timestamp' => $timestamp,
                    'sold_at' => $soldAt->utc()->format('Y-m-d H:i:s'),
                    'total' => $financials['Total'],
                    'cents' => (int) str_replace('.', '', $financials['Total']),
                    'financials' => $financials,
                ];
            }
            if ($rows === []) {
                throw new RuntimeException('The sales report has no rows.');
            }

            return array_values($rows);
        } finally {
            fclose($file);
        }
    }

    private function money(string $value, bool $allowNegative = false): string
    {
        if (preg_match('/\A'.($allowNegative ? '-?' : '').'(?:\d{1,3}(?:,\d{3})+|\d+)(?:\.\d{1,2})?\z/D', $value) !== 1) {
            throw new RuntimeException('A sale amount is invalid.');
        }
        $normalized = str_replace(',', '', $value);
        $parts = explode('.', $normalized, 2);

        return $parts[0].'.'.str_pad($parts[1] ?? '', 2, '0');
    }
}
