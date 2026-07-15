<?php

namespace App\Services\Tenancy;

use App\Models\TenantDataCopy;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class TenantDataCopier
{
    public function __construct(private readonly TenantCopyManifest $manifest) {}

    public function copy(TenantDataCopy $copy, string $tenantId, int $chunkSize): void
    {
        $progress = $copy->progress ?? [];

        foreach ($this->manifest->tables() as $table) {
            if (($progress[$table]['completed'] ?? false) === true) {
                continue;
            }

            $query = $this->manifest->sourceQuery($table, $tenantId);

            if ($copy->current_table === $table && $copy->last_source_id !== null) {
                $query->where('source.id', '>', (int) $copy->last_source_id);
            }

            $lastSourceId = $copy->current_table === $table ? $copy->last_source_id : null;

            $query->chunkById(
                $chunkSize,
                function (Collection $rows) use ($copy, $table, &$lastSourceId): void {
                    $payload = $rows
                        ->map(fn (object $row): array => $this->manifest->targetRow(
                            $row,
                            $table === 'quotations'
                        ))
                        ->all();

                    DB::connection('tenant')->transaction(function () use ($table, $payload): void {
                        $updateColumns = array_values(array_diff(array_keys($payload[0]), ['id']));
                        DB::connection('tenant')->table($table)->upsert($payload, ['id'], $updateColumns);
                    });

                    $lastSourceId = (int) end($payload)['id'];
                    $copy->forceFill([
                        'status' => 'running',
                        'current_table' => $table,
                        'last_source_id' => $lastSourceId,
                    ])->save();
                },
                'source.id',
                'id',
            );

            $progress = $copy->progress ?? [];
            $progress[$table] = [
                'completed' => true,
                'last_source_id' => $lastSourceId,
            ];

            $copy->forceFill([
                'current_table' => $table,
                'last_source_id' => $lastSourceId,
                'progress' => $progress,
            ])->save();
        }

        $this->restoreConvertedSaleReferences($tenantId, $chunkSize);
    }

    public function clearTarget(): void
    {
        DB::connection('tenant')->transaction(function (): void {
            $schema = DB::connection('tenant')->getSchemaBuilder();

            // Authentication artifacts are outside the business-data manifest,
            // but must be removed before users during a destructive recopy. A
            // stale session or reset token must never authenticate a copied user.
            foreach (['sessions', 'password_reset_tokens'] as $authenticationTable) {
                if ($schema->hasTable($authenticationTable)) {
                    DB::connection('tenant')->table($authenticationTable)->delete();
                }
            }

            foreach ($this->manifest->tablesInReverse() as $table) {
                DB::connection('tenant')->table($table)->delete();
            }
        });
    }

    public function targetContainsData(): bool
    {
        $schema = DB::connection('tenant')->getSchemaBuilder();

        foreach (['sessions', 'password_reset_tokens'] as $authenticationTable) {
            if ($schema->hasTable($authenticationTable)
                && DB::connection('tenant')->table($authenticationTable)->exists()) {
                return true;
            }
        }

        foreach ($this->manifest->tables() as $table) {
            if (DB::connection('tenant')->table($table)->exists()) {
                return true;
            }
        }

        return false;
    }

    private function restoreConvertedSaleReferences(string $tenantId, int $chunkSize): void
    {
        $copy = TenantDataCopy::query()->where('tenant_id', $tenantId)->firstOrFail();
        $progress = $copy->progress ?? [];

        if (($progress[TenantCopyManifest::QUOTATION_CONVERSION_PHASE]['completed'] ?? false) === true) {
            return;
        }

        $lastSourceId = $copy->current_table === TenantCopyManifest::QUOTATION_CONVERSION_PHASE
            ? $copy->last_source_id
            : null;

        $copy->forceFill([
            'current_table' => TenantCopyManifest::QUOTATION_CONVERSION_PHASE,
            'last_source_id' => $lastSourceId,
        ])->save();

        $query = $this->manifest->sourceQuery('quotations', $tenantId)
            ->whereNotNull('source.converted_sale_id')
            ->select(['source.id', 'source.converted_sale_id']);

        if ($lastSourceId !== null) {
            $query->where('source.id', '>', (int) $lastSourceId);
        }

        $query->chunkById(
            $chunkSize,
            function (Collection $rows) use ($copy, &$lastSourceId): void {
                $payload = $rows->map(fn (object $row): array => [
                    'id' => $row->id,
                    'converted_sale_id' => $row->converted_sale_id,
                ])->all();

                DB::connection('tenant')->transaction(function () use ($payload): void {
                    foreach ($payload as $quotation) {
                        DB::connection('tenant')->table('quotations')
                            ->where('id', $quotation['id'])
                            ->update(['converted_sale_id' => $quotation['converted_sale_id']]);
                    }
                });

                $lastSourceId = (int) end($payload)['id'];
                $copy->forceFill([
                    'current_table' => TenantCopyManifest::QUOTATION_CONVERSION_PHASE,
                    'last_source_id' => $lastSourceId,
                ])->save();
            },
            'source.id',
            'id',
        );

        $progress = $copy->progress ?? [];
        $progress[TenantCopyManifest::QUOTATION_CONVERSION_PHASE] = [
            'completed' => true,
            'last_source_id' => $lastSourceId,
        ];

        $copy->forceFill([
            'current_table' => TenantCopyManifest::QUOTATION_CONVERSION_PHASE,
            'last_source_id' => $lastSourceId,
            'progress' => $progress,
        ])->save();
    }
}
