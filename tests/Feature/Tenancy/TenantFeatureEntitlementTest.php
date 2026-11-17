<?php

use App\Actions\Forecasting\BuildProductHistory;
use App\Actions\Forecasting\SelectRecentTopSellers;
use App\Actions\HistoricalImports\CommitHistoricalImportAction;
use App\Enums\SubscriptionTier;
use App\Jobs\CommitHistoricalImport;
use App\Jobs\ForecastProductDemand;
use App\Jobs\PrepareForecastBatch;
use App\Models\HistoricalImportBatch;
use App\Models\RepairJob;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Forecasting\ForecastCache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

test('plan tiers restrict repair and analytics routes without changing starter sales access', function (): void {
    $suffix = Str::lower(Str::random(6));
    [$tenant, $admin] = provisionTestTenant('entitlement_'.$suffix, 'entitlement-'.$suffix.'.test');
    $base = 'http://'.$tenant->domains->first()->domain;
    $asAdmin = fn () => $this->actingAs($admin, 'web')->withSession(['tenant_context_id' => $tenant->id]);

    foreach ([
        [SubscriptionTier::Starter, false, false],
        [SubscriptionTier::Plus, true, false],
        [SubscriptionTier::Pro, true, true],
        [null, false, false],
    ] as [$tier, $repairs, $analytics]) {
        Tenant::findOrFail($tenant->id)->forceFill(['subscription_tier' => $tier])->save();
        foreach (['/repair-jobs', '/rma', '/page-summary/repairs', '/page-summary/warranty'] as $path) {
            $response = $asAdmin()->get($base.$path);
            $repairs ? $response->assertOk() : $response->assertForbidden();
        }
        foreach (['/analytics', '/page-summary/analytics'] as $path) {
            $response = $asAdmin()->get($base.$path);
            $analytics ? $response->assertOk() : $response->assertForbidden();
        }
        if (! $analytics) {
            $asAdmin()->post($base.'/analytics/forecast')->assertForbidden();
            $asAdmin()->get($base.'/analytics/forecast')->assertForbidden();
            $asAdmin()->get($base.'/analytics/forecast/'.Str::uuid().'/status')->assertForbidden();
        }
        $asAdmin()->get($base.'/sales')->assertOk();
        $asAdmin()->get($base.'/products')->assertOk();
        $asAdmin()->get($base.'/sales/offline-catalog')->assertOk();
        if ($tier === SubscriptionTier::Starter) {
            $asAdmin()->get($base.'/dashboard')->assertOk()->assertSee('Recent Transactions')->assertDontSee('Recent Repair Jobs');
            $asAdmin()->get($base.'/dashboard/snapshot')->assertOk()
                ->assertJsonPath('data.queues.ongoing_repair_count', null)
                ->assertJsonPath('data.recent_repairs', [])
                ->assertJsonStructure(['data' => ['recent_sales']]);
            $asAdmin()->get($base.'/page-summary/dashboard')->assertOk()->assertDontSee('Repair Requests');
        }
    }
});

test('queued forecasts stop after a downgrade without dispatching or calling the forecast service', function (): void {
    $suffix = Str::lower(Str::random(6));
    [$tenant] = provisionTestTenant('entitlement_queue_'.$suffix, 'entitlement-queue-'.$suffix.'.test');
    Tenant::findOrFail($tenant->id)->forceFill(['subscription_tier' => SubscriptionTier::Starter])->save();
    initializeTestTenant($tenant);
    config(['queue.connections.redis.driver' => 'redis', 'queue.connections.redis.central' => false,
        'queue.connections.redis.retry_after' => 180, 'queue.connections.redis.connection' => 'default',
        'services.forecasting.cache_connection' => 'cache']);
    Queue::fake();
    Http::fake();
    $cache = app(ForecastCache::class);
    $key = 'downgraded-'.Str::uuid();
    $prepare = new PrepareForecastBatch($tenant->id, (string) Str::uuid(), 'old-revision', now('Asia/Manila')->toDateString());
    $fit = new ForecastProductDemand($tenant->id, $key, [['date' => now()->subDay()->toDateString(), 'quantity' => 1]], 7);
    $prepare->handle($cache, app(SelectRecentTopSellers::class), app(BuildProductHistory::class));
    $fit->handle($cache);
    Queue::assertNothingPushed();
    Http::assertNothingSent();
    expect($cache->store()->get($key))->toBeNull();
});

test('a repair history job queued before downgrade returns to review without committing', function (): void {
    $suffix = Str::lower(Str::random(6));
    [$tenant, $admin] = provisionTestTenant('entitlement_history_'.$suffix, 'entitlement-history-'.$suffix.'.test');
    Tenant::findOrFail($tenant->id)->forceFill(['subscription_tier' => SubscriptionTier::Starter])->save();
    initializeTestTenant($tenant);
    $token = (string) Str::uuid();
    $batch = HistoricalImportBatch::create([
        'actor_id' => $admin->id, 'kind' => 'repairs', 'format' => 'csv', 'source_system' => 'synthetic-test',
        'timezone' => 'Asia/Manila', 'status' => 'queued', 'source_sha256' => str_repeat('a', 64),
        'expires_at' => now()->addDay(),
    ]);
    $batch->forceFill(['dispatch_token' => $token, 'dispatch_lease_expires_at' => now()->addMinutes(10),
        'confirmer_id' => $admin->id, 'confirmed_at' => now(), 'version' => 2])->save();
    (new CommitHistoricalImport($tenant->id, $batch->id, $token))->handle(app(CommitHistoricalImportAction::class));
    expect($batch->fresh()->status)->toBe('ready')->and($batch->fresh()->dispatch_token)->toBeNull()
        ->and($batch->fresh()->confirmed_at)->toBeNull()->and($batch->fresh()->version)->toBe(3)
        ->and(RepairJob::count())->toBe(0);
});

test('tier entitlement does not grant a role extra access and sales remain available after downgrade', function (): void {
    $suffix = Str::lower(Str::random(6));
    [$tenant, $admin] = provisionTestTenant('entitlement_roles_'.$suffix, 'entitlement-roles-'.$suffix.'.test');
    initializeTestTenant($tenant);
    $repair = RepairJob::create(['technician_id' => $admin->id, 'device' => 'Preserved device', 'issue_description' => 'Synthetic issue', 'status' => 'pending']);
    $cashier = User::create(['name' => 'Cashier', 'email' => 'cashier@'.$tenant->domains->first()->domain,
        'password' => 'password', 'role' => 'cashier', 'is_active' => true]);
    tenancy()->end();
    Tenant::findOrFail($tenant->id)->forceFill(['subscription_tier' => SubscriptionTier::Pro])->save();
    $base = 'http://'.$tenant->domains->first()->domain;
    $this->actingAs($cashier, 'web')->withSession(['tenant_context_id' => $tenant->id])
        ->get($base.'/analytics')->assertForbidden();
    $this->get($base.'/repair-jobs')->assertForbidden();
    $this->get($base.'/rma')->assertForbidden();
    Tenant::findOrFail($tenant->id)->forceFill(['subscription_tier' => SubscriptionTier::Starter])->save();
    $this->actingAs($admin, 'web')->withSession(['tenant_context_id' => $tenant->id])
        ->get($base.'/sales')->assertOk();
    $this->get($base.'/repair-jobs')->assertForbidden();
    initializeTestTenant($tenant);
    expect(RepairJob::find($repair->id))->not->toBeNull();
    tenancy()->end();
    Tenant::findOrFail($tenant->id)->forceFill(['subscription_tier' => SubscriptionTier::Plus])->save();
    $this->get($base.'/repair-jobs')->assertOk()->assertSee('Preserved device');
});
