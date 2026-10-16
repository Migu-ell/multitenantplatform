<?php

declare(strict_types=1);

use App\Actions\Sales\ProcessRmaClaimAction;
use App\Models\Tenant;
use App\Models\User;
use App\Support\Tenancy\DestructiveTenantTestGuard;
use Illuminate\Contracts\Console\Kernel;

require dirname(__DIR__, 2).'/vendor/autoload.php';

$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
DestructiveTenantTestGuard::assertSafe();

[, $tenantId, $managerId, $saleItemId, $submissionUuid, $readyFile, $gateFile, $resultFile] = $argv;

try {
    $tenant = Tenant::query()->findOrFail($tenantId);
    tenancy()->initialize($tenant);
    $manager = User::query()->findOrFail((int) $managerId);
    touch($readyFile);

    $deadline = microtime(true) + 15;
    while (! is_file($gateFile)) {
        if (microtime(true) >= $deadline) {
            throw new RuntimeException('Timed out waiting for the RMA concurrency gate.');
        }

        usleep(10_000);
    }

    $claim = app(ProcessRmaClaimAction::class)->create([
        'sale_item_id' => (int) $saleItemId,
        'quantity' => 2,
        'reason' => 'Synthetic concurrent display failure',
        'warranty_verified' => true,
        'warranty_verification_notes' => 'Synthetic purchase and supplier policy checked.',
        'submission_uuid' => $submissionUuid,
    ], $manager);

    file_put_contents($resultFile, json_encode([
        'status' => 'success', 'claim_id' => $claim->id,
    ], JSON_THROW_ON_ERROR));
} catch (Throwable $exception) {
    file_put_contents($resultFile, json_encode([
        'status' => 'error', 'type' => $exception::class,
        'message' => $exception->getMessage(),
    ], JSON_THROW_ON_ERROR));
} finally {
    if (tenancy()->initialized) {
        tenancy()->end();
    }
}
