<?php

namespace App\Actions\Inventory;

use App\Models\Product;
use App\Models\StockDelivery;
use App\Models\StockDeliveryMovement;
use App\Models\StockLog;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

final class DeliveryLedger
{
    public function ensureOpening(Product $product, ?int $openingStock = null): void
    {
        $this->assertTransaction();
        if (! $product->tracks_stock || $product->stockDeliveries()->lockForUpdate()->first(['id']) !== null) {
            return;
        }
        $quantity = $openingStock ?? (int) $product->stock;
        if ($quantity > 0) {
            $product->stockDeliveries()->create(['initial_quantity' => $quantity, 'remaining_quantity' => $quantity, 'source' => 'legacy_opening']);
        }
    }

    public function receive(Product $product, StockLog $log, array $dates = [], string $source = 'restock'): StockDelivery
    {
        $this->assertTransaction();
        $quantity = (int) $log->qty_changed;
        if ($quantity < 1 || ! $this->matchesStockChange($product, $log)) {
            throw ValidationException::withMessages(['quantity' => 'A receipt requires a positive stock movement for this product.']);
        }
        $this->ensureOpening($product, (int) $log->old_stock);
        $dates = Validator::make($dates, [
            'received_on' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:'.now('Asia/Manila')->toDateString()],
            'expires_on' => ['nullable', 'date_format:Y-m-d', ...(! empty($dates['received_on']) ? ['after_or_equal:received_on'] : [])],
            'lot_code' => ['nullable', 'string', 'max:100'],
        ])->validate();
        if ($source === 'restock' && empty($dates['received_on'])) {
            throw ValidationException::withMessages(['received_on' => 'Enter the actual date these units arrived.']);
        }
        if (! $product->tracks_expiry && ! empty($dates['expires_on'])) {
            throw ValidationException::withMessages(['expires_on' => 'Enable expiry tracking before recording a labelled expiry.']);
        }
        $delivery = $product->stockDeliveries()->create([
            ...$dates, 'source' => $source, 'initial_quantity' => $quantity, 'remaining_quantity' => $quantity,
        ]);
        StockDeliveryMovement::create(['stock_delivery_id' => $delivery->id, 'stock_log_id' => $log->id, 'quantity' => $quantity]);
        $this->assertBalanced($product);

        return $delivery;
    }

    public function consume(Product $product, StockLog $log, ?array $allocations, CarbonInterface|string|null $occurredAt = null, bool $sale = true): void
    {
        $this->assertTransaction();
        $quantity = -(int) $log->qty_changed;
        if ($quantity < 1 || ! $this->matchesStockChange($product, $log)) {
            $this->fail('The outward delivery movement does not match this product.');
        }
        $this->ensureOpening($product, (int) $log->old_stock);
        if ($allocations === null || $allocations === []) {
            $rows = $product->stockDeliveries()->orderBy('id')->limit(2)->lockForUpdate()->get();
            $legacy = $rows->filter(fn (StockDelivery $row) => $row->remaining_quantity > 0);
            if ($product->tracks_expiry || $rows->count() !== 1 || $legacy->count() !== 1
                || $legacy->first()->source !== 'legacy_opening' || $legacy->first()->received_on !== null || $legacy->first()->expires_on !== null) {
                $this->fail('Select the deliveries physically picked. Saved stock needs review before it can be deducted.');
            }
            $allocations = [['delivery_id' => $legacy->first()->id, 'quantity' => $quantity]];
        }
        $allocations = Validator::make(['delivery_allocations' => $allocations], [
            'delivery_allocations' => ['required', 'array', 'min:1'],
            'delivery_allocations.*.delivery_id' => ['required', 'integer', 'min:1', 'distinct'],
            'delivery_allocations.*.quantity' => ['required', 'integer', 'min:1', 'max:2147483647'],
        ])->validate()['delivery_allocations'];
        if (array_sum(array_column($allocations, 'quantity')) !== $quantity) {
            $this->fail('Selected delivery quantities must equal the physical units being removed.');
        }
        $rows = $product->stockDeliveries()->whereIn('id', array_column($allocations, 'delivery_id'))
            ->where('remaining_quantity', '>', 0)->orderBy('id')->lockForUpdate()->get();
        $day = CarbonImmutable::parse($occurredAt ?? now())->setTimezone('Asia/Manila')->toDateString();
        foreach ($allocations as $pick) {
            $row = $rows->firstWhere('id', (int) $pick['delivery_id']);
            if ($row === null || $row->remaining_quantity < (int) $pick['quantity']) {
                $this->fail('A selected delivery has insufficient units. Review the physical pick; another delivery will not be substituted.');
            }
            if ($sale && (($row->received_on !== null && $row->received_on->toDateString() > $day)
                || ($row->expires_on !== null && $row->expires_on->toDateString() < $day)
                || ($product->tracks_expiry && $row->expires_on === null))) {
                $this->fail('A selected delivery was not eligible on the sale date. Verify receipt and expiry dates before selling it.');
            }
            $row->update(['remaining_quantity' => $row->remaining_quantity - (int) $pick['quantity']]);
            StockDeliveryMovement::create(['stock_delivery_id' => $row->id, 'stock_log_id' => $log->id, 'quantity' => -(int) $pick['quantity']]);
        }
        $this->assertBalanced($product);
    }

    public function assertBalanced(Product $product): void
    {
        $quantity = $product->stockDeliveries()->where('remaining_quantity', '>', 0)
            ->lockForUpdate()->pluck('remaining_quantity')->sum();
        if ((int) $quantity !== (int) $product->stock) {
            $this->fail('Stock and delivery balances differ. Ask the shop owner to reconcile this product.');
        }
    }

    private function matchesStockChange(Product $product, StockLog $log): bool
    {
        return $product->tracks_stock && $log->exists && (int) $log->product_id === (int) $product->id
            && (int) $log->new_stock === (int) $product->stock
            && (int) $log->old_stock + (int) $log->qty_changed === (int) $log->new_stock;
    }

    private function assertTransaction(): void
    {
        if (DB::connection('tenant')->transactionLevel() < 1) {
            throw new \LogicException('Delivery writes require the caller stock transaction and product lock.');
        }
    }

    private function fail(string $message): never
    {
        throw ValidationException::withMessages(['delivery_allocations' => $message]);
    }
}
