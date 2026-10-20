<?php

namespace App\Services\Tenancy;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class TenantCopyManifest
{
    public const QUOTATION_CONVERSION_PHASE = 'quotations.converted_sale_id';

    public const CLASS_TENANT_ROOT = 'tenant_owned_root';

    public const CLASS_INHERITED_CHILD = 'inherited_child';

    public const CLASS_CENTRAL_ONLY = 'central_only';

    public const CLASS_EPHEMERAL = 'ephemeral';

    /** @var list<string> */
    private const TARGET_ONLY_TABLES = [
        'inventory_import_batches',
    ];

    /**
     * The order is also the only permitted insert order.
     *
     * @var array<string, array{owner?: array{table: string, foreign_key: string}, foreign_keys: array<string, string>}>
     */
    private const TABLES = [
        'users' => ['foreign_keys' => []],
        'categories' => ['foreign_keys' => []],
        'customers' => ['foreign_keys' => []],
        'products' => ['foreign_keys' => ['category_id' => 'categories']],
        'quotations' => ['foreign_keys' => [
            'customer_id' => 'customers',
            'created_by' => 'users',
            'converted_sale_id' => 'sales',
        ]],
        'quotation_items' => [
            'owner' => ['table' => 'quotations', 'foreign_key' => 'quotation_id'],
            'foreign_keys' => ['quotation_id' => 'quotations', 'product_id' => 'products'],
        ],
        'sales' => ['foreign_keys' => [
            'cashier_id' => 'users',
            'customer_id' => 'customers',
            'quotation_id' => 'quotations',
        ]],
        'sale_items' => [
            'owner' => ['table' => 'sales', 'foreign_key' => 'sale_id'],
            'foreign_keys' => ['sale_id' => 'sales', 'product_id' => 'products'],
        ],
        'repair_jobs' => ['foreign_keys' => [
            'technician_id' => 'users',
            'customer_id' => 'customers',
        ]],
        'repair_items' => [
            'owner' => ['table' => 'repair_jobs', 'foreign_key' => 'repair_job_id'],
            'foreign_keys' => ['repair_job_id' => 'repair_jobs', 'product_id' => 'products'],
        ],
        'stock_logs' => ['foreign_keys' => ['product_id' => 'products', 'action_by' => 'users']],
        'packages' => ['foreign_keys' => []],
        'package_items' => [
            'owner' => ['table' => 'packages', 'foreign_key' => 'package_id'],
            'foreign_keys' => ['package_id' => 'packages', 'product_id' => 'products'],
        ],
    ];

    /**
     * Final physical constraints after every tenant migration has run.
     *
     * @var array<string, array{
     *     column: string,
     *     referenced_table: string,
     *     referenced_column: string,
     *     update_rule: string,
     *     delete_rule: string
     * }>
     */
    private const FOREIGN_KEY_CONSTRAINTS = [
        'products.category_id' => ['column' => 'category_id', 'referenced_table' => 'categories', 'referenced_column' => 'id', 'update_rule' => 'NO ACTION', 'delete_rule' => 'SET NULL'],
        'quotations.customer_id' => ['column' => 'customer_id', 'referenced_table' => 'customers', 'referenced_column' => 'id', 'update_rule' => 'NO ACTION', 'delete_rule' => 'SET NULL'],
        'quotations.created_by' => ['column' => 'created_by', 'referenced_table' => 'users', 'referenced_column' => 'id', 'update_rule' => 'NO ACTION', 'delete_rule' => 'SET NULL'],
        'quotations.converted_sale_id' => ['column' => 'converted_sale_id', 'referenced_table' => 'sales', 'referenced_column' => 'id', 'update_rule' => 'NO ACTION', 'delete_rule' => 'SET NULL'],
        'quotation_items.quotation_id' => ['column' => 'quotation_id', 'referenced_table' => 'quotations', 'referenced_column' => 'id', 'update_rule' => 'NO ACTION', 'delete_rule' => 'CASCADE'],
        'quotation_items.product_id' => ['column' => 'product_id', 'referenced_table' => 'products', 'referenced_column' => 'id', 'update_rule' => 'NO ACTION', 'delete_rule' => 'SET NULL'],
        'sales.cashier_id' => ['column' => 'cashier_id', 'referenced_table' => 'users', 'referenced_column' => 'id', 'update_rule' => 'NO ACTION', 'delete_rule' => 'SET NULL'],
        'sales.customer_id' => ['column' => 'customer_id', 'referenced_table' => 'customers', 'referenced_column' => 'id', 'update_rule' => 'NO ACTION', 'delete_rule' => 'SET NULL'],
        'sales.quotation_id' => ['column' => 'quotation_id', 'referenced_table' => 'quotations', 'referenced_column' => 'id', 'update_rule' => 'NO ACTION', 'delete_rule' => 'SET NULL'],
        'sale_items.sale_id' => ['column' => 'sale_id', 'referenced_table' => 'sales', 'referenced_column' => 'id', 'update_rule' => 'NO ACTION', 'delete_rule' => 'CASCADE'],
        'sale_items.product_id' => ['column' => 'product_id', 'referenced_table' => 'products', 'referenced_column' => 'id', 'update_rule' => 'NO ACTION', 'delete_rule' => 'SET NULL'],
        'repair_jobs.technician_id' => ['column' => 'technician_id', 'referenced_table' => 'users', 'referenced_column' => 'id', 'update_rule' => 'NO ACTION', 'delete_rule' => 'SET NULL'],
        'repair_jobs.customer_id' => ['column' => 'customer_id', 'referenced_table' => 'customers', 'referenced_column' => 'id', 'update_rule' => 'NO ACTION', 'delete_rule' => 'SET NULL'],
        'repair_items.repair_job_id' => ['column' => 'repair_job_id', 'referenced_table' => 'repair_jobs', 'referenced_column' => 'id', 'update_rule' => 'NO ACTION', 'delete_rule' => 'CASCADE'],
        'repair_items.product_id' => ['column' => 'product_id', 'referenced_table' => 'products', 'referenced_column' => 'id', 'update_rule' => 'NO ACTION', 'delete_rule' => 'SET NULL'],
        'stock_logs.product_id' => ['column' => 'product_id', 'referenced_table' => 'products', 'referenced_column' => 'id', 'update_rule' => 'NO ACTION', 'delete_rule' => 'CASCADE'],
        'stock_logs.action_by' => ['column' => 'action_by', 'referenced_table' => 'users', 'referenced_column' => 'id', 'update_rule' => 'NO ACTION', 'delete_rule' => 'SET NULL'],
        'stock_logs.inventory_import_batch_id' => ['column' => 'inventory_import_batch_id', 'referenced_table' => 'inventory_import_batches', 'referenced_column' => 'id', 'update_rule' => 'NO ACTION', 'delete_rule' => 'RESTRICT'],
        'package_items.package_id' => ['column' => 'package_id', 'referenced_table' => 'packages', 'referenced_column' => 'id', 'update_rule' => 'NO ACTION', 'delete_rule' => 'CASCADE'],
        'package_items.product_id' => ['column' => 'product_id', 'referenced_table' => 'products', 'referenced_column' => 'id', 'update_rule' => 'NO ACTION', 'delete_rule' => 'CASCADE'],
        'inventory_import_batches.actor_id' => ['column' => 'actor_id', 'referenced_table' => 'users', 'referenced_column' => 'id', 'update_rule' => 'NO ACTION', 'delete_rule' => 'SET NULL'],
    ];

    /** @var array<string, list<string>> */
    private const DECIMAL_COLUMNS = [
        'products' => ['price', 'cost', 'alt_factor', 'alt_price'],
        'quotations' => ['subtotal', 'discount_amount', 'labor_amount', 'total_amount'],
        'quotation_items' => ['unit_price', 'line_total'],
        'sales' => ['subtotal', 'discount_amount', 'vat_amount', 'total_amount', 'amount_paid', 'change_amount'],
        'sale_items' => ['unit_price', 'line_total'],
        'repair_jobs' => ['estimated_cost', 'final_cost'],
        'repair_items' => ['unit_price', 'line_total'],
        'packages' => ['price'],
        'package_items' => ['quantity', 'unit_price', 'line_total'],
    ];

    /**
     * Destination metadata introduced after the legacy central schema froze.
     * These columns must remain nullable so legacy rows can be copied without
     * fabricating client-side operation identity.
     *
     * @var array<string, array<string, array{type: string, unique: bool}>>
     */
    private const TARGET_ONLY_COLUMNS = [
        'sales' => [
            'client_operation_id' => ['type' => 'char(36)', 'unique' => true],
            'client_payload_hash' => ['type' => 'char(64)', 'unique' => false],
        ],
        'stock_logs' => [
            'inventory_import_batch_id' => ['type' => 'char(36)', 'unique' => false],
        ],
    ];

    /** @var array<string, array<string, string>> */
    private const SOURCE_ONLY_COLUMNS = [
        'users' => ['ui_theme' => 'varchar(32)'],
    ];

    /** @var list<string> */
    private const CENTRAL_ONLY_TABLES = [
        'migrations',
        'tenants',
        'domains',
        'tenant_data_copies',
        'tenant_provisioning_attempts',
        'tenant_database_credentials',
        'tenant_cutover_evidences',
        'tenant_schema_deployments',
        'tenant_activity_logs',
        'backup_runs',
        'backup_artifacts',
        'restore_drills',
    ];

    /** @var list<string> */
    private const EPHEMERAL_TABLES = [
        'password_reset_tokens',
        'sessions',
        'cache',
        'cache_locks',
        'jobs',
        'job_batches',
        'failed_jobs',
    ];

    /** @return list<string> */
    public function tables(): array
    {
        return array_keys(self::TABLES);
    }

    /** @return list<string> */
    public function tablesInReverse(): array
    {
        return array_reverse($this->tables());
    }

    /** @return array<string, string> */
    public function classifications(): array
    {
        $businessTables = [];

        foreach ($this->tables() as $table) {
            $businessTables[$table] = $this->owner($table) === null
                ? self::CLASS_TENANT_ROOT
                : self::CLASS_INHERITED_CHILD;
        }

        return $businessTables
            + array_fill_keys(self::CENTRAL_ONLY_TABLES, self::CLASS_CENTRAL_ONLY)
            + array_fill_keys(self::EPHEMERAL_TABLES, self::CLASS_EPHEMERAL);
    }

    /** @return list<string> */
    public function classifiedTables(): array
    {
        return array_keys($this->classifications());
    }

    /** @return list<string> */
    public function targetOnlyTables(): array
    {
        return self::TARGET_ONLY_TABLES;
    }

    /** @return array{owner?: array{table: string, foreign_key: string}, foreign_keys: array<string, string>} */
    public function definition(string $table): array
    {
        if (! isset(self::TABLES[$table])) {
            throw new InvalidArgumentException("Unknown tenant-copy table [{$table}].");
        }

        return self::TABLES[$table];
    }

    /** @return array<string, string> */
    public function foreignKeys(string $table): array
    {
        return $this->definition($table)['foreign_keys'];
    }

    /** @return array<string, array{column: string, referenced_table: string, referenced_column: string, update_rule: string, delete_rule: string}> */
    public function foreignKeyConstraints(): array
    {
        return self::FOREIGN_KEY_CONSTRAINTS;
    }

    /** @return array<string, list<string>> */
    public function decimalColumns(): array
    {
        return self::DECIMAL_COLUMNS;
    }

    /** @return array<string, array{type: string, unique: bool}> */
    public function targetOnlyColumns(string $table): array
    {
        $this->definition($table);

        return self::TARGET_ONLY_COLUMNS[$table] ?? [];
    }

    /** @return array<string, string> */
    public function sourceOnlyColumns(string $table): array
    {
        $this->definition($table);

        return self::SOURCE_ONLY_COLUMNS[$table] ?? [];
    }

    /** @return array{table: string, foreign_key: string}|null */
    public function owner(string $table): ?array
    {
        return $this->definition($table)['owner'] ?? null;
    }

    public function sourceQuery(
        string $table,
        string $tenantId,
        string $connectionName = 'central',
    ): Builder {
        $owner = $this->owner($table);
        $query = DB::connection($connectionName)->table("{$table} as source")->select('source.*');

        if ($owner === null) {
            return $query->where('source.tenant_id', $tenantId);
        }

        return $query
            ->join("{$owner['table']} as owner", 'owner.id', '=', "source.{$owner['foreign_key']}")
            ->where('owner.tenant_id', $tenantId);
    }

    /** @return array<string, mixed> */
    public function targetRow(object|array $row, bool $deferConvertedSale = false, ?string $table = null): array
    {
        $values = (array) $row;
        unset($values['tenant_id']);

        if ($table !== null) {
            foreach (array_keys($this->sourceOnlyColumns($table)) as $column) {
                unset($values[$column]);
            }
        }

        if ($deferConvertedSale && array_key_exists('converted_sale_id', $values)) {
            $values['converted_sale_id'] = null;
        }

        return $values;
    }

    /** @return array<string, mixed> */
    public function comparableTargetRow(string $table, object|array $row): array
    {
        $values = (array) $row;

        foreach (array_keys($this->targetOnlyColumns($table)) as $column) {
            if (($values[$column] ?? null) !== null) {
                throw new InvalidArgumentException(
                    "Copied legacy row contains destination-only metadata [{$table}.{$column}]."
                );
            }

            unset($values[$column]);
        }

        return $values;
    }

    public function schemaVersion(): string
    {
        return hash('sha256', json_encode([
            'tables' => self::TABLES,
            'foreign_key_constraints' => self::FOREIGN_KEY_CONSTRAINTS,
            'decimal_columns' => self::DECIMAL_COLUMNS,
            'target_only_columns' => self::TARGET_ONLY_COLUMNS,
            'source_only_columns' => self::SOURCE_ONLY_COLUMNS,
            'target_only_tables' => self::TARGET_ONLY_TABLES,
        ], JSON_THROW_ON_ERROR));
    }
}
