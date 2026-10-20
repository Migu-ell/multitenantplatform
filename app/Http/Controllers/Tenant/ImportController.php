<?php

declare(strict_types=1);

namespace App\Http\Controllers\Tenant;

use App\Actions\Imports\ConfirmInventoryImportAction;
use App\Actions\Imports\PrepareInventoryImportAction;
use App\Actions\Imports\UploadInventoryImportAction;
use App\Enums\InventoryImportBatchStatus;
use App\Enums\InventoryImportDuplicateStrategy;
use App\Exceptions\Imports\InventoryImportException;
use App\Exceptions\Imports\InventoryImportWorkflowException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Tenant\ConfirmInventoryImportRequest;
use App\Http\Requests\Tenant\ImportProductsRequest;
use App\Models\InventoryImportBatch;
use App\Services\Imports\InventoryImportPresenter;
use App\Services\Imports\ProductImportTemplate;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

final class ImportController extends Controller
{
    public function form(): View
    {
        Gate::authorize('create', InventoryImportBatch::class);

        $recentBatches = InventoryImportBatch::query()
            ->latest()
            ->limit(8)
            ->get(['id', 'status', 'total_rows', 'created_rows', 'updated_rows', 'skipped_rows', 'created_at']);

        return view('app.products.import', [
            'recentBatches' => $recentBatches,
            'uploadToken' => (string) Str::uuid(),
            'formatFields' => $this->mappingFields(),
            'maximumMegabytes' => (int) ceil(
                (int) config('imports.inventory.max_file_bytes', 10 * 1024 * 1024) / 1024 / 1024,
            ),
        ]);
    }

    public function import(
        ImportProductsRequest $request,
        UploadInventoryImportAction $uploadInventory,
        PrepareInventoryImportAction $prepareInventory,
        ProductImportTemplate $template,
    ): RedirectResponse {
        $batch = null;
        try {
            $format = $template->inspect($request->file('inventory_file'));
            $batch = $uploadInventory->execute(
                $request->file('inventory_file'),
                $request->user(),
                $request->string('upload_token')->value(),
            );

            if ($batch->status === InventoryImportBatchStatus::Uploaded) {
                $batch = $prepareInventory->prepareExisting(
                    $batch,
                    InventoryImportDuplicateStrategy::Fail,
                    $format['mapping'],
                    $format['worksheet'],
                    (int) $batch->version,
                );
            }

            return redirect()->route('app.products.import.show', $batch);
        } catch (InventoryImportException|InventoryImportWorkflowException $exception) {
            if ($batch instanceof InventoryImportBatch) {
                return redirect()->route('app.products.import.show', $batch)
                    ->with('error', $exception->getMessage());
            }

            return back()->withInput()->with('error', $exception->getMessage());
        } catch (Throwable $exception) {
            $this->reportFailure($request, $exception, 'upload_failed');

            return back()->withInput()->with(
                'error',
                'The inventory file could not be stored safely. Check the file and try again.',
            );
        }
    }

    public function mapping(
        InventoryImportBatch $batch,
    ): RedirectResponse {
        Gate::authorize('view', $batch);

        return redirect()->route('app.products.import.show', $batch);
    }

    public function prepare(
        InventoryImportBatch $batch,
    ): void {
        Gate::authorize('update', $batch);
        abort(404);
    }

    public function show(
        Request $request,
        InventoryImportBatch $batch,
        InventoryImportPresenter $presenter,
    ): View {
        Gate::authorize('view', $batch);

        return view('app.products.import-status', [
            'batch' => $batch,
            'import' => $presenter->viewData($batch),
            'confirmationToken' => (string) Str::uuid(),
        ]);
    }

    public function confirm(
        ConfirmInventoryImportRequest $request,
        InventoryImportBatch $batch,
        ConfirmInventoryImportAction $confirmInventory,
    ): RedirectResponse {
        Gate::authorize('update', $batch);

        try {
            $strategy = InventoryImportDuplicateStrategy::from(
                $request->string('duplicate_strategy')->value(),
            );
            $result = $confirmInventory->execute(
                (string) $batch->getKey(),
                $request->user(),
                $strategy,
                $request->integer('batch_version'),
                $request->string('confirmation_token')->value(),
            );
            request()->attributes->set('tenant_activity_outcome', $result['queued'] ? 'queued' : 'completed');

            return redirect()->route('app.products.import.show', $batch)->with(
                'success',
                $result['queued']
                    ? 'The import is queued. This page will update when processing finishes.'
                    : 'The inventory import completed.',
            );
        } catch (InventoryImportWorkflowException $exception) {
            return redirect()->route('app.products.import.show', $batch)
                ->with('error', $exception->getMessage());
        } catch (Throwable $exception) {
            $this->reportFailure($request, $exception, 'confirm_failed', $batch);

            return redirect()->route('app.products.import.show', $batch)
                ->with('error', 'The inventory import could not be started safely.');
        }
    }

    public function status(
        Request $request,
        InventoryImportBatch $batch,
        InventoryImportPresenter $presenter,
    ): JsonResponse {
        Gate::authorize('view', $batch);

        return response()->json(['data' => $presenter->viewData($batch)]);
    }

    public function report(
        Request $request,
        InventoryImportBatch $batch,
        InventoryImportPresenter $presenter,
    ): StreamedResponse {
        Gate::authorize('view', $batch);
        $data = $presenter->viewData($batch);
        abort_unless($data['terminal'], 404);

        return response()->streamDownload(function () use ($data): void {
            $stream = fopen('php://output', 'wb');
            if ($stream === false) {
                return;
            }

            fputcsv($stream, ['Metric', 'Count']);
            foreach ([
                'Total source rows' => $data['total_rows'],
                'Valid rows' => $data['valid_rows'],
                'Invalid rows' => $data['invalid_rows'],
                'Created products' => $data['created_rows'],
                'Updated products' => $data['updated_rows'],
                'Skipped products' => $data['skipped_rows'],
            ] as $label => $count) {
                fputcsv($stream, [$label, $count]);
            }

            if ($data['failure_message'] !== null) {
                fputcsv($stream, []);
                fputcsv($stream, ['Result', $data['failure_message']]);
            }

            if ($data['errors'] !== []) {
                fputcsv($stream, []);
                fputcsv($stream, ['Source row', 'Field', 'Issue']);
                foreach ($data['errors'] as $error) {
                    fputcsv($stream, [$error['row'], $error['field'], $error['message']]);
                }
            }

            fclose($stream);
        }, "inventory-import-{$data['status']}.csv", [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function template(): StreamedResponse
    {
        Gate::authorize('create', InventoryImportBatch::class);

        return response()->streamDownload(function (): void {
            $stream = fopen('php://output', 'wb');
            if ($stream === false) {
                return;
            }

            fputcsv($stream, ProductImportTemplate::HEADERS);
            fputcsv($stream, [
                'ITEM-001', 'Sample item', '100.00', 'General', '10',
                '3', 'piece',
            ]);
            fclose($stream);
        }, 'magjp-inventory-template.csv', [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /** @return array<string, array{label: string, help: string, required: bool}> */
    private function mappingFields(): array
    {
        return [
            'sku' => ['label' => 'SKU', 'help' => 'Unique product or item code.', 'required' => true],
            'name' => ['label' => 'Product name', 'help' => 'Name shown in inventory and POS.', 'required' => true],
            'price' => ['label' => 'Selling price', 'help' => 'Selling price per base unit, up to two decimals (nonnegative).', 'required' => true],
            'category' => ['label' => 'Category', 'help' => 'Existing or new category name.', 'required' => false],
            'opening_stock' => ['label' => 'Opening stock', 'help' => 'Starting quantity in the base unit, used only for new products. Defaults to 0 when blank.', 'required' => false],
            'low_stock_threshold' => ['label' => 'Low-stock threshold', 'help' => 'Defaults to 10 when blank.', 'required' => false],
            'uom' => ['label' => 'Unit of measure', 'help' => 'Base selling unit, for example piece.', 'required' => false],
        ];
    }

    private function reportFailure(
        Request $request,
        Throwable $exception,
        string $safeCode,
        ?InventoryImportBatch $batch = null,
    ): void {
        Log::error('Tenant inventory import request failed.', [
            'tenant_id' => tenancy()->initialized ? (string) tenant()->getTenantKey() : null,
            'user_id' => $request->user()?->getAuthIdentifier(),
            'batch_id' => $batch?->getKey(),
            'error_code' => $safeCode,
            'exception_type' => $exception::class,
        ]);
        report($exception);
    }
}
