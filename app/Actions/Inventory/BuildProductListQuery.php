<?php

namespace App\Actions\Inventory;

use App\Models\Product;
use Illuminate\Database\Eloquent\Builder;

class BuildProductListQuery
{
    public function execute(array $filters): Builder
    {
        $columns = [
            'sku' => 'products.sku', 'name' => 'products.name',
            'category' => 'sort_categories.name', 'price' => 'products.price',
            'cost' => 'products.cost', 'stock' => 'products.stock', 'uom' => 'products.uom',
        ];
        $search = trim((string) ($filters['q'] ?? ''));
        $sort = $filters['sort'] ?? 'newest';
        $direction = $filters['direction'] ?? 'asc';

        return Product::query()->with('category')->select('products.*')
            ->when(($filters['status'] ?? null) === 'draft', fn (Builder $query) => $query->where('products.is_draft', true))
            ->when(($filters['status'] ?? null) === 'active', fn (Builder $query) => $query->where('products.is_active', true)->where('products.is_draft', false))
            ->when(($filters['status'] ?? null) === 'archived', fn (Builder $query) => $query->where('products.is_active', false)->where('products.is_draft', false))
            ->when(($filters['stock_status'] ?? null) === 'low', fn (Builder $query) => $query
                ->where('products.is_active', true)->where('products.is_draft', false)->where('products.tracks_stock', true)
                ->whereColumn('products.stock', '<=', 'products.low_stock_threshold'))
            ->when($sort === 'category', fn (Builder $query) => $query->leftJoin('categories as sort_categories', 'sort_categories.id', '=', 'products.category_id'))
            ->when($search !== '', function (Builder $query) use ($search): void {
                $term = '%'.$search.'%';
                $query->where(function (Builder $matches) use ($term): void {
                    $matches->where('products.sku', 'like', $term)
                        ->orWhere('products.name', 'like', $term)
                        ->orWhereHas('category', fn (Builder $category) => $category->where('name', 'like', $term));
                });
            })
            ->when(array_key_exists($sort, $columns),
                fn (Builder $query) => $query->orderBy($columns[$sort], $direction)->orderBy('products.id'),
                function (Builder $query) use ($sort): void {
                    if (in_array($sort, ['name_asc', 'name_desc'], true)) {
                        $query->orderBy('products.name', $sort === 'name_asc' ? 'asc' : 'desc')->orderBy('products.id');
                    } else {
                        $query->orderBy('products.created_at', $sort === 'oldest' ? 'asc' : 'desc')->orderBy('products.id', $sort === 'oldest' ? 'asc' : 'desc');
                    }
                });
    }
}
