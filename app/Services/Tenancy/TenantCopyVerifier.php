<?php

namespace App\Services\Tenancy;

use App\Models\TenantDataCopy;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class TenantCopyVerifier
{
    public function __construct(private readonly TenantCopyManifest $manifest) {}

    /**
     * @return array{counts: array<string, int>, checksums: array<string, string>}
     */
    public function sourceSnapshot(string $tenantId): array
    {
        $counts = [];
        $checksums = [];

        foreach ($this->manifest->tables() as $table) {
            [$counts[$table], $checksums[$table]] = $this->sourceTableSnapshot($table, $tenantId);
        }

        return compact('counts', 'checksums');
    }

    /**
     * @return array{counts: array<string, int>, checksums: array<string, string>}
     */
    public function targetSnapshot(): array
    {
        $counts = [];
        $checksums = [];

        foreach ($this->manifest->tables() as $table) {
            [$counts[$table], $checksums[$table]] = $this->targetTableSnapshot($table);
        }

        return compact('counts', 'checksums');
    }

    /**
     * @return array{source_counts: array<string, int>, target_counts: array<string, int>, source_checksums: array<string, string>, target_checksums: array<string, string>}
     */
    public function verify(string $tenantId): array
    {
        $source = $this->sourceSnapshot($tenantId);
        $target = $this->targetSnapshot();

        foreach ($this->manifest->tables() as $table) {
            if ($source['counts'][$table] !== $target['counts'][$table]) {
                throw new RuntimeException("Verification failed for [{$table}]: row counts differ.");
            }

            if (! hash_equals($source['checksums'][$table], $target['checksums'][$table])) {
                throw new RuntimeException("Verification failed for [{$table}]: checksums differ.");
            }
        }

        $this->assertTargetForeignKeys();

        return [
            'source_counts' => $source['counts'],
            'target_counts' => $target['counts'],
            'source_checksums' => $source['checksums'],
            'target_checksums' => $target['checksums'],
        ];
    }

    public function verifyCheckpoint(TenantDataCopy $copy, string $tenantId): void
    {
        $progress = $copy->progress ?? [];
        $conversionCompleted = ($progress[TenantCopyManifest::QUOTATION_CONVERSION_PHASE]['completed'] ?? false) === true;

        foreach ($this->manifest->tables() as $table) {
            if (($progress[$table]['completed'] ?? false) !== true) {
                continue;
            }

            $omittedColumns = $table === 'quotations' && ! $conversionCompleted
                ? ['converted_sale_id']
                : [];

            $this->assertPrefixMatches($table, $tenantId, null, $omittedColumns);
        }

        if ($copy->current_table !== null
            && in_array($copy->current_table, $this->manifest->tables(), true)
            && ! (($progress[$copy->current_table]['completed'] ?? false) === true)
            && $copy->last_source_id !== null) {
            $this->assertPrefixMatches($copy->current_table, $tenantId, (int) $copy->last_source_id);
        }

        if ($conversionCompleted) {
            $this->assertDeferredReferencePrefixMatches($tenantId, null);
        } elseif ($copy->current_table === TenantCopyManifest::QUOTATION_CONVERSION_PHASE
            && $copy->last_source_id !== null) {
            $this->assertDeferredReferencePrefixMatches($tenantId, (int) $copy->last_source_id);
        }
    }

    /** @return array{0: int, 1: string} */
    public function sourceTableSnapshot(
        string $table,
        string $tenantId,
        ?int $maxId = null,
        array $omittedColumns = [],
    ): array {
        $query = $this->manifest->sourceQuery($table, $tenantId);

        if ($maxId !== null) {
            $query->where('source.id', '<=', $maxId);
        }

        return $this->snapshot($query, 'source.id', true, $omittedColumns);
    }

    /** @return array{0: int, 1: string} */
    public function targetTableSnapshot(string $table, ?int $maxId = null, array $omittedColumns = []): array
    {
        $query = DB::connection('tenant')->table($table);

        if ($maxId !== null) {
            $query->where('id', '<=', $maxId);
        }

        return $this->snapshot($query, 'id', false, $omittedColumns);
    }

    /** @param list<string> $omittedColumns */
    private function assertPrefixMatches(
        string $table,
        string $tenantId,
        ?int $maxId,
        array $omittedColumns = [],
    ): void {
        [$sourceCount, $sourceChecksum] = $this->sourceTableSnapshot(
            $table,
            $tenantId,
            $maxId,
            $omittedColumns
        );
        [$targetCount, $targetChecksum] = $this->targetTableSnapshot($table, $maxId, $omittedColumns);

        if ($sourceCount !== $targetCount || ! hash_equals($sourceChecksum, $targetChecksum)) {
            throw new RuntimeException(
                "Resume checkpoint verification failed for [{$table}]. Re-run with --force after investigating."
            );
        }
    }

    private function assertDeferredReferencePrefixMatches(string $tenantId, ?int $maxId): void
    {
        $source = $this->manifest->sourceQuery('quotations', $tenantId)
            ->whereNotNull('source.converted_sale_id')
            ->select(['source.id', 'source.converted_sale_id']);
        $target = DB::connection('tenant')->table('quotations')
            ->whereNotNull('converted_sale_id')
            ->select(['id', 'converted_sale_id']);

        if ($maxId !== null) {
            $source->where('source.id', '<=', $maxId);
            $target->where('id', '<=', $maxId);
        }

        [$sourceCount, $sourceChecksum] = $this->snapshot($source, 'source.id', false);
        [$targetCount, $targetChecksum] = $this->snapshot($target, 'id', false);

        if ($sourceCount !== $targetCount || ! hash_equals($sourceChecksum, $targetChecksum)) {
            throw new RuntimeException(
                'Resume checkpoint verification failed for deferred quotation sale references. Use --force after investigating.'
            );
        }
    }

    private function assertTargetForeignKeys(): void
    {
        foreach ($this->manifest->tables() as $table) {
            foreach ($this->manifest->foreignKeys($table) as $column => $referencedTable) {
                $invalid = DB::connection('tenant')->table("{$table} as child")
                    ->leftJoin("{$referencedTable} as parent", 'parent.id', '=', "child.{$column}")
                    ->whereNotNull("child.{$column}")
                    ->whereNull('parent.id')
                    ->exists();

                if ($invalid) {
                    throw new RuntimeException(
                        "Verification found an orphaned [{$table}.{$column}] reference in the tenant database."
                    );
                }
            }
        }
    }

    /** @return array{0: int, 1: string} */
    private function snapshot(
        Builder $query,
        string $orderColumn,
        bool $source,
        array $omittedColumns = [],
    ): array {
        $hash = hash_init('sha256');
        $count = 0;

        foreach ($query->orderBy($orderColumn)->cursor() as $row) {
            $values = $source ? $this->manifest->targetRow($row) : (array) $row;

            foreach ($omittedColumns as $column) {
                unset($values[$column]);
            }

            ksort($values, SORT_STRING);

            hash_update($hash, json_encode($values, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION)."\n");
            $count++;
        }

        return [$count, hash_final($hash)];
    }
}
