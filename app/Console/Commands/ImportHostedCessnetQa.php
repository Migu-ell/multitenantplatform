<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Actions\Sandbox\ImportCessnetSandboxSnapshot;
use App\Actions\Tenancy\AssessTenantRuntimeReadiness;
use App\Models\Tenant;
use App\Models\User;
use App\Support\Tenancy\MySqlTenantIdentifier;
use App\Tenancy\TenantDatabaseOwnershipMarker;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Throwable;

/** One exact, newly provisioned hosted QA tenant; the local playground command stays local-only. */
final class ImportHostedCessnetQa extends Command
{
    private const SOURCE_HASH = '277758cf3f9b663c5f455d90eb829a6bf5c46ad8c7493dff85d7896d2fcf7b12';

    private const BUSINESS_TABLES = [
        'categories', 'products', 'sales', 'sale_items', 'stock_logs', 'customers',
        'quotations', 'quotation_items', 'repair_jobs', 'rma_claims',
        'inventory_import_batches',
        'historical_import_batches', 'historical_import_records',
    ];

    protected $signature = 'hosted-qa:import-cessnet
        {tenant : Exact configured hosted QA tenant ID}
        {--commit : Insert into the empty QA tenant}
        {--backup-receipt= : Absolute path to a fresh private verified target backup receipt}';

    protected $description = 'Preview or import the pinned business-only CESSNET snapshot into one hosted QA tenant';

    public function handle(AssessTenantRuntimeReadiness $readiness, ImportCessnetSandboxSnapshot $importer): int
    {
        try {
            $tenantId = (string) config('hosted_qa.tenant_id');
            $domain = (string) config('hosted_qa.domain');
            $expectedSha = (string) config('hosted_qa.snapshot_sha256');
            if (config('hosted_qa.enabled') !== true || config('app.env') !== 'production'
                || config('app.central_domain') !== 'multitenantplatform.app'
                || $tenantId === '' || $tenantId !== (string) $this->argument('tenant')
                || preg_match('/\A[a-z0-9][a-z0-9-]*\z/D', $tenantId) !== 1
                || preg_match('/\A[a-z0-9][a-z0-9.-]*\.[a-z]{2,}\z/D', $domain) !== 1
                || str_ends_with($domain, '.localhost')
                || hash_equals((string) config('app.central_domain'), $domain)
                || preg_match('/\A[a-f0-9]{64}\z/D', $expectedSha) !== 1) {
                throw new RuntimeException('qa_scope_invalid');
            }
            $tenant = Tenant::query()->with('domains')->findOrFail($tenantId);
            if ($tenant->domains->pluck('domain')->all() !== [$domain] || ! $readiness->assess($tenant)) {
                throw new RuntimeException('qa_target_not_ready');
            }
            $database = MySqlTenantIdentifier::databaseNameFor($tenant);
            $sourcePath = base_path('storage/app/private/hosted-qa-source/cessnet-business-snapshot.json');
            $source = $this->privateFile($sourcePath, 'hosted-qa-source', 32 * 1024 * 1024);
            if (! hash_equals($expectedSha, (string) hash_file('sha256', $source))) {
                throw new RuntimeException('qa_snapshot_mismatch');
            }
            $snapshot = json_decode((string) file_get_contents($source), true, 64, JSON_THROW_ON_ERROR);
            if (! is_array($snapshot) || ! $this->allowlistedSnapshot($snapshot)
                || ($snapshot['format_version'] ?? null) !== 1
                || ! is_string($snapshot['source_sha256'] ?? null)
                || ! hash_equals(self::SOURCE_HASH, $snapshot['source_sha256'])) {
                throw new RuntimeException('qa_snapshot_invalid');
            }
            tenancy()->initialize($tenant);
            if (DB::connection('tenant')->getDatabaseName() !== $database
                || DB::connection('tenant')->getConfig('driver') !== 'mysql'
                || DB::connection('tenant')->getConfig('username') !== $tenant->runtimeDatabaseCredential->runtime_username) {
                throw new RuntimeException('qa_connection_mismatch');
            }
            // The runtime account can read its own marker without the provisioning credentials.
            $marker = DB::connection('tenant')->table(TenantDatabaseOwnershipMarker::TABLE)
                ->where('singleton_id', 1)->first(['tenant_id', 'database_name', 'owner_type', 'owner_token']);
            if ($marker === null || $marker->tenant_id !== $tenantId || $marker->database_name !== $database
                || $marker->owner_type !== 'provisioning'
                || $marker->owner_token !== (string) $tenant->current_provisioning_attempt_id) {
                throw new RuntimeException('qa_ownership_mismatch');
            }
            $actor = User::query()->where('role', 'shop_admin')->where('is_active', true)->sole();
            $beforeUsers = $this->userFingerprint();
            $beforeCounts = $this->businessCounts();
            $summary = [
                'tenant_id' => $tenantId,
                'database_name' => $database,
                'snapshot_sha256' => $expectedSha,
                'products' => count($snapshot['products']),
                'sales' => count($snapshot['sales']),
                'lines' => array_sum(array_map(static fn (array $sale): int => count($sale['lines']), $snapshot['sales'])),
                'target_before_counts' => $beforeCounts,
                'mode' => $this->option('commit') ? 'commit' : 'preview',
            ];
            if (! $this->option('commit')) {
                $this->line(json_encode($summary, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT));

                return self::SUCCESS;
            }
            $this->assertEmpty($beforeCounts);
            $this->verifyBackupReceipt((string) $this->option('backup-receipt'), $tenantId, $database, $expectedSha);
            if (! hash_equals($expectedSha, (string) hash_file('sha256', $source))) {
                throw new RuntimeException('qa_snapshot_changed');
            }
            $result = $importer->execute($snapshot, $actor, $tenantId);
            $afterCounts = $this->businessCounts();
            $salesTotal = (string) DB::connection('tenant')->table('sales')->sum('total_amount');
            $sourceCents = array_sum(array_map(fn (array $sale): int => $this->cents($sale['total']), $snapshot['sales']));
            $stock = DB::connection('tenant')->table('products')->get(['sku', 'stock'])->keyBy('sku');
            $stockMatches = count($stock) === count($snapshot['products']);
            foreach ($snapshot['products'] as $product) {
                if (! isset($stock[$product['sku']]) || (int) $stock[$product['sku']]->stock !== (int) $product['stock']) {
                    $stockMatches = false;
                    break;
                }
            }
            $expectedDates = array_map(
                static fn (array $sale): string => CarbonImmutable::createFromFormat('!Y-m-d H:i:s', $sale['sold_at'], 'Asia/Manila')
                    ->utc()->format('Y-m-d H:i:s'),
                $snapshot['sales'],
            );
            $actualDates = DB::connection('tenant')->table('sales')->orderBy('id')->pluck('occurred_at')
                ->map(static fn (string $date): string => substr($date, 0, 19))->all();
            $categories = array_unique(array_filter(array_map(
                static fn (array $product): string => trim((string) ($product['category'] ?? '')),
                $snapshot['products'],
            ), static fn (string $category): bool => $category !== ''));
            $unimportedTablesEmpty = true;
            foreach (['customers', 'quotations', 'quotation_items', 'repair_jobs',
                'rma_claims', 'inventory_import_batches'] as $table) {
                if ($afterCounts[$table] !== 0) {
                    $unimportedTablesEmpty = false;
                    break;
                }
            }
            if (($afterCounts['repair_items'] ?? 0) !== 0) {
                $unimportedTablesEmpty = false;
            }
            if (($afterCounts['legacy_product_mappings'] ?? 0) !== 0) {
                $unimportedTablesEmpty = false;
            }
            if (($afterCounts['historical_sales'] ?? 0) !== 0
                || ($afterCounts['historical_sale_items'] ?? 0) !== 0) {
                $unimportedTablesEmpty = false;
            }
            $verified = $result['replay'] === false
                && $afterCounts['products'] === count($snapshot['products'])
                && $afterCounts['sales'] === count($snapshot['sales'])
                && $afterCounts['sale_items'] === $summary['lines']
                && $afterCounts['categories'] === count($categories)
                && $afterCounts['stock_logs'] === count(array_filter($snapshot['products'], static fn (array $product): bool => (int) $product['stock'] !== 0))
                && $afterCounts['historical_import_batches'] === 1
                && $afterCounts['historical_import_records'] === count($snapshot['sales'])
                && $unimportedTablesEmpty
                && $this->userFingerprint() === $beforeUsers
                && $this->cents($salesTotal) === $sourceCents
                && $actualDates === $expectedDates
                && $stockMatches
                && hash_equals($expectedSha, (string) hash_file('sha256', $source));
            $this->line(json_encode($summary + [
                'result' => $result,
                'target_after_counts' => $afterCounts,
                'verified' => $verified,
            ], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT));
            if (! $verified) {
                throw new RuntimeException('qa_post_import_review_required');
            }

            return self::SUCCESS;
        } catch (Throwable $exception) {
            $code = $exception instanceof RuntimeException
                && preg_match('/\Aqa_[a-z_]+\z/D', $exception->getMessage()) === 1
                    ? $exception->getMessage() : 'qa_unexpected_failure';
            $this->components->error('Hosted QA import failed: '.$code.'. Review private evidence; no source rows shown.');

            return self::FAILURE;
        } finally {
            if (tenancy()->initialized) {
                tenancy()->end();
            }
        }
    }

    private function privateFile(string $path, string $directory, int $limit): string
    {
        $root = realpath(base_path('storage/app/private/'.$directory));
        $resolved = realpath($path);
        if ($root === false || $resolved === false || ! str_starts_with($resolved, $root.DIRECTORY_SEPARATOR)
            || is_link($path) || ! is_file($resolved) || ! is_readable($resolved)
            || filesize($resolved) < 1 || filesize($resolved) > $limit
            || (fileperms($root) & 0777) !== 0700
            || (fileperms($resolved) & 0777) !== 0600) {
            throw new RuntimeException('qa_private_file_invalid');
        }

        return $resolved;
    }

    private function verifyBackupReceipt(string $path, string $tenantId, string $database, string $sourceSha): void
    {
        if (! str_starts_with($path, '/')) {
            throw new RuntimeException('qa_backup_receipt_required');
        }
        $receiptFile = $this->privateFile($path, 'hosted-qa-backups', 16 * 1024);
        $receipt = json_decode((string) file_get_contents($receiptFile), true, 16, JSON_THROW_ON_ERROR);
        if (! is_array($receipt) || ($receipt['tenant_id'] ?? null) !== $tenantId
            || ($receipt['database_name'] ?? null) !== $database
            || ($receipt['snapshot_sha256'] ?? null) !== $sourceSha
            || ($receipt['target_business_empty'] ?? null) !== true
            || ! is_int($receipt['backup_bytes'] ?? null) || $receipt['backup_bytes'] < 1
            || ! is_string($receipt['backup_sha256'] ?? null)
            || preg_match('/\A[a-f0-9]{64}\z/D', $receipt['backup_sha256']) !== 1
            || ! is_string($receipt['created_at'] ?? null)
            || preg_match('/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,6})?(?:Z|[+-]\d{2}:\d{2})\z/D', $receipt['created_at']) !== 1
            || strtotime($receipt['created_at']) === false
            || time() - strtotime($receipt['created_at']) > 3600
            || strtotime($receipt['created_at']) - time() > 300) {
            throw new RuntimeException('qa_backup_receipt_invalid');
        }
        $backupPath = $receipt['backup_path'] ?? null;
        if (! is_string($backupPath) || ! str_starts_with($backupPath, '/')
            || dirname($backupPath) !== dirname($receiptFile)) {
            throw new RuntimeException('qa_backup_receipt_invalid');
        }
        $backup = $this->privateFile($backupPath, 'hosted-qa-backups', 1024 * 1024 * 1024);
        if (filesize($backup) !== $receipt['backup_bytes']
            || ! hash_equals($receipt['backup_sha256'], (string) hash_file('sha256', $backup))) {
            throw new RuntimeException('qa_backup_mismatch');
        }
    }

    private function businessCounts(): array
    {
        $counts = [];
        $archiveHeaders = Schema::connection('tenant')->hasTable('historical_sales');
        $archiveLines = Schema::connection('tenant')->hasTable('historical_sale_items');
        if ($archiveHeaders !== $archiveLines) {
            throw new RuntimeException('qa_partial_archive_schema');
        }
        foreach (self::BUSINESS_TABLES as $table) {
            $counts[$table] = DB::connection('tenant')->table($table)->count();
        }

        if (Schema::connection('tenant')->hasTable('repair_items')) {
            $counts['repair_items'] = DB::connection('tenant')->table('repair_items')->count();
        }
        if (Schema::connection('tenant')->hasTable('legacy_product_mappings')) {
            $counts['legacy_product_mappings'] = DB::connection('tenant')->table('legacy_product_mappings')->count();
        }
        if ($archiveHeaders) {
            foreach (['historical_sales', 'historical_sale_items'] as $table) {
                $counts[$table] = DB::connection('tenant')->table($table)->count();
            }
        }

        return $counts;
    }

    private function assertEmpty(array $counts): void
    {
        foreach ($counts as $count) {
            if ($count !== 0) {
                throw new RuntimeException('qa_target_not_empty');
            }
        }
    }

    private function userFingerprint(): string
    {
        $rows = DB::connection('tenant')->table('users')->orderBy('id')->get()->map(static function (object $user): string {
            $values = (array) $user;
            ksort($values);

            return hash('sha256', serialize($values));
        })->all();

        return hash('sha256', implode('', $rows));
    }

    private function allowlistedSnapshot(array $snapshot): bool
    {
        if (array_diff(array_keys($snapshot), ['format_version', 'source_sha256', 'source_cutoff', 'products', 'sales']) !== []
            || ! is_array($snapshot['products'] ?? null) || ! array_is_list($snapshot['products'])
            || ! is_array($snapshot['sales'] ?? null) || ! array_is_list($snapshot['sales'])
            || count($snapshot['products']) > 15000 || count($snapshot['sales']) > 15000) {
            return false;
        }
        $productKeys = ['source_id', 'sku', 'name', 'category', 'uom', 'price', 'cost', 'stock', 'low_stock_threshold', 'alt_uom', 'alt_factor', 'alt_price'];
        $saleKeys = ['source_id', 'sold_at', 'source_created_at', 'source_quotation_id', 'subtotal', 'discount', 'labor', 'tax', 'total', 'paid', 'change', 'payment_method', 'lines'];
        $lineKeys = ['source_id', 'source_product_id', 'name', 'uom', 'quantity', 'unit_price', 'line_total'];
        foreach ($snapshot['products'] as $product) {
            if (! is_array($product) || array_diff(array_keys($product), $productKeys) !== []) {
                return false;
            }
        }
        $lineCount = 0;
        foreach ($snapshot['sales'] as $sale) {
            if (! is_array($sale) || array_diff(array_keys($sale), $saleKeys) !== []
                || ! is_array($sale['lines'] ?? null) || ! array_is_list($sale['lines'])) {
                return false;
            }
            $lineCount += count($sale['lines']);
            if ($lineCount > 25000) {
                return false;
            }
            foreach ($sale['lines'] as $line) {
                if (! is_array($line) || array_diff(array_keys($line), $lineKeys) !== []) {
                    return false;
                }
            }
        }

        return true;
    }

    private function cents(string $value): int
    {
        if (preg_match('/\A-?\d+(?:\.\d{1,2})?\z/D', $value) !== 1) {
            throw new RuntimeException('qa_amount_invalid');
        }
        $negative = str_starts_with($value, '-');
        [$whole, $fraction] = array_pad(explode('.', ltrim($value, '-'), 2), 2, '');
        $cents = (int) $whole * 100 + (int) str_pad($fraction, 2, '0');

        return $negative ? -$cents : $cents;
    }
}
