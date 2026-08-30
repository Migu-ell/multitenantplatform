<?php

declare(strict_types=1);

use App\Actions\Sales\SyncOfflineSaleAction;
use App\Exceptions\Sales\OfflineSaleConflict;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;

require dirname(__DIR__, 2).'/vendor/autoload.php';

$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

[
    $script,
    $tenantId,
    $cashierId,
    $productId,
    $operationId,
    $ready,
    $gate,
    $result,
    $lookupReady,
] = array_slice($argv, 0, 9);
$amountPaid = $argv[9] ?? '20.00';

try {
    $tenant = Tenant::query()->findOrFail($tenantId);
    tenancy()->initialize($tenant);
    $cashier = User::query()->findOrFail((int) $cashierId);
    $lookupReported = false;

    DB::connection('tenant')->listen(function (QueryExecuted $query) use (&$lookupReported, $lookupReady): void {
        $sql = strtolower(ltrim($query->sql));

        if (! $lookupReported
            && str_starts_with($sql, 'select')
            && str_contains($sql, 'sales')
            && str_contains($sql, 'client_operation_id')
        ) {
            touch($lookupReady);
            $lookupReported = true;
        }
    });

    touch($ready);
    $deadline = microtime(true) + 15;
    while (! is_file($gate)) {
        if (microtime(true) >= $deadline) {
            throw new RuntimeException('Timed out waiting for concurrent start gate.');
        }

        usleep(10_000);
    }

    $sync = app(SyncOfflineSaleAction::class)->execute([
        'client_operation_id' => $operationId,
        'payment_method' => 'cash',
        'amount_paid' => $amountPaid,
        'discount' => '0.00',
        'cart_items' => [[
            'id' => (int) $productId,
            'quantity' => 1,
            'expected_unit_price' => '10.00',
        ]],
    ], $cashier);

    file_put_contents($result, json_encode([
        'status' => 'success',
        'sale_id' => $sync->sale->id,
        'replayed' => $sync->replayed,
    ], JSON_THROW_ON_ERROR));
} catch (OfflineSaleConflict $exception) {
    file_put_contents($result, json_encode([
        'status' => 'conflict',
        'code' => $exception->conflictCode,
        'message' => $exception->getMessage(),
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
