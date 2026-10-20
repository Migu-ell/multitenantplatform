<?php

declare(strict_types=1);

// Runs only inside the disposable staging app image. Credentials arrive on stdin.
require '/var/www/html/vendor/autoload.php';
$app = require '/var/www/html/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Enums\ProvisioningAttemptState;
use App\Enums\ProvisioningErrorCode;
use App\Enums\ProvisioningStage;
use App\Models\Tenant;
use App\Models\TenantProvisioningAttempt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

$action = $argv[1] ?? '';
$id = $argv[2] ?? '';
if (! preg_match('/\Astaging-[a-z0-9]{12}\z/D', $id)
    || app()->environment() !== 'production'
    || (string) config('app.central_domain') !== 'staging.localhost'
) {
    exit(70);
}

if ($action === 'hash') {
    $data = json_decode(stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);
    $password = $data['password'] ?? null;
    if (! is_string($password) || strlen($password) < 12 || strlen($password) > 72) {
        exit(71);
    }
    echo Hash::make($password)."\n";
    exit(0);
}

if ($action === 'find-email') {
    $tenant = Tenant::query()->where('email', $id.'@example.invalid')->sole();
    echo $tenant->getTenantKey()."\n";
    exit(0);
}

if ($action === 'mark-failed') {
    DB::connection('central')->transaction(function () use ($id): void {
        $tenant = Tenant::query()->whereKey($id)->lockForUpdate()->firstOrFail();
        $attempt = TenantProvisioningAttempt::query()
            ->whereKey($tenant->current_provisioning_attempt_id)->lockForUpdate()->firstOrFail();
        if ($tenant->status !== 'active'
            || $attempt->state !== ProvisioningAttemptState::Succeeded
            || $attempt->stage !== ProvisioningStage::Verified
            || (int) $attempt->run_generation !== 1
        ) {
            throw new RuntimeException('Synthetic late failure precondition was not met.');
        }
        $attempt->forceFill([
            'state' => ProvisioningAttemptState::Failed,
            'error_code' => ProvisioningErrorCode::UnexpectedFailure,
            'failed_at' => now(),
            'completed_at' => null,
        ])->save();
        $tenant->forceFill([
            'status' => 'failed',
            'provisioned_at' => null,
            'provisioning_error' => ProvisioningErrorCode::UnexpectedFailure->safeMessage(),
            'provisioning_failed_at' => now(),
        ])->save();
    });
    echo "late-failed\n";
    exit(0);
}

if ($action === 'status') {
    $tenant = Tenant::query()->findOrFail($id);
    $attempt = $tenant->currentProvisioningAttempt()->firstOrFail();
    $credential = $tenant->runtimeDatabaseCredential()->first();
    echo json_encode([
        'tenant_status' => $tenant->status,
        'state' => $attempt->state->value,
        'stage' => $attempt->stage->value,
        'run_generation' => (int) $attempt->run_generation,
        'credential_generation' => (int) ($credential?->credential_generation ?? 0),
        'credential_run_generation' => (int) ($credential?->issued_for_run_generation ?? 0),
        'domain_exists' => $tenant->domains()->exists(),
        'ready' => $tenant->isReadyForActivation(),
    ], JSON_THROW_ON_ERROR)."\n";
    exit(0);
}

exit(72);
