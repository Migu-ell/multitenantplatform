<?php

namespace App\Services\Tenancy;

use App\Models\Tenant;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class TenantCopyPreflight
{
    public function __construct(
        private readonly TenantCopyManifest $manifest,
        private readonly TenantCopyVerifier $verifier,
    ) {}

    /** @return array{counts: array<string, int>, checksums: array<string, string>} */
    public function inspectSource(string $tenantId): array
    {
        $schema = DB::connection('central')->getSchemaBuilder();

        foreach ($this->manifest->tables() as $table) {
            if (! $schema->hasTable($table)) {
                throw new RuntimeException("Central source table [{$table}] does not exist.");
            }

            if (! $schema->hasColumn($table, 'id')) {
                throw new RuntimeException("Central source table [{$table}] has no chunkable [id] column.");
            }

            if ($this->manifest->owner($table) === null && ! $schema->hasColumn($table, 'tenant_id')) {
                throw new RuntimeException("Central source table [{$table}] has no [tenant_id] ownership column.");
            }
        }

        $this->assertNoUnassignableChildren();
        $this->assertTenantReferencesAreIsolated($tenantId);

        return $this->verifier->sourceSnapshot($tenantId);
    }

    public function inspectTarget(): void
    {
        $centralSchema = DB::connection('central')->getSchemaBuilder();
        $tenantSchema = DB::connection('tenant')->getSchemaBuilder();

        foreach ($this->manifest->tables() as $table) {
            if (! $tenantSchema->hasTable($table)) {
                throw new RuntimeException("Tenant destination table [{$table}] does not exist.");
            }

            $sourceMetadata = $this->columnsByName($centralSchema->getColumns($table));
            $targetMetadata = $this->columnsByName($tenantSchema->getColumns($table));
            unset($sourceMetadata['tenant_id']);

            $sourceColumns = array_keys($sourceMetadata);
            $targetColumns = array_keys($targetMetadata);
            sort($sourceColumns);
            sort($targetColumns);

            if ($sourceColumns !== $targetColumns) {
                throw new RuntimeException("Source and destination schemas differ for [{$table}].");
            }

            foreach ($sourceMetadata as $column => $sourceColumn) {
                $targetColumn = $targetMetadata[$column];

                if ($this->compatibleType($sourceColumn) !== $this->compatibleType($targetColumn)) {
                    throw new RuntimeException(
                        "Source and destination column types differ for [{$table}.{$column}]."
                    );
                }

                if (($sourceColumn['nullable'] ?? false) === true
                    && ($targetColumn['nullable'] ?? false) !== true) {
                    throw new RuntimeException(
                        "Tenant destination [{$table}.{$column}] is less nullable than its source."
                    );
                }
            }
        }
    }

    public function assertDestinationDatabaseExistsForDryRun(Tenant $tenant): void
    {
        $database = $tenant->database();

        if (! $database->manager()->databaseExists($database->getName())) {
            throw new RuntimeException(
                'UNVERIFIED: the tenant destination database does not exist. Dry-run never provisions it, '
                .'so destination schema compatibility could not be established.'
            );
        }
    }

    public function schemaFingerprint(): string
    {
        $centralSchema = DB::connection('central')->getSchemaBuilder();
        $tenantSchema = DB::connection('tenant')->getSchemaBuilder();
        $schema = [
            'manifest' => $this->manifest->schemaVersion(),
            'foreign_keys' => [],
            'source' => [],
            'target' => [],
        ];

        foreach ($this->manifest->tables() as $table) {
            $sourceColumns = $this->columnsByName($centralSchema->getColumns($table));
            unset($sourceColumns['tenant_id']);

            $schema['source'][$table] = array_map($this->fingerprintColumn(...), $sourceColumns);
            $schema['target'][$table] = array_map(
                $this->fingerprintColumn(...),
                $this->columnsByName($tenantSchema->getColumns($table))
            );
            $schema['foreign_keys'][$table] = $this->manifest->foreignKeys($table);
        }

        return hash('sha256', json_encode($schema, JSON_THROW_ON_ERROR));
    }

    private function assertNoUnassignableChildren(): void
    {
        foreach ($this->manifest->tables() as $table) {
            $owner = $this->manifest->owner($table);

            if ($owner === null) {
                continue;
            }

            $hasOrphan = DB::connection('central')->table("{$table} as child")
                ->leftJoin("{$owner['table']} as owner", 'owner.id', '=', "child.{$owner['foreign_key']}")
                ->whereNull('owner.id')
                ->exists();

            if ($hasOrphan) {
                throw new RuntimeException(
                    "Central source contains orphaned [{$table}] rows that cannot be assigned to a tenant."
                );
            }
        }
    }

    private function assertTenantReferencesAreIsolated(string $tenantId): void
    {
        foreach ($this->manifest->tables() as $table) {
            foreach ($this->manifest->foreignKeys($table) as $column => $referencedTable) {
                $selected = $this->manifest->sourceQuery($table, $tenantId)
                    ->select(['source.id as selected_id', "source.{$column} as foreign_id"]);
                $ownedReferences = $this->manifest->sourceQuery($referencedTable, $tenantId)
                    ->select('source.id as owned_id');

                $base = DB::connection('central')->query()
                    ->fromSub($selected, 'selected')
                    ->leftJoin("{$referencedTable} as referenced", 'referenced.id', '=', 'selected.foreign_id')
                    ->leftJoinSub($ownedReferences, 'owned', 'owned.owned_id', '=', 'selected.foreign_id')
                    ->whereNotNull('selected.foreign_id');

                if ((clone $base)->whereNull('referenced.id')->exists()) {
                    throw new RuntimeException(
                        "Central source contains an orphaned [{$table}.{$column}] reference for this tenant."
                    );
                }

                if ((clone $base)->whereNotNull('referenced.id')->whereNull('owned.owned_id')->exists()) {
                    throw new RuntimeException(
                        "Central source contains a cross-tenant [{$table}.{$column}] reference."
                    );
                }
            }
        }
    }

    /**
     * @param  list<array<string, mixed>>  $columns
     * @return array<string, array<string, mixed>>
     */
    private function columnsByName(array $columns): array
    {
        $indexed = [];

        foreach ($columns as $column) {
            $indexed[(string) $column['name']] = $column;
        }

        ksort($indexed);

        return $indexed;
    }

    /** @param array<string, mixed> $column */
    private function compatibleType(array $column): string
    {
        $typeName = strtolower((string) ($column['type_name'] ?? ''));
        $type = strtolower((string) ($column['type'] ?? $typeName));

        // The central users enum also contains super_admin, which tenant-owned
        // rows are forbidden from using. Enum membership is validated by the
        // destination write; the underlying type must still agree.
        if ($typeName === 'enum' || str_starts_with($type, 'enum(')) {
            return 'enum';
        }

        return preg_replace('/\s+/', ' ', $type) ?: $typeName;
    }

    /**
     * Preserve the attributes which can make an otherwise name-compatible
     * schema unsafe for a resumable data copy.
     *
     * @param  array<string, mixed>  $column
     * @return array<string, mixed>
     */
    private function fingerprintColumn(array $column): array
    {
        return [
            'name' => $column['name'] ?? null,
            'type_name' => $column['type_name'] ?? null,
            'type' => $column['type'] ?? null,
            'nullable' => $column['nullable'] ?? null,
            'default' => $column['default'] ?? null,
            'auto_increment' => $column['auto_increment'] ?? null,
            'collation' => $column['collation'] ?? null,
            'generation' => $column['generation'] ?? null,
        ];
    }
}
