<?php

namespace App\Http\Controllers\Tenant;

use App\Actions\Dashboard\BuildTenantPageSummary;
use App\Actions\Sales\ProcessRmaClaimAction;
use App\Http\Controllers\Controller;
use App\Http\Requests\Tenant\RecordManufacturerReviewRequest;
use App\Http\Requests\Tenant\ReleaseRmaClaimRequest;
use App\Http\Requests\Tenant\ResolveRmaClaimRequest;
use App\Http\Requests\Tenant\StoreRmaClaimRequest;
use App\Models\HistoricalImportRecord;
use App\Models\Product;
use App\Models\RmaClaim;
use App\Models\Sale;
use App\Support\Sales\OrderReference;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

class RmaController extends Controller
{
    public function index(Request $request, BuildTenantPageSummary $buildPageSummary)
    {
        Gate::authorize('viewAny', RmaClaim::class);
        $intakeEnabled = RmaClaim::intakeReady();
        $filters = $request->validate([
            'q' => ['required_if:receipt_scope,imported', 'nullable', 'string', 'max:191'],
            'receipt_scope' => ['nullable', 'in:native,imported'],
            'source_system' => ['required_if:receipt_scope,imported', 'nullable', 'string', 'max:64'],
            'claim_q' => ['nullable', 'string', 'max:150'],
            'status' => ['nullable', 'in:pending,rejected,refunded,replaced'],
            'manufacturer_status' => ['nullable', 'in:not_sent,awaiting_review,approved,rejected'],
            'sort' => ['nullable', 'in:newest,oldest'],
            'claims_per_page' => ['nullable', 'in:10,15,25,50'],
        ]);
        $search = trim($filters['q'] ?? '');
        $receiptScope = $filters['receipt_scope'] ?? 'native';
        $importedSalesSources = HistoricalImportRecord::query()->where('kind', 'sales')
            ->distinct()->orderBy('source_system')->limit(50)->pluck('source_system');
        $importedReceipt = $receiptScope === 'imported' && $search !== ''
            ? HistoricalImportRecord::query()->where('kind', 'sales')
                ->where('source_system', $filters['source_system'])->where('source_id', $search)
                ->first(['source_system', 'source_id', 'target_id'])
            : null;
        $reference = OrderReference::normalize($search);
        $referenceId = OrderReference::saleId($reference);
        $referencedSale = $referenceId !== null ? Sale::find($referenceId) : null;
        $exactReferenceId = $referencedSale?->order_reference === $reference ? $referenceId : null;
        $receipt = ltrim($search, '#');
        $sales = Sale::with(['customer', 'cashier', 'items.claims'])
            ->when($receiptScope === 'imported',
                fn ($query) => $query->whereKey($importedReceipt?->target_id ?? 0),
                fn ($query) => $query->when($search === '' || str_starts_with($reference, 'ORD-'),
                    fn ($query) => $query->whereKey($exactReferenceId ?? 0),
                    function ($query) use ($receipt): void {
                        if (ctype_digit($receipt)) {
                            $query->whereKey($receipt);
                        } else {
                            $query->where('client_operation_id', strtolower($receipt));
                        }
                    }))
            ->latestOccurrence()->paginate(10, ['*'], 'receipts_page')->withQueryString();
        foreach ($sales as $sale) {
            foreach ($sale->items as $item) {
                $item->setRelation('sale', $sale);
            }
        }
        $claimSearch = trim($filters['claim_q'] ?? '');
        $claimReference = OrderReference::normalize($claimSearch);
        $claimReferenceId = OrderReference::saleId($claimReference);
        $claimSale = $claimReferenceId !== null ? Sale::find($claimReferenceId) : null;
        $exactClaimSaleId = $claimSale?->order_reference === $claimReference ? $claimReferenceId : null;
        $claimReceipt = ltrim($claimSearch, '#');
        $direction = ($filters['sort'] ?? 'newest') === 'oldest' ? 'asc' : 'desc';
        $claims = RmaClaim::with(['item.sale.customer', 'resolver'])
            ->when($filters['status'] ?? null, fn ($query, $status) => $query->where('status', $status))
            ->when($filters['manufacturer_status'] ?? null, fn ($query, $status) => $query->where('manufacturer_status', $status))
            ->when($claimSearch !== '', function ($query) use ($claimSearch, $claimReference, $exactClaimSaleId, $claimReceipt): void {
                $query->where(function ($query) use ($claimSearch, $claimReference, $exactClaimSaleId, $claimReceipt): void {
                    if (str_starts_with($claimReference, 'ORD-')) {
                        $query->whereHas('item', fn ($item) => $item->where('sale_id', $exactClaimSaleId ?? 0));

                        return;
                    }
                    if (ctype_digit($claimReceipt)) {
                        $query->whereKey($claimReceipt)
                            ->orWhereHas('item', fn ($item) => $item->where('sale_id', $claimReceipt));

                        return;
                    }
                    $query->whereHas('item.sale', fn ($sale) => $sale->where('purchaser_name', 'like', '%'.$claimSearch.'%')
                        ->orWhere('client_operation_id', strtolower($claimReceipt)))
                        ->orWhereHas('item.sale.customer', fn ($customer) => $customer->where('name', 'like', '%'.$claimSearch.'%'))
                        ->orWhereHas('item', fn ($item) => $item->where('name', 'like', '%'.$claimSearch.'%'));
                });
            })
            ->orderBy('created_at', $direction)->orderBy('id', $direction)
            ->paginate((int) ($filters['claims_per_page'] ?? 10), ['*'], 'claims_page')
            ->withQueryString()->fragment('claims-heading');

        $pageSummary = $buildPageSummary->forPage('warranty');

        return view('app.rma.index', compact('sales', 'claims', 'search', 'receiptScope', 'importedSalesSources', 'importedReceipt', 'intakeEnabled', 'pageSummary'));
    }

    public function store(StoreRmaClaimRequest $request, ProcessRmaClaimAction $process)
    {
        if (! RmaClaim::intakeReady() && $request->exists('submission_uuid')) {
            throw new ConflictHttpException('The claim form changed. Reload it before filing.');
        }
        $claim = $process->create($request->validated(), $request->user());

        return redirect()->route('app.rma.show', $claim)->with('success', 'Warranty claim opened. Review the item before recording an outcome.');
    }

    public function show(RmaClaim $claim, ProcessRmaClaimAction $process)
    {
        Gate::authorize('view', $claim);
        $intakeEnabled = RmaClaim::intakeReady();
        $releaseEnabled = RmaClaim::releaseReady();
        $claim->load(['item.sale.customer', 'creator', 'resolver', 'releaser']);
        $products = Product::where('is_active', true)->where('tracks_stock', true)->orderBy('name')->get(['id', 'name', 'sku', 'stock']);
        $maximumRefund = ProcessRmaClaimAction::money($process->maximumRefundCents($claim->item, $claim->quantity));

        return view('app.rma.show', compact('claim', 'products', 'maximumRefund', 'intakeEnabled', 'releaseEnabled'));
    }

    public function resolve(ResolveRmaClaimRequest $request, RmaClaim $claim, ProcessRmaClaimAction $process)
    {
        $process->resolve($claim, $request->validated(), $request->user());

        return redirect()->route('app.rma.show', $claim)->with('success', 'RMA outcome recorded. The original sale is preserved.');
    }

    public function release(ReleaseRmaClaimRequest $request, RmaClaim $claim, ProcessRmaClaimAction $process)
    {
        $process->release($claim, $request->user());

        return redirect()->route('app.rma.show', $claim)->with('success', 'Replacement handover recorded.');
    }

    public function recordManufacturerReview(RecordManufacturerReviewRequest $request, RmaClaim $claim, ProcessRmaClaimAction $process)
    {
        $process->recordManufacturerReview($claim, $request->validated(), $request->user());

        return redirect()->route('app.rma.show', $claim)->with('success', 'Manufacturer review updated. The customer outcome is recorded separately.');
    }
}
