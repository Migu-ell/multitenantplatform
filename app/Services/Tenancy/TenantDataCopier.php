<?php

namespace App\Services\Tenancy;

use App\Models\TenantDataCopy;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class TenantDataCopier
{
    public function __construct(private readonly TenantCopyManifest $manifest) {}

    public function copy(
        TenantDataCopy $copy,
        string $tenantId,
        int $chunkSize,
        string $sourceConnection,
        string $targetConnection,
        callable $checkpoint,
    ): TenantDataCopy {
        $progress = $copy->progress ?? [];

        foreach ($this->manifest->tables() as $table) {
            if (($progress[$table]['completed'] ?? false) === true) {
                continue;
            }

            $query = $this->manifest->sourceQuery($table, $tenantId, $sourceConnection);

            if ($copy->current_table === $table && $copy->last_source_id !== null) {
                $query->where('source.id', '>', (int) $copy->last_source_id);
            }

            $lastSourceId = $copy->current_table === $table ? $copy->last_source_id : null;

            $query->chunkById(
                $chunkSize,
                function (Collection $rows) use (
                    &$copy,
                    $table,
                    &$lastSourceId,
                    $targetConnection,
                    $checkpoint,
                ): void {
                    $payload = $rows
                        ->map(fn (object $row): array => $this->manifest->targetRow(
                            $row,
                            $table === 'quotations',
                            $table,
                        ))
                        ->all();

                    DB::connection($targetConnection)->transaction(function () use (
                        $table,
                        $payload,
                        $targetConnection,
                    ): void {
                        $updateColumns = array_values(array_diff(array_keys($payload[0]), ['id']));
                        DB::connection($targetConnection)->table($table)->upsert($payload, ['id'], $updateColumns);
                    });

                    $lastSourceId = (int) end($payload)['id'];
                    $copy = $checkpoint([
                        'status' => 'running',
                        'current_table' => $table,
                        'last_source_id' => $lastSourceId,
                    ]);
                },
                'source.id',
                'id',
            );

            $progress = $copy->progress ?? [];
            $progress[$table] = [
                'completed' => true,
                'last_source_id' => $lastSourceId,
            ];

            $copy = $checkpoint([
                'current_table' => $table,
                'last_source_id' => $lastSourceId,
                'progress' => $progress,
            ]);
        }

        return $this->restoreConvertedSaleReferences(
            $copy,
            $tenantId,
            $chunkSize,
            $sourceConnection,
            $targetConnection,
            $checkpoint,
        );
    }

    public function clearTarget(string $targetConnection = 'tenant'): void
    {
        DB::connection($targetConnection)->transaction(function () use ($targetConnection): void {
            $schema = DB::connection($targetConnection)->getSchemaBuilder();

            // Authentication artifacts are outside the business-data manifest,
            // but must be removed before users during a destructive recopy. A
            // stale session or reset token must never authenticate a copied user.
            foreach (['sessions', 'password_reset_tokens'] as $authenticationTable) {
                if ($schema->hasTable($authenticationTable)) {
                    DB::connection($targetConnection)->table($authenticationTable)->delete();
                }
            }

            foreach ($this->manifest->tablesInReverse() as $table) {
                DB::connection($targetConnection)->table($table)->delete();
            }
        });
    }

    public function targetContainsData(string $targetConnection = 'tenant'): bool
    {
        $schema = DB::connection($targetConnection)->getSchemaBuilder();

        foreach (['sessions', 'password_reset_tokens'] as $authenticationTable) {
            if ($schema->hasTable($authenticationTable)
                && DB::connection($targetConnection)->table($authenticationTable)->exists()) {
                return true;
            }
        }

        foreach ($this->manifest->tables() as $table) {
            if (DB::connection($targetConnection)->table($table)->exists()) {
                return true;
            }
        }

        return false;
    }

    private function restoreConvertedSaleReferences(
        TenantDataCopy $copy,
        string $tenantId,
        int $chunkSize,
        string $sourceConnection,
        string $targetConnection,
        callable $checkpoint,
    ): TenantDataCopy {
        $progress = $copy->progress ?? [];

        if (($progress[TenantCopyManifest::QUOTATION_CONVERSION_PHASE]['completed'] ?? false) === true) {
            return $copy;
        }

        $lastSourceId = $copy->current_table === TenantCopyManifest::QUOTATION_CONVERSION_PHASE
            ? $copy->last_source_id
            : null;

        $copy = $checkpoint([
            'current_table' => TenantCopyManifest::QUOTATION_CONVERSION_PHASE,
            'last_source_id' => $lastSourceId,
        ]);

        $query = $this->manifest->sourceQuery('quotations', $tenantId, $sourceConnection)
            ->whereNotNull('source.converted_sale_id')
            ->select(['source.id', 'source.converted_sale_id']);

        if ($lastSourceId !== null) {
            $query->where('source.id', '>', (int) $lastSourceId);
        }

        $query->chunkById(
            $chunkSize,
            function (Collection $rows) use (
                &$copy,
                &$lastSourceId,
                $targetConnection,
                $checkpoint,
            ): void {
                $payload = $rows->map(fn (object $row): array => [
                    'id' => $row->id,
                    'converted_sale_id' => $row->converted_sale_id,
                ])->all();

                DB::connection($targetConnection)->transaction(function () use (
                    $payload,
                    $targetConnection,
                ): void {
                    foreach ($payload as $quotation) {
                        DB::connection($targetConnection)->table('quotations')
                            ->where('id', $quotation['id'])
                            ->update(['converted_sale_id' => $quotation['converted_sale_id']]);
                    }
                });

                $lastSourceId = (int) end($payload)['id'];
                $copy = $checkpoint([
                    'current_table' => TenantCopyManifest::QUOTATION_CONVERSION_PHASE,
                    'last_source_id' => $lastSourceId,
                ]);
            },
            'source.id',
            'id',
        );

        $progress = $copy->progress ?? [];
        $progress[TenantCopyManifest::QUOTATION_CONVERSION_PHASE] = [
            'completed' => true,
            'last_source_id' => $lastSourceId,
        ];

        return $checkpoint([
            'current_table' => TenantCopyManifest::QUOTATION_CONVERSION_PHASE,
            'last_source_id' => $lastSourceId,
            'progress' => $progress,
        ]);
    }
}
