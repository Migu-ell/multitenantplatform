<?php

namespace App\Services\Tenancy;

use App\Models\TenantDataCopy;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

class TenantCopyVerifier
{
    public function __construct(private readonly TenantCopyManifest $manifest) {}

    /**
     * @return array{counts: array<string, int>, checksums: array<string, string>}
     */
    public function sourceSnapshot(string $tenantId, string $sourceConnection = 'central'): array
    {
        $counts = [];
        $checksums = [];

        foreach ($this->manifest->tables() as $table) {
            [$counts[$table], $checksums[$table]] = $this->sourceTableSnapshot(
                $table,
                $tenantId,
                null,
                [],
                $sourceConnection,
            );
        }

        return compact('counts', 'checksums');
    }

    /**
     * @return array{counts: array<string, int>, checksums: array<string, string>}
     */
    public function targetSnapshot(string $targetConnection = 'tenant'): array
    {
        $counts = [];
        $checksums = [];

        foreach ($this->manifest->tables() as $table) {
            [$counts[$table], $checksums[$table]] = $this->targetTableSnapshot(
                $table,
                null,
                [],
                $targetConnection,
            );
        }

        return compact('counts', 'checksums');
    }

    /**
     * @return array<string, mixed>
     */
    public function verify(
        string $tenantId,
        string $sourceConnection = 'central',
        string $targetConnection = 'tenant',
        bool $probeAutoIncrement = false,
        ?callable $restoreAutoIncrement = null,
    ): array {
        $source = $this->sourceSnapshot($tenantId, $sourceConnection);
        $target = $this->targetSnapshot($targetConnection);

        foreach ($this->manifest->tables() as $table) {
            if ($source['counts'][$table] !== $target['counts'][$table]) {
                throw new RuntimeException("Verification failed for [{$table}]: row counts differ.");
            }

            if (! hash_equals($source['checksums'][$table], $target['checksums'][$table])) {
                throw new RuntimeException("Verification failed for [{$table}]: checksums differ.");
            }
        }

        $foreignKeys = $this->assertTargetForeignKeys($targetConnection);
        $decimalAggregates = $this->assertDecimalAggregates(
            $tenantId,
            $sourceConnection,
            $targetConnection,
        );
        $passwordEvidence = $this->assertPasswordHashes(
            $tenantId,
            $sourceConnection,
            $targetConnection,
        );
        $autoIncrement = $this->assertAutoIncrementState(
            $sourceConnection,
            $targetConnection,
            $probeAutoIncrement,
            $restoreAutoIncrement,
        );

        return [
            'evidence_version' => 1,
            'source_counts' => $source['counts'],
            'target_counts' => $target['counts'],
            'source_checksums' => $source['checksums'],
            'target_checksums' => $target['checksums'],
            'source_decimal_aggregates' => $decimalAggregates['source'],
            'target_decimal_aggregates' => $decimalAggregates['target'],
            'source_password_evidence' => $passwordEvidence['source'],
            'target_password_evidence' => $passwordEvidence['target'],
            'target_foreign_keys' => $foreignKeys,
            'auto_increment' => $autoIncrement,
        ];
    }

    /** @return array<string, int> */
    public function sourceAutoIncrementMinimums(string $sourceConnection = 'central'): array
    {
        $connection = DB::connection($sourceConnection);
        $database = $connection->getDatabaseName();
        $minimums = [];

        foreach ($this->manifest->tables() as $table) {
            $metadata = $connection->selectOne(
                'SELECT AUTO_INCREMENT AS next_id FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ?',
                [$database, $table],
            );
            $maximum = (int) ($connection->table($table)->max('id') ?? 0);
            $minimums[$table] = max(1, $maximum + 1, (int) ($metadata->next_id ?? 1));
        }

        return $minimums;
    }

    public function verifyCheckpoint(
        TenantDataCopy $copy,
        string $tenantId,
        string $sourceConnection = 'central',
        string $targetConnection = 'tenant',
    ): void {
        $progress = $copy->progress ?? [];
        $conversionCompleted = ($progress[TenantCopyManifest::QUOTATION_CONVERSION_PHASE]['completed'] ?? false) === true;

        foreach ($this->manifest->tables() as $table) {
            if (($progress[$table]['completed'] ?? false) !== true) {
                continue;
            }

            $omittedColumns = $table === 'quotations' && ! $conversionCompleted
                ? ['converted_sale_id']
                : [];

            $this->assertPrefixMatches(
                $table,
                $tenantId,
                null,
                $omittedColumns,
                $sourceConnection,
                $targetConnection,
            );
        }

        if ($copy->current_table !== null
            && in_array($copy->current_table, $this->manifest->tables(), true)
            && ! (($progress[$copy->current_table]['completed'] ?? false) === true)
            && $copy->last_source_id !== null) {
            $this->assertPrefixMatches(
                $copy->current_table,
                $tenantId,
                (int) $copy->last_source_id,
                [],
                $sourceConnection,
                $targetConnection,
            );
        }

        if ($conversionCompleted) {
            $this->assertDeferredReferencePrefixMatches(
                $tenantId,
                null,
                $sourceConnection,
                $targetConnection,
            );
        } elseif ($copy->current_table === TenantCopyManifest::QUOTATION_CONVERSION_PHASE
            && $copy->last_source_id !== null) {
            $this->assertDeferredReferencePrefixMatches(
                $tenantId,
                (int) $copy->last_source_id,
                $sourceConnection,
                $targetConnection,
            );
        }
    }

    /** @return array{0: int, 1: string} */
    public function sourceTableSnapshot(
        string $table,
        string $tenantId,
        ?int $maxId = null,
        array $omittedColumns = [],
        string $sourceConnection = 'central',
    ): array {
        $query = $this->manifest->sourceQuery($table, $tenantId, $sourceConnection);

        if ($maxId !== null) {
            $query->where('source.id', '<=', $maxId);
        }

        return $this->snapshot($query, 'source.id', true, $omittedColumns, $table);
    }

    /** @return array{0: int, 1: string} */
    public function targetTableSnapshot(
        string $table,
        ?int $maxId = null,
        array $omittedColumns = [],
        string $targetConnection = 'tenant',
    ): array {
        $query = DB::connection($targetConnection)->table($table);

        if ($maxId !== null) {
            $query->where('id', '<=', $maxId);
        }

        return $this->snapshot($query, 'id', false, $omittedColumns, $table);
    }

    /** @param list<string> $omittedColumns */
    private function assertPrefixMatches(
        string $table,
        string $tenantId,
        ?int $maxId,
        array $omittedColumns = [],
        string $sourceConnection = 'central',
        string $targetConnection = 'tenant',
    ): void {
        [$sourceCount, $sourceChecksum] = $this->sourceTableSnapshot(
            $table,
            $tenantId,
            $maxId,
            $omittedColumns,
            $sourceConnection,
        );
        [$targetCount, $targetChecksum] = $this->targetTableSnapshot(
            $table,
            $maxId,
            $omittedColumns,
            $targetConnection,
        );

        if ($sourceCount !== $targetCount || ! hash_equals($sourceChecksum, $targetChecksum)) {
            throw new RuntimeException(
                "Resume checkpoint verification failed for [{$table}]. Re-run with --force after investigating."
            );
        }
    }

    private function assertDeferredReferencePrefixMatches(
        string $tenantId,
        ?int $maxId,
        string $sourceConnection,
        string $targetConnection,
    ): void {
        $source = $this->manifest->sourceQuery('quotations', $tenantId, $sourceConnection)
            ->whereNotNull('source.converted_sale_id')
            ->select(['source.id', 'source.converted_sale_id']);
        $target = DB::connection($targetConnection)->table('quotations')
            ->whereNotNull('converted_sale_id')
            ->select(['id', 'converted_sale_id']);

        if ($maxId !== null) {
            $source->where('source.id', '<=', $maxId);
            $target->where('id', '<=', $maxId);
        }

        [$sourceCount, $sourceChecksum] = $this->snapshot(
            $source,
            'source.id',
            false,
            [],
            'quotations',
        );
        [$targetCount, $targetChecksum] = $this->snapshot(
            $target,
            'id',
            false,
            [],
            'quotations',
        );

        if ($sourceCount !== $targetCount || ! hash_equals($sourceChecksum, $targetChecksum)) {
            throw new RuntimeException(
                'Resume checkpoint verification failed for deferred quotation sale references. Use --force after investigating.'
            );
        }
    }

    /** @return array<string, array<string, string>> */
    private function assertTargetForeignKeys(string $targetConnection): array
    {
        foreach ($this->manifest->tables() as $table) {
            foreach ($this->manifest->foreignKeys($table) as $column => $referencedTable) {
                $invalid = DB::connection($targetConnection)->table("{$table} as child")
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

        $connection = DB::connection($targetConnection);
        $database = $connection->getDatabaseName();
        $actual = [];
        $rows = $connection->select(
            <<<'SQL'
                SELECT
                    kcu.TABLE_NAME AS table_name,
                    kcu.COLUMN_NAME AS column_name,
                    kcu.REFERENCED_TABLE_NAME AS referenced_table,
                    kcu.REFERENCED_COLUMN_NAME AS referenced_column,
                    rc.UPDATE_RULE AS update_rule,
                    rc.DELETE_RULE AS delete_rule
                FROM INFORMATION_SCHEMA.KEY_COLUMN_USAGE kcu
                INNER JOIN INFORMATION_SCHEMA.REFERENTIAL_CONSTRAINTS rc
                    ON rc.CONSTRAINT_SCHEMA = kcu.CONSTRAINT_SCHEMA
                    AND rc.CONSTRAINT_NAME = kcu.CONSTRAINT_NAME
                    AND rc.TABLE_NAME = kcu.TABLE_NAME
                WHERE kcu.TABLE_SCHEMA = ?
                    AND kcu.REFERENCED_TABLE_NAME IS NOT NULL
                ORDER BY kcu.TABLE_NAME, kcu.COLUMN_NAME, kcu.ORDINAL_POSITION
                SQL,
            [$database],
        );

        foreach ($rows as $row) {
            $key = (string) $row->table_name.'.'.(string) $row->column_name;
            if (isset($actual[$key])) {
                throw new RuntimeException('Verification found an unsupported composite foreign key.');
            }

            $actual[$key] = [
                'column' => (string) $row->column_name,
                'referenced_table' => (string) $row->referenced_table,
                'referenced_column' => (string) $row->referenced_column,
                'update_rule' => strtoupper((string) $row->update_rule),
                'delete_rule' => strtoupper((string) $row->delete_rule),
            ];
        }

        ksort($actual, SORT_STRING);
        $expected = $this->manifest->foreignKeyConstraints();
        ksort($expected, SORT_STRING);

        if ($actual !== $expected) {
            throw new RuntimeException('Verification found unexpected tenant foreign key definitions.');
        }

        return $actual;
    }

    /** @return array{source: array<string, string>, target: array<string, string>} */
    private function assertDecimalAggregates(
        string $tenantId,
        string $sourceConnection,
        string $targetConnection,
    ): array {
        $source = [];
        $target = [];

        foreach ($this->manifest->decimalColumns() as $table => $columns) {
            foreach ($columns as $column) {
                $key = "{$table}.{$column}";
                $sourceQuery = $this->manifest
                    ->sourceQuery($table, $tenantId, $sourceConnection)
                    ->select([]);
                $sourceAggregate = $sourceQuery
                    ->selectRaw("CAST(COALESCE(SUM(`source`.`{$column}`), 0) AS CHAR) AS aggregate_value")
                    ->first();
                $targetAggregate = DB::connection($targetConnection)
                    ->table($table)
                    ->selectRaw("CAST(COALESCE(SUM(`{$column}`), 0) AS CHAR) AS aggregate_value")
                    ->first();
                $source[$key] = (string) ($sourceAggregate->aggregate_value ?? '0');
                $target[$key] = (string) ($targetAggregate->aggregate_value ?? '0');

                if (! hash_equals($source[$key], $target[$key])) {
                    throw new RuntimeException("Verification failed for [{$key}]: decimal aggregates differ.");
                }
            }
        }

        return compact('source', 'target');
    }

    /** @return array{source: array{count: int, checksum: string}, target: array{count: int, checksum: string}} */
    private function assertPasswordHashes(
        string $tenantId,
        string $sourceConnection,
        string $targetConnection,
    ): array {
        $sourceRows = $this->manifest->sourceQuery('users', $tenantId, $sourceConnection)
            ->select(['source.id', 'source.password'])
            ->orderBy('source.id')
            ->cursor();
        $targetRows = DB::connection($targetConnection)->table('users')
            ->select(['id', 'password'])
            ->orderBy('id')
            ->cursor();
        $source = $this->passwordEvidence($sourceRows);
        $target = $this->passwordEvidence($targetRows);

        if ($source !== $target) {
            throw new RuntimeException('Verification failed: copied user password hashes differ.');
        }

        return compact('source', 'target');
    }

    /** @return array{count: int, checksum: string} */
    private function passwordEvidence(iterable $rows): array
    {
        $hash = hash_init('sha256');
        $count = 0;

        foreach ($rows as $row) {
            $password = (string) $row->password;
            if ($password === ''
                || (password_get_info($password)['algoName'] ?? 'unknown') === 'unknown'
            ) {
                throw new RuntimeException('Verification found an invalid user password hash.');
            }

            hash_update($hash, (string) $row->id."\0".$password."\n");
            $count++;
        }

        return ['count' => $count, 'checksum' => hash_final($hash)];
    }

    /** @return array{source_minimums: array<string, int>, target: array<string, array{maximum_id: int, next_id: int}>, probes: array<string, array{pre_probe_next_id: int, assigned_id: int, restored_next_id: int}>} */
    private function assertAutoIncrementState(
        string $sourceConnection,
        string $targetConnection,
        bool $probe,
        ?callable $restore,
    ): array {
        $sourceMinimums = $this->sourceAutoIncrementMinimums($sourceConnection);
        $connection = DB::connection($targetConnection);
        $database = $connection->getDatabaseName();
        $target = [];

        foreach ($this->manifest->tables() as $table) {
            $metadata = $connection->selectOne(
                'SELECT AUTO_INCREMENT AS next_id FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ?',
                [$database, $table],
            );
            $maximum = (int) ($connection->table($table)->max('id') ?? 0);
            $next = (int) ($metadata->next_id ?? 0);

            if ($next <= $maximum || $next < $sourceMinimums[$table]) {
                throw new RuntimeException("Verification failed for [{$table}]: AUTO_INCREMENT is unsafe.");
            }

            $target[$table] = ['maximum_id' => $maximum, 'next_id' => $next];
        }

        $probes = [];
        if ($probe) {
            if ($restore === null) {
                throw new RuntimeException('AUTO_INCREMENT probe restore capability is missing.');
            }

            $preProbeNextIds = array_map(
                fn (array $metadata): int => $metadata['next_id'],
                $target,
            );
            try {
                $probes = $this->probeAutoIncrement($connection, $target);
            } catch (Throwable $exception) {
                $restore($preProbeNextIds);

                throw $exception;
            }
            $restore($preProbeNextIds);

            foreach ($probes as $table => $probeEvidence) {
                $metadata = $connection->selectOne(
                    'SELECT AUTO_INCREMENT AS next_id FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ?',
                    [$database, $table],
                );
                $restored = (int) ($metadata->next_id ?? 0);
                if ($restored !== $probeEvidence['pre_probe_next_id']) {
                    throw new RuntimeException("Verification failed for [{$table}]: AUTO_INCREMENT probe was not restored.");
                }
                $probes[$table]['restored_next_id'] = $restored;
            }
        }

        return [
            'source_minimums' => $sourceMinimums,
            'target' => $target,
            'probes' => $probes,
        ];
    }

    /** @param array<string, array{maximum_id: int, next_id: int}> $target */
    private function probeAutoIncrement(Connection $connection, array $target): array
    {
        $probes = [];
        $connection->beginTransaction();

        try {
            foreach (['categories', 'customers'] as $table) {
                $assigned = (int) $connection->table($table)->insertGetId([
                    'name' => 'cutover-probe-'.Str::lower(Str::random(16)),
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);

                if ($assigned <= $target[$table]['maximum_id']) {
                    throw new RuntimeException("Verification failed for [{$table}]: AUTO_INCREMENT probe collided.");
                }

                $probes[$table] = [
                    'pre_probe_next_id' => $target[$table]['next_id'],
                    'assigned_id' => $assigned,
                    'restored_next_id' => 0,
                ];
            }
        } catch (Throwable $exception) {
            if ($connection->transactionLevel() > 0) {
                $connection->rollBack();
            }

            throw $exception;
        }

        $connection->rollBack();

        return $probes;
    }

    /** @return array{0: int, 1: string} */
    private function snapshot(
        Builder $query,
        string $orderColumn,
        bool $source,
        array $omittedColumns,
        string $table,
    ): array {
        $hash = hash_init('sha256');
        $count = 0;

        foreach ($query->orderBy($orderColumn)->cursor() as $row) {
            $values = $source
                ? $this->manifest->targetRow($row, false, $table)
                : $this->manifest->comparableTargetRow($table, $row);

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
