<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $this->ensureUniqueIndex('products', 'sku', 'products_sku_unique', true);
        $this->ensureUniqueIndex('categories', 'name', 'categories_name_unique', false);
    }

    public function down(): void
    {
        $this->dropExactUniqueIndex('categories', 'name', 'categories_name_unique');
        $this->dropExactUniqueIndex('products', 'sku', 'products_sku_unique');
    }

    private function ensureUniqueIndex(string $table, string $column, string $index, bool $nullable): void
    {
        $definition = $this->indexDefinition($table, $index);
        if ($definition !== []) {
            if ($this->isExactUniqueColumn($definition, $column)) {
                return;
            }

            throw new RuntimeException("Existing index {$index} does not match the required unique {$column} index.");
        }

        if ($this->hasNormalizedDuplicates($table, $column, $nullable)) {
            throw new RuntimeException(
                'Cannot enforce inventory catalog uniqueness until normalized duplicate SKUs or category names are resolved.',
            );
        }

        Schema::table($table, function (Blueprint $blueprint) use ($column, $index): void {
            $blueprint->unique($column, $index);
        });
    }

    private function dropExactUniqueIndex(string $table, string $column, string $index): void
    {
        $definition = $this->indexDefinition($table, $index);
        if ($definition === []) {
            return;
        }
        if (! $this->isExactUniqueColumn($definition, $column)) {
            throw new RuntimeException("Refusing to drop unexpected index {$index}.");
        }

        Schema::table($table, function (Blueprint $blueprint) use ($index): void {
            $blueprint->dropUnique($index);
        });
    }

    /** @return list<object> */
    private function indexDefinition(string $table, string $index): array
    {
        return DB::select(
            <<<'SQL'
                SELECT NON_UNIQUE AS non_unique, COLUMN_NAME AS column_name, SEQ_IN_INDEX AS sequence
                FROM information_schema.STATISTICS
                WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND INDEX_NAME = ?
                ORDER BY SEQ_IN_INDEX
            SQL,
            [$table, $index],
        );
    }

    /** @param list<object> $definition */
    private function isExactUniqueColumn(array $definition, string $column): bool
    {
        return count($definition) === 1
            && (int) $definition[0]->non_unique === 0
            && (string) $definition[0]->column_name === $column
            && (int) $definition[0]->sequence === 1;
    }

    private function hasNormalizedDuplicates(string $table, string $column, bool $nullable): bool
    {
        $query = DB::table($table)
            ->selectRaw("LOWER(TRIM({$column})) AS normalized_value")
            ->groupByRaw("LOWER(TRIM({$column}))")
            ->havingRaw('COUNT(*) > 1');

        if ($nullable) {
            $query->whereNotNull($column);
        }

        return $query->exists();
    }
};
