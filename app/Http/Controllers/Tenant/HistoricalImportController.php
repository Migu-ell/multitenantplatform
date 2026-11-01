<?php

declare(strict_types=1);

namespace App\Http\Controllers\Tenant;

use App\Http\Controllers\Controller;
use App\Models\HistoricalImportBatch;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

final class HistoricalImportController extends Controller
{
    public function index(): View
    {
        Gate::authorize('viewAny', HistoricalImportBatch::class);

        return view('app.history-imports.index', [
            'recentBatches' => HistoricalImportBatch::query()->latest()->limit(8)->get(),
        ]);
    }

    public function show(HistoricalImportBatch $batch): View
    {
        Gate::authorize('view', $batch);

        return view('app.history-imports.show', [
            'batch' => $batch, 'preview' => $batch->preview ?? [],
            'errors' => $batch->preview['errors'] ?? [],
            'dateMin' => empty($batch->preview['date_min']) ? null : CarbonImmutable::parse($batch->preview['date_min'], 'UTC')->setTimezone($batch->timezone)->format('Y-m-d H:i:s'),
            'dateMax' => empty($batch->preview['date_max']) ? null : CarbonImmutable::parse($batch->preview['date_max'], 'UTC')->setTimezone($batch->timezone)->format('Y-m-d H:i:s'),
        ]);
    }
}
