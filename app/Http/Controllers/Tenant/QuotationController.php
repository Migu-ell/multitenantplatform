<?php

namespace App\Http\Controllers\Tenant;

use App\Actions\Dashboard\BuildTenantPageSummary;
use App\Actions\Sales\BuildOfflineCatalogAction;
use App\Actions\Sales\ConvertQuotationAction;
use App\Actions\Sales\CreateQuotationAction;
use App\Http\Controllers\Controller;
use App\Http\Requests\Tenant\ConvertQuotationRequest;
use App\Http\Requests\Tenant\StoreQuotationRequest;
use App\Models\Customer;
use App\Models\Product;
use App\Models\Quotation;
use App\Services\Quotations\QuotationPdf;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class QuotationController extends Controller
{
    public function index(Request $request, BuildTenantPageSummary $buildPageSummary)
    {
        Gate::authorize('viewAny', Quotation::class);

        $filters = $request->validate([
            'name' => ['nullable', 'string', 'max:255'],
            'date_from' => ['nullable', 'date_format:Y-m-d'],
            'date_to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:date_from'],
            'status' => ['nullable', Rule::in(['pending', 'converted', 'expired'])],
            'sort' => ['nullable', Rule::in(['newest', 'oldest', 'name_asc', 'name_desc'])],
        ]);
        $query = Quotation::query();
        if (filled($filters['name'] ?? null)) {
            $query->where('customer_name', 'like', '%'.addcslashes(trim($filters['name']), '%_\\').'%');
        }
        if (filled($filters['date_from'] ?? null)) {
            $query->where('created_at', '>=', CarbonImmutable::parse($filters['date_from'], 'Asia/Manila')->startOfDay()->utc());
        }
        if (filled($filters['date_to'] ?? null)) {
            $query->where('created_at', '<=', CarbonImmutable::parse($filters['date_to'], 'Asia/Manila')->endOfDay()->utc());
        }

        $today = CarbonImmutable::now('Asia/Manila')->toDateString();
        match ($filters['status'] ?? null) {
            'pending' => $query->where('status', 'draft')->where(function ($q) use ($today): void {
                $q->whereNull('valid_until')->orWhereDate('valid_until', '>=', $today);
            }),
            'expired' => $query->where('status', 'draft')->whereDate('valid_until', '<', $today),
            'converted' => $query->where('status', 'converted'),
            default => null,
        };

        match ($filters['sort'] ?? 'newest') {
            'oldest' => $query->orderBy('id'),
            'name_asc' => $query->orderBy('customer_name')->orderByDesc('id'),
            'name_desc' => $query->orderByDesc('customer_name')->orderByDesc('id'),
            default => $query->orderByDesc('id'),
        };

        return view('app.quotations.index', [
            'quotations' => $query->paginate(15)->withQueryString(),
            'filters' => $filters,
            'pageSummary' => $buildPageSummary->forPage('quotations'),
        ]);
    }

    public function create()
    {
        Gate::authorize('create', Quotation::class);

        return view('app.quotations.create', ['products' => Product::query()->where('is_active', true)->where('is_draft', false)->orderBy('name')->get(), 'customers' => Customer::query()->orderBy('name')->get()]);
    }

    public function store(StoreQuotationRequest $request, CreateQuotationAction $create)
    {
        $quote = $create->execute($request->validated(), $request->user());

        return redirect()->route('app.quotations.show', $quote)->with('success', 'Quotation saved. Stock is reserved only when converted to a sale.');
    }

    public function show(Quotation $quotation)
    {
        Gate::authorize('view', $quotation);

        $quotation->load(['items', 'convertedSale']);
        $deliveryProducts = Product::query()->whereIn('id', $quotation->items->pluck('product_id')->filter())
            ->with(['stockDeliveries' => fn ($query) => $query->where('remaining_quantity', '>', 0)->orderBy('expires_on')->orderBy('received_on')->orderBy('id')])
            ->get()->mapWithKeys(fn (Product $product) => [$product->id => [
                'id' => (int) $product->id, 'name' => $product->name, 'tracks_stock' => (bool) $product->tracks_stock,
                'tracks_expiry' => (bool) $product->tracks_expiry, 'stock_deliveries' => BuildOfflineCatalogAction::deliveries($product),
            ]]);

        return view('app.quotations.show', compact('quotation', 'deliveryProducts'));
    }

    public function print(Quotation $quotation)
    {
        Gate::authorize('view', $quotation);

        return view('app.quotations.print', ['quotation' => $quotation->load(['items', 'convertedSale']), 'shop' => tenant()]);
    }

    public function pdf(Quotation $quotation, QuotationPdf $quotationPdf): Response
    {
        Gate::authorize('view', $quotation);

        $quotation->loadMissing(['items', 'convertedSale']);
        $filename = preg_replace('/[^A-Za-z0-9-]/', '-', $quotation->quote_no) ?: (string) $quotation->id;

        return response($quotationPdf->render($quotation, tenant()), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="quote-'.$filename.'.pdf"',
            'Cache-Control' => 'private, no-store, max-age=0',
            'Pragma' => 'no-cache',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function convert(ConvertQuotationRequest $request, Quotation $quotation, ConvertQuotationAction $convert)
    {
        $sale = $convert->execute($quotation, $request->validated(), $request->user());

        return redirect()->route('app.quotations.show', $quotation)->with('success', 'Order '.$sale->order_reference.' recorded.');
    }
}
