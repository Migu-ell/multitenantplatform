<?php

namespace App\Http\Controllers\Tenant;

use App\Actions\Inventory\DeliveryLedger;
use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Models\StockDelivery;
use App\Models\User;
use App\Support\Tenancy\StockReviewRules;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class StockDeliveryController extends Controller
{
    public const FILTERS = [
        'all' => 'All remaining stock', 'aged' => 'Aged stock', 'near' => 'Near expiry',
        'expired' => 'Expired', 'missing_received' => 'Received date unknown',
        'missing_expiry' => 'Expiry date missing', 'clearance' => 'Marked for clearance',
    ];

    public function index(Request $request): View
    {
        Gate::authorize('viewAny', Product::class);
        $data = $request->validate([
            'filter' => ['nullable', Rule::in(array_keys(self::FILTERS))],
            'q' => ['nullable', 'string', 'max:100'],
        ]);
        $rules = StockReviewRules::current();
        $filter = $data['filter'] ?? 'all';
        $search = trim($data['q'] ?? '');
        $query = StockDelivery::query()->with('product')->where('remaining_quantity', '>', 0)
            ->whereHas('product', fn (Builder $p) => $p->where('tracks_stock', true));
        if ($search !== '') {
            $term = '%'.$search.'%';
            $query->where(function (Builder $rows) use ($term): void {
                $rows->where('lot_code', 'like', $term)->orWhereHas('product', function (Builder $p) use ($term): void {
                    $p->where(fn (Builder $fields) => $fields->where('name', 'like', $term)->orWhere('sku', 'like', $term));
                });
            });
        }
        $query = $rules->filter($query, $filter);
        $totalUnits = (int) (clone $query)->sum('remaining_quantity');
        $deliveries = $query->orderByRaw('expires_on IS NULL')->orderBy('expires_on')
            ->orderByRaw('received_on IS NULL')->orderBy('received_on')->orderBy('id')->paginate(20)->withQueryString();

        return view('app.products.deliveries.index', [
            'filters' => self::FILTERS, 'rules' => $rules, 'filter' => $filter, 'search' => $search,
            'deliveries' => $deliveries, 'totalUnits' => $totalUnits,
        ]);
    }

    public function show(Product $product, string $delivery): View
    {
        Gate::authorize('view', $product);
        $row = $product->stockDeliveries()->findOrFail($delivery);
        $row->setRelation('product', $product);

        return view('app.products.deliveries.show', [
            'product' => $product, 'delivery' => $row, 'rules' => StockReviewRules::current(),
            'verifiedDeliveries' => $row->verifiedDeliveries()->orderBy('id')->get(),
            'movements' => $row->movements()->with('stockLog.actionBy')->orderByDesc('id')->paginate(15),
        ]);
    }

    public function verify(Request $request, Product $product, string $delivery, DeliveryLedger $ledger): RedirectResponse
    {
        $data = $request->validate([
            'quantity' => ['required', 'integer', 'min:1', 'max:2147483647'],
            'expected_remaining' => ['required', 'integer', 'min:1'],
            'received_on' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:'.now('Asia/Manila')->toDateString()],
            'expires_on' => ['nullable', 'date_format:Y-m-d'], 'lot_code' => ['nullable', 'string', 'max:100'],
        ]);
        $verified = DB::connection('tenant')->transaction(function () use ($request, $product, $delivery, $data, $ledger) {
            [$locked, $row, $owner] = $this->lockForOwner($request, $product, $delivery);
            $ledger->assertBalanced($locked);
            $qty = (int) $data['quantity'];
            if ((int) $data['expected_remaining'] !== $row->remaining_quantity || $qty > $row->remaining_quantity) {
                throw ValidationException::withMessages(['quantity' => 'The remaining quantity changed. Reload the delivery and verify the physical count.']);
            }
            $received = $row->received_on?->toDateString();
            $expiry = $row->expires_on?->toDateString();
            if (($received && isset($data['received_on']) && $data['received_on'] !== $received)
                || ($expiry && isset($data['expires_on']) && $data['expires_on'] !== $expiry)) {
                throw ValidationException::withMessages(['received_on' => 'Only missing dates can be filled in here.']);
            }
            if (! $locked->tracks_expiry && isset($data['expires_on'])) {
                throw ValidationException::withMessages(['expires_on' => 'Enable expiry tracking for this product before entering an expiry date.']);
            }
            if (! ((! $received && isset($data['received_on'])) || (! $expiry && $locked->tracks_expiry && isset($data['expires_on'])))) {
                throw ValidationException::withMessages(['received_on' => 'Enter a verified date that is currently missing.']);
            }
            $received ??= $data['received_on'] ?? null;
            $expiry ??= $data['expires_on'] ?? null;
            if ($expiry && $received && $expiry < $received) {
                throw ValidationException::withMessages(['expires_on' => 'Check the dates: the labelled expiry precedes the received date.']);
            }
            $row->decrement('remaining_quantity', $qty);
            $new = $locked->stockDeliveries()->create([
                'source' => 'verified', 'parent_delivery_id' => $row->id, 'verified_by' => $owner->id,
                'initial_quantity' => $qty, 'remaining_quantity' => $qty, 'received_on' => $received,
                'expires_on' => $expiry, 'lot_code' => $row->lot_code ?? ($data['lot_code'] ?? null),
            ]);
            $ledger->assertBalanced($locked);

            return $new;
        });

        return redirect()->route('app.deliveries.show', [$product, $verified])->with('success', 'Dates verified. Use delivery #'.$verified->id.' for these units.');
    }

    public function clearance(Request $request, Product $product, string $delivery): RedirectResponse
    {
        $data = $request->validate(['clearance_review' => ['required', 'boolean']]);
        DB::connection('tenant')->transaction(function () use ($request, $product, $delivery, $data): void {
            [$locked, $row] = $this->lockForOwner($request, $product, $delivery);
            $row->setRelation('product', $locked);
            if ($data['clearance_review'] && ! StockReviewRules::current()->canMarkForClearance($row)) {
                throw ValidationException::withMessages(['clearance_review' => 'Only eligible aged or near-expiry units can be marked for clearance.']);
            }
            $row->update(['clearance_review' => (bool) $data['clearance_review']]);
        });

        return back()->with('success', 'Clearance review updated.');
    }

    private function lockForOwner(Request $request, Product $product, string $delivery): array
    {
        $owner = User::query()->whereKey($request->user('web')->id)->lockForUpdate()->firstOrFail();
        abort_unless($owner->is_active && $owner->role === 'shop_admin', 403);
        $locked = Product::query()->whereKey($product->id)->lockForUpdate()->firstOrFail();
        $row = $locked->stockDeliveries()->lockForUpdate()->findOrFail($delivery);

        return [$locked, $row, $owner];
    }
}
