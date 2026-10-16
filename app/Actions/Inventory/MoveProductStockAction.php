<?php

namespace App\Actions\Inventory;

use App\Models\Product;
use App\Models\StockLog;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

final class MoveProductStockAction
{
    public function execute(Product $product, array $data, User $actor): StockLog
    {
        Gate::forUser($actor)->authorize('update', $product);

        return DB::connection('tenant')->transaction(function () use ($product, $data, $actor): StockLog {
            $locked = Product::query()->whereKey($product->id)->lockForUpdate()->firstOrFail();
            if (! $locked->tracks_stock) {
                throw ValidationException::withMessages(['quantity' => 'Services do not track stock.']);
            }
            $old = (int) $locked->stock;
            if ($old !== (int) $data['expected_stock']) {
                throw ValidationException::withMessages(['expected_stock' => 'Stock changed after this page opened. Reload and review the current count before submitting again.']);
            }
            $new = $data['movement_type'] === 'restock' ? $old + (int) $data['quantity'] : (int) $data['quantity'];
            if ($new > 2147483647 || $new === $old) {
                throw ValidationException::withMessages(['quantity' => 'Enter a different count within the stock limit.']);
            }
            $locked->update(['stock' => $new]);

            return StockLog::create([
                'product_id' => $locked->id, 'action_by' => $actor->id,
                'old_stock' => $old, 'new_stock' => $new, 'qty_changed' => $new - $old,
                'action_type' => $data['movement_type'] === 'restock' ? 'restock' : 'manual_adjustment',
                'note' => trim($data['reason']),
            ]);
        });
    }
}
