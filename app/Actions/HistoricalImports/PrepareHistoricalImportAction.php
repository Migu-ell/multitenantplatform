<?php

declare(strict_types=1);

namespace App\Actions\HistoricalImports;

use App\Models\Customer;
use App\Models\HistoricalImportBatch;
use App\Models\HistoricalImportRecord;
use App\Models\Product;
use App\Models\User;
use App\Services\HistoricalImports\HistoricalImportParser;
use App\Services\HistoricalImports\PrivateHistoricalImportStorage;
use App\Services\Imports\TenantInventoryImportLock;
use App\ValueObjects\Imports\InventoryImportSource;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

final class PrepareHistoricalImportAction
{
    public function __construct(
        private readonly HistoricalImportParser $parser,
        private readonly PrivateHistoricalImportStorage $storage,
        private readonly TenantInventoryImportLock $lock,
    ) {}

    public function execute(HistoricalImportBatch $batch, array $mapping, ?string $worksheet, int $expectedVersion): HistoricalImportBatch
    {
        return $this->lock->run(fn (): HistoricalImportBatch => $this->prepareLocked($batch, $mapping, $worksheet, $expectedVersion));
    }

    private function prepareLocked(HistoricalImportBatch $batch, array $mapping, ?string $worksheet, int $expectedVersion): HistoricalImportBatch
    {
        $batch = $batch->fresh();
        if (tenancy()->initialized && $batch->kind === 'repairs' && ! tenant()->fresh()->allowsRepairs()) {
            throw new RuntimeException('Repair history is not available on this plan.');
        }
        if (! tenancy()->initialized || $batch->status !== 'uploaded' || (int) $batch->version !== $expectedVersion
            || $batch->expires_at?->isPast()) {
            throw new RuntimeException('This history mapping is stale or expired.');
        }
        $this->storage->verified($batch->source_path, $batch->source_sha256);
        $source = new InventoryImportSource(
            $this->storage->absolutePath($batch->source_path),
            $batch->original_filename,
            $this->storage->root(),
            $worksheet,
        );
        $dataset = $this->parser->parse($source, $batch->kind, $batch->timezone, $mapping);
        $records = $dataset->records;
        $products = array_map(static fn ($product): array => (array) $product, $dataset->products);
        if (count($records) > (int) config('imports.history.max_records', 15_000)) {
            throw new RuntimeException('The history file contains too many records.');
        }
        $errors = $dataset->errors;
        $ids = [];
        $skus = [];
        $emails = [];
        $customers = [];
        $lineCount = 0;
        $dates = [];
        foreach ($records as $index => $record) {
            $id = (string) ($record['source_id'] ?? '');
            if ($id === '' || isset($ids[$id])) {
                $errors[] = ['row' => $index + 1, 'field' => 'source_id', 'code' => 'duplicate_source_id'];
            }
            $ids[$id] = true;
            $dates[] = $batch->kind === 'sales' ? ($record['sold_at'] ?? '') : ($record['created_at'] ?? '');
            if ($batch->kind === 'sales') {
                foreach ($record['lines'] ?? [] as $line) {
                    $lineCount++;
                    $sku = mb_strtolower(trim((string) ($line['sku'] ?? '')));
                    if ($sku === '') {
                        $errors[] = ['row' => $index + 1, 'field' => 'sku', 'code' => 'product_missing'];
                    } else {
                        $skus[$sku] = true;
                    }
                }
            } else {
                $emails[mb_strtolower(trim((string) ($record['technician_email'] ?? '')))] = true;
                if (($record['customer_email'] ?? '') !== '') {
                    $customers[mb_strtolower(trim((string) $record['customer_email']))] = true;
                }
            }
        }
        $catalog = Product::query()->get(['id', 'sku'])->keyBy(static fn (Product $product): string => mb_strtolower(trim((string) $product->sku)));
        $sourceProducts = [];
        foreach ($products as $product) {
            $sku = mb_strtolower(trim((string) ($product['sku'] ?? '')));
            if ($sku !== '') {
                $sourceProducts[$sku] = true;
            }
        }
        $unmatched = 0;
        foreach (array_keys($skus) as $sku) {
            if (! $catalog->has($sku) && ! ($batch->include_inventory && isset($sourceProducts[$sku]))) {
                $unmatched++;
                $errors[] = ['row' => 0, 'field' => 'sku', 'code' => 'product_missing'];
            }
        }
        if ($batch->kind === 'repairs') {
            $staff = User::query()->where('role', 'technician')->where('is_active', true)->get(['email'])
                ->mapWithKeys(static fn (User $user): array => [mb_strtolower(trim($user->email)) => true]);
            foreach (array_keys($emails) as $email) {
                if ($email === '' || ! $staff->has($email)) {
                    $errors[] = ['row' => 0, 'field' => 'technician_email', 'code' => 'technician_missing'];
                }
            }
            if ($customers !== []) {
                $existingCustomers = Customer::query()->whereIn('email', array_keys($customers))->get(['email'])
                    ->groupBy(static fn (Customer $customer): string => mb_strtolower(trim((string) $customer->email)));
                foreach (array_keys($customers) as $email) {
                    if ($existingCustomers->get($email)?->count() !== 1) {
                        $errors[] = ['row' => 0, 'field' => 'customer_email', 'code' => 'customer_missing_or_ambiguous'];
                    }
                }
            }
        }
        $existing = HistoricalImportRecord::query()->where('kind', $batch->kind)
            ->where('source_system', $batch->source_system)
            ->whereIn('source_id', array_keys($ids))->get(['source_id', 'payload_sha256'])->keyBy('source_id');
        $conflicts = 0;
        foreach ($records as $index => $record) {
            $prior = $existing->get((string) $record['source_id']);
            if ($prior === null) {
                continue;
            }
            $hash = hash('sha256', json_encode($record, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
            if (! hash_equals($prior->payload_sha256, $hash)) {
                $conflicts++;
                $errors[] = ['row' => $index + 1, 'field' => 'source_id', 'code' => 'source_conflict'];
            }
        }
        sort($dates);
        $preview = [
            'source_rows' => $dataset->sourceRows,
            'record_count' => count($records),
            'line_count' => $lineCount,
            'new_products' => $batch->include_inventory ? count(array_diff_key($sourceProducts, $catalog->all())) : 0,
            'matched_products' => count($skus) - $unmatched,
            'unmatched_products' => $unmatched,
            'existing_records' => $existing->count() - $conflicts,
            'conflicting_records' => $conflicts,
            'date_min' => $dates[0] ?? null,
            'date_max' => $dates[count($dates) - 1] ?? null,
            'errors' => array_slice($errors, 0, 50),
            'error_count' => count($errors),
        ];
        $stage = json_encode(['records' => $records, 'products' => $products], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        $path = $this->storage->stagedPath($batch->id);
        $hash = $this->storage->put($path, $stage);
        try {
            return DB::connection('tenant')->transaction(function () use ($batch, $mapping, $worksheet, $dataset, $preview, $path, $hash): HistoricalImportBatch {
                $locked = HistoricalImportBatch::query()->whereKey($batch->id)->lockForUpdate()->firstOrFail();
                if ($locked->status !== 'uploaded' || (int) $locked->version !== (int) $batch->version) {
                    throw new RuntimeException('This history mapping changed.');
                }
                $locked->forceFill([
                    'status' => 'ready', 'mapping' => $mapping, 'worksheet' => $worksheet,
                    'confirmation_token' => (string) Str::uuid(),
                    'format' => $dataset->format, 'staged_path' => $path, 'staged_sha256' => $hash,
                    'source_rows' => $dataset->sourceRows, 'record_count' => count($dataset->records),
                    'preview' => $preview, 'version' => $locked->version + 1,
                ])->save();

                return $locked->fresh();
            });
        } catch (\Throwable $exception) {
            $this->storage->delete($path);
            throw $exception;
        }
    }
}
