<?php

declare(strict_types=1);

use App\Actions\HistoricalImports\ConfirmHistoricalImportAction;
use App\Actions\HistoricalImports\PrepareHistoricalImportAction;
use App\Actions\HistoricalImports\UploadHistoricalImportAction;
use App\Actions\Testing\BrowserFixtureManager;
use App\Models\HistoricalImportBatch;
use App\Models\HistoricalImportRecord;
use App\Models\Product;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\StockLog;
use App\Models\Tenant;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;

require dirname(__DIR__, 3).'/vendor/autoload.php';
$application = require dirname(__DIR__, 3).'/bootstrap/app.php';
$application->make(Kernel::class)->bootstrap();
app(BrowserFixtureManager::class)->assertSafe();
$queue = 'history-review-20261007';
if (config('imports.inventory.queue.connection') !== 'redis' || config('imports.inventory.queue.queue') !== $queue) {
    throw new LogicException('The dedicated synthetic review queue is required.');
}
$statePath = storage_path('framework/testing/history-import/queue-probe-state.json');
$tenant = Tenant::query()->findOrFail('browser-history-import-20261006');
tenancy()->initialize($tenant);
try {
    $product = Product::query()->where('sku', 'HISTORY-USB')->sole();
    if ((int) $product->stock !== 200 || $product->name !== 'Synthetic history cable') {
        throw new LogicException('Synthetic history fixture identity changed.');
    }
    if (($argv[1] ?? '') === 'enqueue') {
        if (file_exists($statePath)) {
            throw new LogicException('Queue probe already exists; preserve its evidence.');
        }
        $actor = User::query()->where('email', 'manager@browser-history-import-20261006.localhost')->sole();
        $source = 'queue-'.Str::uuid();
        $csv = "source_id,sold_at,sku,quantity,unit_price,total,paid\n";
        $start = CarbonImmutable::parse('2026-01-01 09:00:00', 'Asia/Manila');
        for ($day = 0; $day < 201; $day++) {
            $csv .= 'Q-'.$day.','.$start->addDays($day)->format('Y-m-d H:i:s').",HISTORY-USB,1,10.00,10.00,10.00\n";
        }
        $state = ['sales' => Sale::query()->count(), 'items' => SaleItem::query()->count(), 'stock_logs' => StockLog::query()->count()];
        $batch = app(UploadHistoricalImportAction::class)->execute(UploadedFile::fake()->createWithContent('synthetic-queue.csv', $csv), $actor, [
            'kind' => 'sales', 'source_system' => $source, 'timezone' => 'Asia/Manila',
        ]);
        $batch = app(PrepareHistoricalImportAction::class)->execute($batch, [], null, (int) $batch->version);
        if ($batch->preview['error_count'] !== 0 || $batch->record_count !== 201) {
            throw new LogicException('Synthetic queue preview failed.');
        }
        $result = app(ConfirmHistoricalImportAction::class)->execute($batch, $actor, (int) $batch->version, $batch->confirmation_token);
        if (! $result['queued'] || $result['batch']->status !== 'queued') {
            throw new LogicException('Queue probe did not persist its queued intent.');
        }
        $state['batch_id'] = $batch->id;
        file_put_contents($statePath, json_encode($state, JSON_THROW_ON_ERROR));
        chmod($statePath, 0600);
        echo "Queued 201 synthetic historical sales on the dedicated Redis review queue.\n";
    } elseif (($argv[1] ?? '') === 'verify') {
        $state = json_decode(file_get_contents($statePath), true, flags: JSON_THROW_ON_ERROR);
        $batch = HistoricalImportBatch::query()->findOrFail($state['batch_id']);
        $saleIds = HistoricalImportRecord::query()->where('batch_id', $batch->id)->pluck('target_id');
        if ($batch->status !== 'completed' || $batch->created_count !== 201
            || $saleIds->count() !== 201 || Sale::query()->whereIn('id', $saleIds)->count() !== 201
            || SaleItem::query()->whereIn('sale_id', $saleIds)->count() !== 201
            || StockLog::query()->count() !== $state['stock_logs'] || (int) $product->fresh()->stock !== 200) {
            throw new LogicException('Queue probe counts, status or stock did not reconcile.');
        }
        echo "Verified Redis worker completion: 201 sales and lines, zero stock movement.\n";
    } else {
        throw new LogicException('Use enqueue or verify.');
    }
} finally {
    tenancy()->end();
}
