<?php

namespace App\Actions\Imports;

use App\Exceptions\Imports\InventoryImportException;
use App\Models\Category;
use App\Models\Product;
use App\Models\StockLog;
use App\Models\User;
use App\Services\Imports\Adapters\CessnetSqlInventoryImportAdapter;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ImportProductsAction
{
    public const FORMAT = CessnetSqlInventoryImportAdapter::FORMAT;

    public function __construct(private readonly CessnetSqlInventoryImportAdapter $adapter) {}

    public function execute(string $sql, User $actor): array
    {
        try {
            $dataset = $this->adapter->parseContents($sql);
        } catch (InventoryImportException $exception) {
            $this->invalid($exception->getMessage());
        }

        if (! $dataset->isValid()) {
            $this->invalid($dataset->errors[0]->message);
        }

        DB::connection('tenant')->transaction(function () use ($dataset, $actor): void {
            foreach ($dataset->categories as $name) {
                Category::firstOrCreate(['name' => $name]);
            }

            foreach ($dataset->products as $row) {
                $category = $row->category === null
                    ? null
                    : Category::firstOrCreate(['name' => $row->category]);

                $product = Product::create([
                    'category_id' => $category?->id,
                    'sku' => $row->sku,
                    'name' => $row->name,
                    'price' => $row->price,
                    'cost' => $row->cost,
                    'stock' => $row->openingStock,
                    'low_stock_threshold' => $row->lowStockThreshold,
                    'uom' => $row->uom,
                    'alt_uom' => $row->altUom,
                    'alt_factor' => $row->altFactor,
                    'alt_price' => $row->altPrice,
                    'is_active' => true,
                ]);

                if ($product->stock > 0) {
                    StockLog::create([
                        'product_id' => $product->id,
                        'action_by' => $actor->id,
                        'old_stock' => 0,
                        'new_stock' => $product->stock,
                        'qty_changed' => $product->stock,
                        'action_type' => 'import',
                        'note' => 'Imported from '.self::FORMAT,
                    ]);
                }
            }
        });

        return ['categories' => count($dataset->categories), 'products' => count($dataset->products)];
    }

    private function invalid(string $message): never
    {
        throw ValidationException::withMessages(['sql_file' => $message]);
    }
}
