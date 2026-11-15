<?php

namespace App\Actions\Sales;

use App\Models\Customer;
use App\Models\Product;
use App\Models\Quotation;
use App\Models\User;
use App\Support\Sales\ProductSaleIdentity;
use App\Support\Sales\TenantSalesTax;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class CreateQuotationAction
{
    public function __construct(private readonly TenantSalesTax $tax) {}

    public static function cents(string|int|float $amount): int
    {
        if (! preg_match('/\A(0|[1-9][0-9]{0,7})(?:\.([0-9]{1,2}))?\z/', (string) $amount, $m)) {
            throw ValidationException::withMessages(['cart_items' => 'Enter non-negative amounts with at most two decimal places.']);
        }

        return (int) $m[1] * 100 + (int) str_pad($m[2] ?? '', 2, '0');
    }

    public static function money(int $cents): string
    {
        return sprintf('%d.%02d', intdiv($cents, 100), $cents % 100);
    }

    public function execute(array $data, User $user): Quotation
    {
        Gate::forUser($user)->authorize('create', Quotation::class);

        return DB::connection('tenant')->transaction(function () use ($data, $user): Quotation {
            $products = Product::query()->whereIn('id', array_column($data['cart_items'], 'id'))->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $subtotal = 0;
            $items = [];
            foreach ($data['cart_items'] as $row) {
                $product = $products->get($row['id']);
                if (! $product || ! $product->is_active || $product->is_draft) {
                    throw ValidationException::withMessages(['cart_items' => 'A selected product is unavailable.']);
                }
                $quantity = (int) $row['quantity'];
                if ($quantity < 1 || $quantity > 100000) {
                    throw ValidationException::withMessages(['cart_items' => 'Invalid quantity.']);
                }
                if ($product->tracks_stock && $quantity > $product->stock) {
                    throw ValidationException::withMessages(['cart_items' => $product->name.' has only '.$product->stock.' in stock. Reduce the quantity or choose another item.']);
                }
                $unit = self::cents($product->price);
                $line = $unit * $quantity;
                if ($line > 9999999999 - $subtotal) {
                    throw ValidationException::withMessages(['cart_items' => 'The quotation exceeds the supported amount.']);
                }
                $subtotal += $line;
                $items[] = ['product_id' => $product->id, 'name' => $product->name, 'uom' => $product->uom, 'unit_price' => self::money($unit), 'quantity' => (int) $row['quantity'], 'line_total' => self::money($line), 'identity_version' => ProductSaleIdentity::version($product), 'tracks_stock' => $product->tracks_stock];
            }
            $discountType = $data['discount_type'] ?? 'amount';
            $discountInput = self::cents(($data['discount'] ?? null) ?: '0');
            if ($discountType === 'percent' && $discountInput > 10000) {
                throw ValidationException::withMessages(['discount' => 'The percentage discount may not exceed 100%.']);
            }
            $discount = $discountType === 'percent'
                ? intdiv($subtotal * $discountInput + 5000, 10000)
                : $discountInput;
            $labor = self::cents(($data['labor'] ?? null) ?: '0');
            if ($discount > $subtotal) {
                throw ValidationException::withMessages(['discount' => 'Discount may not exceed the item subtotal.']);
            }
            $base = $subtotal - $discount + $labor;
            if ($base > 9999999999) {
                throw ValidationException::withMessages(['labor' => 'The quotation exceeds the supported amount.']);
            }
            $rate = $this->tax->currentBasisPoints();
            $vat = intdiv($base * $rate + 5000, 10000);
            $total = $base + $vat;
            if ($subtotal > 9999999999 || $total > 9999999999) {
                throw ValidationException::withMessages(['cart_items' => 'The quotation exceeds the supported amount.']);
            }
            $customer = isset($data['customer_id']) ? Customer::query()->findOrFail($data['customer_id']) : null;
            $customerName = trim((string) ($data['customer_name'] ?? ''));
            $quote = Quotation::query()->create(['created_by' => $user->id, 'quote_no' => 'Q-'.Str::ulid(), 'customer_id' => $customer?->id, 'customer_name' => $customerName !== '' ? $customerName : $customer?->name, 'subtotal' => self::money($subtotal), 'discount_amount' => self::money($discount), 'discount_type' => $discountType, 'labor_amount' => self::money($labor), 'vat_amount' => self::money($vat), 'tax_basis_points' => $rate, 'total_amount' => self::money($total), 'status' => 'draft', 'notes' => $data['notes'] ?? null, 'valid_until' => $data['valid_until'] ?? null]);
            $quote->items()->createMany($items);

            return $quote;
        }, 3);
    }
}
