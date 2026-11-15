<?php

namespace App\Actions\Inventory;

use App\Models\Product;
use App\Models\StockLog;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

final class MoveProductStockAction
{
    public function __construct(private readonly DeliveryLedger $deliveries) {}

    public function execute(Product $product, array $data, User $actor): StockLog
    {
        abort_unless($actor->belongsToCurrentTenant() && $product->belongsToCurrentTenant(), 403);
        $data = Validator::make($data, [
            'movement_type' => ['required', 'in:restock,count_correction'],
            'quantity' => ['required', 'integer', ($data['movement_type'] ?? null) === 'restock' ? 'min:1' : 'min:0', 'max:2147483647'],
            'expected_stock' => ['required', 'integer', 'min:0', 'max:2147483647'],
            'reason' => ['required', 'string', 'min:3', 'max:1000'],
            'received_on' => ['nullable', 'date_format:Y-m-d'],
            'expires_on' => ['nullable', 'date_format:Y-m-d'],
            'lot_code' => ['nullable', 'string', 'max:100'],
            'delivery_allocations' => ['nullable', 'array'],
            'delivery_allocations.*.delivery_id' => ['required', 'integer', 'min:1', 'distinct'],
            'delivery_allocations.*.quantity' => ['required', 'integer', 'min:1'],
        ])->validate();
        $data['reason'] = trim($data['reason']);
        if (mb_strlen($data['reason']) < 3) {
            throw ValidationException::withMessages(['reason' => 'Enter a reason or delivery reference.']);
        }

        return DB::connection('tenant')->transaction(function () use ($product, $data, $actor): StockLog {
            $freshActor = User::query()->whereKey($actor->id)->lockForUpdate()->firstOrFail();
            $locked = Product::query()->whereKey($product->id)->lockForUpdate()->firstOrFail();
            Gate::forUser($freshActor)->authorize($data['movement_type'] === 'restock' ? 'restock' : 'correctStock', $locked);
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
            $this->deliveries->ensureOpening($locked);
            $locked->update(['stock' => $new]);

            $log = StockLog::create([
                'product_id' => $locked->id, 'action_by' => $actor->id,
                'old_stock' => $old, 'new_stock' => $new, 'qty_changed' => $new - $old,
                'action_type' => $data['movement_type'] === 'restock' ? 'restock' : 'manual_adjustment',
                'note' => trim($data['reason']),
            ]);
            if ($new > $old) {
                $this->deliveries->receive($locked, $log, array_intersect_key($data, array_flip(['received_on', 'expires_on', 'lot_code'])), $data['movement_type'] === 'restock' ? 'restock' : 'count_correction');
            } else {
                $this->deliveries->consume($locked, $log, $data['delivery_allocations'] ?? null, now(), false);
            }

            return $log;
        });
    }
}
