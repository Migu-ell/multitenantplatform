<?php

namespace App\Actions\Sales;

use App\Models\Quotation;
use App\Models\Sale;
use App\Models\User;
use App\Support\Sales\QuotationValidity;
use App\ValueObjects\Sales\QuotationSaleContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class ConvertQuotationAction
{
    public function __construct(private readonly RecordSaleAction $recordSale) {}

    public function execute(Quotation $quotation, array $data, User $user): Sale
    {
        Gate::forUser($user)->authorize('convert', $quotation);

        return DB::connection('tenant')->transaction(function () use ($quotation, $data, $user): Sale {
            $quote = Quotation::query()->whereKey($quotation->id)->lockForUpdate()->firstOrFail();
            if ($quote->converted_sale_id !== null) {
                return Sale::query()->findOrFail($quote->converted_sale_id);
            }
            if ($quote->status !== 'draft' || QuotationValidity::isExpired($quote->valid_until)) {
                throw ValidationException::withMessages(['quotation' => 'This quotation is unavailable or expired. Create a new quotation.']);
            }
            $quote->load('items');
            $lines = [];
            $cart = [];
            foreach ($quote->items as $item) {
                if ($item->product_id === null || $item->identity_version === null) {
                    throw ValidationException::withMessages(['quotation' => 'This quotation has an unverified product snapshot. Create a new quotation.']);
                }
                $lines[$item->product_id] = ['unitPriceCents' => CreateQuotationAction::cents($item->unit_price), 'name' => $item->name, 'uom' => $item->uom, 'identityVersion' => $item->identity_version, 'tracksStock' => $item->tracks_stock];
                $row = ['id' => $item->product_id, 'quantity' => $item->quantity];
                if (array_key_exists($item->product_id, $data['delivery_allocations'] ?? [])) {
                    $row['delivery_allocations'] = array_values(array_filter($data['delivery_allocations'][$item->product_id], fn (array $pick) => (int) $pick['quantity'] > 0));
                }
                $cart[] = $row;
            }
            $context = new QuotationSaleContext($quote->id, $quote->customer_id, CreateQuotationAction::cents($quote->labor_amount), $quote->tax_basis_points, $lines);
            $sale = $this->recordSale->execute(['cart_items' => $cart, 'discount' => $quote->discount_amount, 'discount_type' => 'amount', 'customer_name' => $quote->customer_name, 'amount_paid' => $data['amount_paid'], 'payment_method' => 'cash'], $user, null, $context);
            $quote->update(['status' => 'converted', 'converted_sale_id' => $sale->id]);

            return $sale;
        }, 3);
    }
}
