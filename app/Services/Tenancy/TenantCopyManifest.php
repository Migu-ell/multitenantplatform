<?php

namespace App\Services\Tenancy;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class TenantCopyManifest
{
    public const QUOTATION_CONVERSION_PHASE = 'quotations.converted_sale_id';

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

    /** @return array{table: string, foreign_key: string}|null */
    public function owner(string $table): ?array
    {
        return $this->definition($table)['owner'] ?? null;
    }

    public function sourceQuery(string $table, string $tenantId): Builder
    {
        $owner = $this->owner($table);
        $query = DB::connection('central')->table("{$table} as source")->select('source.*');

        if ($owner === null) {
            return $query->where('source.tenant_id', $tenantId);
        }

        return $query
            ->join("{$owner['table']} as owner", 'owner.id', '=', "source.{$owner['foreign_key']}")
            ->where('owner.tenant_id', $tenantId);
    }

    /** @return array<string, mixed> */
    public function targetRow(object|array $row, bool $deferConvertedSale = false): array
    {
        $values = (array) $row;
        unset($values['tenant_id']);

        if ($deferConvertedSale && array_key_exists('converted_sale_id', $values)) {
            $values['converted_sale_id'] = null;
        }

        return $values;
    }

    public function schemaVersion(): string
    {
        return hash('sha256', json_encode(self::TABLES, JSON_THROW_ON_ERROR));
    }
}
