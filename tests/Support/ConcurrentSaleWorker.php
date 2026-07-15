<?php

declare(strict_types=1);

use App\Actions\Sales\RecordSaleAction;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Validation\ValidationException;

require dirname(__DIR__, 2).'/vendor/autoload.php';

$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

[, $tenantId, $cashierId, $productId, $readyFile, $gateFile, $resultFile] = $argv;

try {
    $tenant = Tenant::query()->findOrFail($tenantId);
    tenancy()->initialize($tenant);

    $cashier = User::query()->findOrFail((int) $cashierId);
    touch($readyFile);

    $deadline = microtime(true) + 15;
    while (! is_file($gateFile)) {
        if (microtime(true) >= $deadline) {
            throw new RuntimeException('Timed out waiting for the concurrency gate.');
        }

        usleep(10_000);
    }

    $sale = app(RecordSaleAction::class)->execute([
        'payment_method' => 'cash',
        'amount_paid' => '20.00',
        'discount' => '0.00',
        'cart_items' => [['id' => (int) $productId, 'quantity' => 1]],
    ], $cashier);

    file_put_contents($resultFile, json_encode([
        'status' => 'success',
        'sale_id' => $sale->id,
    ], JSON_THROW_ON_ERROR));
} catch (ValidationException $exception) {
    file_put_contents($resultFile, json_encode([
        'status' => 'validation_error',
        'errors' => $exception->errors(),
    ], JSON_THROW_ON_ERROR));
} catch (Throwable $exception) {
    file_put_contents($resultFile, json_encode([
        'status' => 'error',
        'type' => $exception::class,
        'message' => $exception->getMessage(),
    ], JSON_THROW_ON_ERROR));
} finally {
    if (tenancy()->initialized) {
        tenancy()->end();
    }
}
