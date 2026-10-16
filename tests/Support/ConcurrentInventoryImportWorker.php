<?php

declare(strict_types=1);

use App\Actions\Imports\ConfirmInventoryImportAction;
use App\Models\InventoryImportBatch;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Contracts\Console\Kernel;

require dirname(__DIR__, 2).'/vendor/autoload.php';

$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

[$script, $tenantId, $batchId, $ready, $gate, $result, $confirmationToken] = array_slice($argv, 0, 7);

try {
    tenancy()->initialize(Tenant::query()->findOrFail($tenantId));
    touch($ready);
    $deadline = microtime(true) + 15;

    while (! is_file($gate)) {
        if (microtime(true) >= $deadline) {
            throw new RuntimeException('Timed out waiting for concurrent import gate.');
        }
        usleep(10_000);
    }

    $prepared = InventoryImportBatch::query()->findOrFail($batchId);
    $admin = User::query()->findOrFail($prepared->actor_id);
    $batch = app(ConfirmInventoryImportAction::class)->execute($batchId, $admin, confirmationToken: $confirmationToken)['batch'];
    file_put_contents($result, json_encode([
        'status' => 'success',
        'batch_status' => $batch->status->value,
    ], JSON_THROW_ON_ERROR));
} catch (Throwable $exception) {
    file_put_contents($result, json_encode([
        'status' => 'error',
        'class' => $exception::class,
        'message' => $exception->getMessage(),
    ], JSON_THROW_ON_ERROR));
} finally {
    if (tenancy()->initialized) {
        tenancy()->end();
    }
}
