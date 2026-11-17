<?php

use App\Actions\Tenancy\ReadTenantDatabaseUsage;
use App\Enums\SubscriptionTier;
use App\Models\Tenant;
use App\Support\Tenancy\MySqlTenantIdentifier;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

test('tenant tier assignments persist independently and new tenants default to starter', function (): void {
    $tenants = collect([null, ...SubscriptionTier::cases()])->map(function (?SubscriptionTier $tier, int $index): Tenant {
        return Tenant::query()->create([
            'id' => 'tier-assignment-'.$index,
            'shop_name' => 'Tier assignment '.$index,
            'email' => 'tier-assignment-'.$index.'@example.test',
            'status' => 'pending',
            'subscription_tier' => $tier,
        ]);
    });

    expect(Tenant::query()->create([
        'id' => 'tier-default', 'shop_name' => 'Default tier',
        'email' => 'tier-default@example.test', 'status' => 'pending',
    ])->fresh()->subscription_tier)->toBe(SubscriptionTier::Starter);
    foreach (SubscriptionTier::cases() as $index => $tier) {
        $tenant = $tenants[$index + 1]->fresh();
        expect($tenant->subscription_tier)->toBe($tier)
            ->and(DB::connection('central')->table('tenants')->where('id', $tenant->id)->value('subscription_tier'))->toBe($tier->value)
            ->and((array) $tenant->data)->not->toHaveKey('subscription_tier');
    }

    $tenants[1]->update(['subscription_tier' => SubscriptionTier::Pro]);
    expect($tenants[1]->fresh()->subscription_tier)->toBe(SubscriptionTier::Pro)
        ->and($tenants[2]->fresh()->subscription_tier)->toBe(SubscriptionTier::Plus)
        ->and($tenants[0]->fresh()->subscription_tier)->toBeNull();
});

test('database usage is unavailable for tenants without a verified database', function (): void {
    $tenant = Tenant::query()->create([
        'id' => 'usage-unprovisioned',
        'shop_name' => 'Unprovisioned usage',
        'email' => 'usage-unprovisioned@example.test',
        'status' => 'pending',
    ]);

    expect(app(ReadTenantDatabaseUsage::class)->read($tenant))->toBe([
        'available' => false, 'bytes' => null, 'measured_at' => null,
    ]);
});

test('database estimates use only the target tenant while preserving an initialized tenant context', function (): void {
    [$currentTenant] = provisionTestTenant('usage-current-'.Str::lower(Str::random(8)), 'usage-current.test');
    [$targetTenant] = provisionTestTenant('usage-target-'.Str::lower(Str::random(8)), 'usage-target.test', ['status' => 'inactive']);
    initializeTestTenant($currentTenant);
    $currentDatabase = DB::connection('tenant')->getDatabaseName();
    $originalScopeConfig = config('database.connections.tenant_issued_scope');
    $metadataQueries = [];
    DB::listen(function (QueryExecuted $query) use (&$metadataQueries): void {
        if ($query->connectionName === 'tenant_issued_scope' && str_contains($query->sql, '`information_schema`.`tables`')) {
            $metadataQueries[] = $query;
        }
    });

    $usage = app(ReadTenantDatabaseUsage::class)->read($targetTenant->fresh());

    expect($usage['available'])->toBeTrue()
        ->and($usage['bytes'])->toBeInt()->toBeGreaterThan(0)
        ->and($usage['measured_at'])->toBeInstanceOf(CarbonImmutable::class)
        ->and($metadataQueries)->toHaveCount(1)
        ->and($metadataQueries[0]->bindings)->toBe([MySqlTenantIdentifier::databaseNameFor($targetTenant), 'BASE TABLE'])
        ->and(tenancy()->initialized)->toBeTrue()
        ->and((string) tenant()->getTenantKey())->toBe((string) $currentTenant->getTenantKey())
        ->and(DB::getDefaultConnection())->toBe('tenant')
        ->and(DB::connection('tenant')->getDatabaseName())->toBe($currentDatabase)
        ->and(config('database.connections.tenant_issued_scope'))->toBe($originalScopeConfig);
});

test('database connection failures return unavailable instead of fabricated zero usage', function (): void {
    [$tenant] = provisionTestTenant('usage-failure-'.Str::lower(Str::random(8)), 'usage-failure.test');
    $credential = $tenant->runtimeDatabaseCredential()->firstOrFail();
    $credential->forceFill(['runtime_password' => 'invalid-local-test-credential'])->save();
    $originalScopeConfig = config('database.connections.tenant_issued_scope');

    $usage = app(ReadTenantDatabaseUsage::class)->read($tenant->fresh());

    expect($usage)->toBe(['available' => false, 'bytes' => null, 'measured_at' => null])
        ->and(tenancy()->initialized)->toBeFalse()
        ->and(DB::getDefaultConnection())->toBe('central')
        ->and(config('database.connections.tenant_issued_scope'))->toBe($originalScopeConfig);
});
