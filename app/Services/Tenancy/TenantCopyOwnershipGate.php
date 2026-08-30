<?php

declare(strict_types=1);

namespace App\Services\Tenancy;

use App\Models\Tenant;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

final class TenantCopyOwnershipGate
{
    public function __construct(private readonly TenantCopyManifest $manifest) {}

    public function assertReady(string $sourceConnection = 'central'): void
    {
        $this->assertEveryCentralTableIsClassified($sourceConnection);

        $tenantModel = new Tenant;
        $tenantIds = DB::connection($sourceConnection)
            ->table($tenantModel->getTable())
            ->orderBy((new Tenant)->getTenantKeyName())
            ->pluck((new Tenant)->getTenantKeyName())
            ->map(static fn (mixed $tenantId): string => (string) $tenantId)
            ->all();

        $this->assertUserOwnership($tenantIds, $sourceConnection);
        $this->assertChildOwnership($tenantIds, $sourceConnection);
        $this->assertRootOwnership($tenantIds, $sourceConnection);
        $this->assertReferencesAreIsolated($sourceConnection);
    }

    private function assertEveryCentralTableIsClassified(string $sourceConnection): void
    {
        $connection = DB::connection($sourceConnection);
        $database = $connection->getDatabaseName();
        $actualTables = collect(
            $connection->getSchemaBuilder()->getTableListing($database, false),
        )->map(static fn (string $table): string => Str::afterLast($table, '.'))->all();
        $unclassified = array_values(array_diff($actualTables, $this->manifest->classifiedTables()));

        if ($unclassified !== []) {
            throw new RuntimeException(
                'COPY_PREFLIGHT_UNCLASSIFIED_TABLE: central schema contains an unclassified table.'
            );
        }
    }

    /** @param list<string> $tenantIds */
    private function assertUserOwnership(array $tenantIds, string $sourceConnection): void
    {
        $users = DB::connection($sourceConnection)->table('users');

        if ((clone $users)->where('role', 'super_admin')->whereNotNull('tenant_id')->exists()) {
            throw new RuntimeException(
                'COPY_PREFLIGHT_TENANT_SUPER_ADMIN: a super administrator is bound to a tenant.'
            );
        }

        if ((clone $users)->where('role', '<>', 'super_admin')->whereNull('tenant_id')->exists()) {
            throw new RuntimeException(
                'COPY_PREFLIGHT_UNOWNED_USER: a tenant user has no tenant owner.'
            );
        }

        if ((clone $users)
            ->where('role', '<>', 'super_admin')
            ->whereNotNull('tenant_id')
            ->whereNotIn('tenant_id', $tenantIds)
            ->exists()
        ) {
            throw new RuntimeException(
                'COPY_PREFLIGHT_UNKNOWN_USER_OWNER: a tenant user references an unknown tenant.'
            );
        }
    }

    /** @param list<string> $tenantIds */
    private function assertChildOwnership(array $tenantIds, string $sourceConnection): void
    {
        foreach ($this->manifest->tables() as $table) {
            $owner = $this->manifest->owner($table);

            if ($owner === null) {
                continue;
            }

            $children = DB::connection($sourceConnection)->table("{$table} as child")
                ->leftJoin(
                    "{$owner['table']} as owner",
                    'owner.id',
                    '=',
                    "child.{$owner['foreign_key']}",
                );

            if ((clone $children)->whereNull('owner.id')->exists()) {
                throw new RuntimeException(
                    "COPY_PREFLIGHT_ORPHAN_CHILD: central source contains orphaned [{$table}] rows "
                    .'that cannot be assigned to a tenant.'
                );
            }

            if ((clone $children)->whereNull('owner.tenant_id')->exists()) {
                throw new RuntimeException(
                    "COPY_PREFLIGHT_UNOWNED_CHILD: [{$table}] rows inherit an owner with no tenant."
                );
            }

            if ((clone $children)->whereNotIn('owner.tenant_id', $tenantIds)->exists()) {
                throw new RuntimeException(
                    "COPY_PREFLIGHT_UNKNOWN_CHILD_OWNER: [{$table}] rows inherit an unknown tenant owner."
                );
            }
        }
    }

    /** @param list<string> $tenantIds */
    private function assertRootOwnership(array $tenantIds, string $sourceConnection): void
    {
        foreach ($this->manifest->tables() as $table) {
            if ($table === 'users' || $this->manifest->owner($table) !== null) {
                continue;
            }

            $roots = DB::connection($sourceConnection)->table($table);

            if ((clone $roots)->whereNull('tenant_id')->exists()) {
                throw new RuntimeException(
                    "COPY_PREFLIGHT_UNOWNED_ROOT: tenant-owned [{$table}] rows have no tenant owner."
                );
            }

            if ((clone $roots)->whereNotIn('tenant_id', $tenantIds)->exists()) {
                throw new RuntimeException(
                    "COPY_PREFLIGHT_UNKNOWN_ROOT_OWNER: tenant-owned [{$table}] rows reference an unknown tenant."
                );
            }
        }
    }

    private function assertReferencesAreIsolated(string $sourceConnection): void
    {
        foreach ($this->manifest->tables() as $table) {
            foreach ($this->manifest->foreignKeys($table) as $column => $referencedTable) {
                $selected = $this->ownedRows($table, $sourceConnection, $column);
                $referenced = $this->ownedRows($referencedTable, $sourceConnection);
                $references = DB::connection($sourceConnection)->query()
                    ->fromSub($selected, 'selected')
                    ->leftJoinSub(
                        $referenced,
                        'referenced',
                        'referenced.row_id',
                        '=',
                        'selected.foreign_id',
                    )
                    ->whereNotNull('selected.foreign_id');

                if ((clone $references)->whereNull('referenced.row_id')->exists()) {
                    throw new RuntimeException(
                        'COPY_PREFLIGHT_ORPHAN_REFERENCE: central source contains an orphaned '
                        ."[{$table}.{$column}] reference."
                    );
                }

                if ((clone $references)
                    ->where(function (Builder $query): void {
                        $query->whereNull('referenced.tenant_id')
                            ->orWhereColumn('selected.tenant_id', '<>', 'referenced.tenant_id');
                    })
                    ->exists()
                ) {
                    throw new RuntimeException(
                        'COPY_PREFLIGHT_CROSS_TENANT_REFERENCE: central source contains a cross-tenant '
                        ."[{$table}.{$column}] reference."
                    );
                }
            }
        }
    }

    private function ownedRows(
        string $table,
        string $sourceConnection,
        ?string $foreignColumn = null,
    ): Builder {
        $owner = $this->manifest->owner($table);
        $query = DB::connection($sourceConnection)->table("{$table} as owned_row")
            ->select('owned_row.id as row_id');

        if ($foreignColumn !== null) {
            $query->addSelect("owned_row.{$foreignColumn} as foreign_id");
        }

        if ($owner === null) {
            return $query->addSelect('owned_row.tenant_id');
        }

        return $query
            ->join(
                "{$owner['table']} as ownership_parent",
                'ownership_parent.id',
                '=',
                "owned_row.{$owner['foreign_key']}",
            )
            ->addSelect('ownership_parent.tenant_id');
    }
}
