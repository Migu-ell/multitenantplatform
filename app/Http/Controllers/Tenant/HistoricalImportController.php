<?php

declare(strict_types=1);

namespace App\Http\Controllers\Tenant;

use App\Actions\HistoricalImports\ConfirmHistoricalImportAction;
use App\Actions\HistoricalImports\PrepareHistoricalImportAction;
use App\Actions\HistoricalImports\UploadHistoricalImportAction;
use App\Http\Controllers\Controller;
use App\Http\Requests\Tenant\ConfirmHistoricalImportRequest;
use App\Http\Requests\Tenant\PrepareHistoricalImportRequest;
use App\Http\Requests\Tenant\UploadHistoricalImportRequest;
use App\Models\HistoricalImportBatch;
use App\Services\HistoricalImports\HistoricalImportParser;
use App\Services\HistoricalImports\PrivateHistoricalImportStorage;
use App\ValueObjects\Imports\InventoryImportSource;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

final class HistoricalImportController extends Controller
{
    public function index(): View
    {
        Gate::authorize('create', HistoricalImportBatch::class);

        return view('app.history-imports.index', [
            'recentBatches' => HistoricalImportBatch::query()->latest()->limit(8)->get(),
            'maximumMegabytes' => (int) ceil(config('imports.history.max_file_bytes') / 1024 / 1024),
            'maximumRows' => (int) config('imports.history.max_rows'),
            'maximumRecords' => (int) config('imports.history.max_records'),
            'maximumXlsxCells' => (int) config('imports.history.xlsx.max_loaded_cells'),
            'uploadToken' => (string) Str::uuid(),
        ]);
    }

    public function upload(UploadHistoricalImportRequest $request, UploadHistoricalImportAction $upload): RedirectResponse
    {
        try {
            $batch = $upload->execute($request->file('history_file'), $request->user(), $request->validated());

            return redirect()->route('app.history-imports.mapping', $batch);
        } catch (Throwable $exception) {
            $this->logFailure($request, $exception, 'upload_failed');

            return back()->withInput()->with('error', 'The history file could not be inspected safely.');
        }
    }

    public function mapping(Request $request, HistoricalImportBatch $batch, HistoricalImportParser $parser, PrivateHistoricalImportStorage $storage): View|RedirectResponse
    {
        Gate::authorize('view', $batch);
        if ($batch->status !== 'uploaded') {
            return redirect()->route('app.history-imports.show', $batch);
        }
        try {
            $storage->verified((string) $batch->source_path, (string) $batch->source_sha256);
            $worksheet = $request->query('worksheet');
            $source = new InventoryImportSource(
                $storage->absolutePath((string) $batch->source_path), $batch->original_filename,
                $storage->root(), is_string($worksheet) && $worksheet !== '' ? $worksheet : null,
            );
            $inspection = $parser->inspect($source, $batch->kind);
            $fields = $parser->fields($batch->kind);
            $suggested = [];
            foreach (array_keys($fields) as $field) {
                foreach ($inspection['headers'] as $header) {
                    if (mb_strtolower(trim($field)) === mb_strtolower(trim($header))) {
                        $suggested[$field] = $header;
                        break;
                    }
                }
            }

            return view('app.history-imports.mapping', [
                'batch' => $batch, 'inspection' => $inspection,
                'mappingFields' => array_keys($fields), 'suggestedMapping' => $suggested,
            ]);
        } catch (Throwable $exception) {
            $this->logFailure($request, $exception, 'inspection_failed', $batch);

            return redirect()->route('app.history-imports.index')->with('error', 'The history file could not be inspected safely.');
        }
    }

    public function prepare(PrepareHistoricalImportRequest $request, HistoricalImportBatch $batch, PrepareHistoricalImportAction $prepare): RedirectResponse
    {
        try {
            $prepared = $prepare->execute($batch, $request->mapping(), $request->validated('worksheet'), $request->integer('batch_version'));
            $hasErrors = (int) ($prepared->preview['error_count'] ?? 0) > 0;

            return redirect()->route('app.history-imports.show', $prepared)->with(
                $hasErrors ? 'error' : 'success',
                $hasErrors ? 'Correct the listed issues before importing.' : 'Review the validated history before importing.',
            );
        } catch (Throwable $exception) {
            $this->logFailure($request, $exception, 'prepare_failed', $batch);

            return redirect()->route('app.history-imports.mapping', $batch)->with('error', 'The history could not be prepared safely. Check the mapping and source file.');
        }
    }

    public function show(HistoricalImportBatch $batch): View
    {
        Gate::authorize('view', $batch);

        return view('app.history-imports.show', [
            'batch' => $batch, 'preview' => $batch->preview ?? [],
            'errors' => $batch->preview['errors'] ?? [],
            'confirmationToken' => (string) $batch->confirmation_token,
            'dateMin' => empty($batch->preview['date_min']) ? null : CarbonImmutable::parse($batch->preview['date_min'], 'UTC')->setTimezone($batch->timezone)->format('Y-m-d H:i:s'),
            'dateMax' => empty($batch->preview['date_max']) ? null : CarbonImmutable::parse($batch->preview['date_max'], 'UTC')->setTimezone($batch->timezone)->format('Y-m-d H:i:s'),
        ]);
    }

    public function confirm(ConfirmHistoricalImportRequest $request, HistoricalImportBatch $batch, ConfirmHistoricalImportAction $confirm): RedirectResponse
    {
        try {
            $result = $confirm->execute(
                $batch, $request->user(), $request->integer('batch_version'),
                $request->string('confirmation_token')->value(),
            );
            request()->attributes->set('tenant_activity_outcome', $result['queued'] ? 'queued' : 'completed');

            return redirect()->route('app.history-imports.show', $batch)->with(
                'success', $result['queued'] ? 'Historical import queued.' : 'Historical import completed.',
            );
        } catch (Throwable $exception) {
            $this->logFailure($request, $exception, 'confirm_failed', $batch);

            return redirect()->route('app.history-imports.show', $batch)
                ->with('error', 'The historical import could not be completed safely. Review its status.');
        }
    }

    public function template(Request $request): StreamedResponse
    {
        Gate::authorize('create', HistoricalImportBatch::class);
        $kind = $request->query('kind', 'sales');
        abort_unless(in_array($kind, ['sales', 'repairs'], true), 404);
        $headers = $kind === 'sales'
            ? ['source_id', 'line_id', 'sold_at', 'sku', 'quantity', 'unit_price', 'line_total', 'subtotal', 'discount', 'tax', 'labor', 'total', 'paid', 'change', 'payment_method', 'product_name', 'uom', 'cashier_name']
            : ['source_id', 'device', 'issue_description', 'technician_email', 'status', 'estimated_cost', 'final_cost', 'created_at', 'completed_at', 'technician_notes', 'customer_email'];

        return response()->streamDownload(function () use ($headers): void {
            $stream = fopen('php://output', 'wb');
            if ($stream !== false) {
                fputcsv($stream, $headers);
                fclose($stream);
            }
        }, "historical-{$kind}-template.csv", ['Content-Type' => 'text/csv; charset=UTF-8', 'X-Content-Type-Options' => 'nosniff']);
    }

    private function logFailure(Request $request, Throwable $exception, string $code, ?HistoricalImportBatch $batch = null): void
    {
        Log::error('Historical import request failed.', [
            'tenant_id' => tenancy()->initialized ? (string) tenant()->getTenantKey() : null,
            'user_id' => $request->user()?->getAuthIdentifier(),
            'batch_id' => $batch?->getKey(), 'error_code' => $code,
            'exception_type' => $exception::class,
        ]);
    }
}
