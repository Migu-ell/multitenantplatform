<?php

namespace App\Actions\Tenancy;

use App\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use Stancl\Tenancy\Database\DatabaseManager;
use Stancl\Tenancy\Jobs\CreateDatabase;
use Throwable;

class ProvisionTenant
{
    public function __construct(private readonly DatabaseManager $databaseManager) {}

    /**
     * Idempotent privileged operation. Invoke only from the provisioning job
     * or an explicit operator CLI workflow, never from an HTTP request.
     */
    public function provision(Tenant $tenant, string $adminPasswordHash): Tenant
    {
        if ((password_get_info($adminPasswordHash)['algoName'] ?? 'unknown') === 'unknown') {
            throw new RuntimeException('Provisioning requires a pre-hashed administrator credential.');
        }

        try {
            $manager = $tenant->database()->manager();
            $databaseName = $tenant->database()->getName();

            if (! $manager->databaseExists($databaseName)) {
                (new CreateDatabase($tenant))->handle($this->databaseManager);
            }

            $exitCode = Artisan::call('tenants:migrate', [
                '--tenants' => [$tenant->getTenantKey()],
                '--force' => true,
            ]);

            if ($exitCode !== 0) {
                throw new RuntimeException('Tenant migrations failed: '.Str::limit(Artisan::output(), 500));
            }

            tenancy()->initialize($tenant);

            try {
                DB::connection('tenant')->transaction(function () use ($tenant, $adminPasswordHash): void {
                    $user = User::query()->where('email', $tenant->email)->first();

                    $user ??= new User;
                    $user->name = $tenant->owner_name;
                    $user->email = $tenant->email;
                    $user->role = 'shop_admin';
                    $user->is_active = true;

                    if (! $user->exists) {
                        $user->password = $adminPasswordHash;
                    }

                    $user->save();
                });
            } finally {
                tenancy()->end();
            }

            $targetStatus = in_array($tenant->requested_status ?? 'active', ['active', 'inactive'], true)
                ? $tenant->requested_status
                : 'active';

            $tenant->forceFill([
                'status' => $targetStatus,
                'provisioning_error' => null,
                'provisioned_at' => now()->toISOString(),
            ])->save();

            return $tenant->fresh(['domains']);
        } catch (Throwable $exception) {
            if (tenancy()->initialized) {
                tenancy()->end();
            }

            throw $exception;
        }
    }
}
