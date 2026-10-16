<?php

use App\Actions\Tenancy\StartTenantProvisioning;
use App\Enums\ProvisioningErrorCode;
use App\Exceptions\TenantProvisioningException;
use App\Jobs\ProvisionTenant;
use App\Models\Tenant;
use App\Support\Tenancy\ProvisioningQueueConfiguration;
use Illuminate\Contracts\Queue\Job as QueueJob;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

beforeEach(function (): void {
    if (! Schema::connection('central')->hasTable('jobs')) {
        Artisan::call('migrate:fresh', [
            '--database' => 'central',
            '--force' => true,
        ]);
    }
});

test('provisioning attempt and job share one atomic central transaction', function (): void {
    $central = DB::connection('central');
    $observerConnection = 'central_queue_observer';
    config()->set("database.connections.{$observerConnection}", config('database.connections.central'));
    DB::purge($observerConnection);
    $observer = DB::connection($observerConnection);
    $jobsBefore = $observer->table('jobs')->count();
    $tenantId = 'queue-rollback-'.Str::lower(Str::random(10));
    $databaseQueue = Queue::connection('central_database');
    $databaseProperty = new ReflectionProperty($databaseQueue, 'database');
    $databaseProperty->setAccessible(true);

    $central->beginTransaction();

    try {
        $tenant = makeQueueBoundaryTenant($tenantId);
        app(StartTenantProvisioning::class)->start(
            $tenant,
            'active',
            Hash::make('Rollback-password'),
        );

        expect($databaseProperty->getValue($databaseQueue))->toBe($central)
            ->and($central->table('jobs')->count())->toBe($jobsBefore + 1)
            ->and($observer->table('jobs')->count())->toBe($jobsBefore)
            ->and($observer->table('tenants')->where('id', $tenantId)->exists())->toBeFalse();
        $central->rollBack();
    } finally {
        if ($central->transactionLevel() > 0) {
            $central->rollBack();
        }

        DB::purge($observerConnection);
        config()->offsetUnset("database.connections.{$observerConnection}");
    }

    expect($central->table('jobs')->count())->toBe($jobsBefore)
        ->and(Tenant::query()->find($tenantId))->toBeNull();
});

test('committed provisioning job has encrypted identity-only payload', function (): void {
    $central = DB::connection('central');
    $jobIdBefore = (int) ($central->table('jobs')->max('id') ?? 0);
    $tenantId = 'queue-commit-'.Str::lower(Str::random(10));
    $passwordHash = Hash::make('Queue-password-'.Str::random(12));
    $central->beginTransaction();

    try {
        $tenant = makeQueueBoundaryTenant($tenantId);
        $GLOBALS['provisioned_test_tenant_ids'][$tenantId] = true;
        $attempt = app(StartTenantProvisioning::class)->start($tenant, 'inactive', $passwordHash);

        expect($central->table('jobs')->where('id', '>', $jobIdBefore)->count())->toBe(1);
        $central->commit();
    } finally {
        if ($central->transactionLevel() > 0) {
            $central->rollBack();
        }
    }

    $queued = $central->table('jobs')->where('id', '>', $jobIdBefore)->orderBy('id')->first();

    try {
        expect($queued)->not->toBeNull()
            ->and($queued->queue)->toBe('provisioning');

        $payload = json_decode((string) $queued->payload, true, flags: JSON_THROW_ON_ERROR);
        $command = (string) ($payload['data']['command'] ?? '');
        $job = new ProvisionTenant((string) $attempt->getKey(), (int) $attempt->run_generation);

        expect($job)->toBeInstanceOf(ShouldQueue::class)
            ->toBeInstanceOf(ShouldBeEncrypted::class)
            ->not->toBeInstanceOf(ShouldBeUnique::class)
            ->and($job->attemptId)->toBe((string) $attempt->getKey())
            ->and($job->runGeneration)->toBe(1)
            ->and($job->connection)->toBe('central_database')
            ->and($job->queue)->toBe('provisioning')
            ->and($job->timeout)->toBe(ProvisionTenant::TIMEOUT)
            ->and($job->tries)->toBe(3)
            ->and($job->failOnTimeout)->toBeFalse()
            ->and($command)->not->toContain((string) $attempt->getKey())
            ->and((string) $queued->payload)->not->toContain($passwordHash)
            ->and(serialize($job))->not->toContain($passwordHash);
    } finally {
        if ($queued !== null) {
            $central->table('jobs')->where('id', $queued->id)->delete();
        }
    }
});

test('central provisioning payload stays tenant-free and clears stale worker context', function (): void {
    [$tenant] = provisionTestTenant(
        'queue-context-'.Str::lower(Str::random(10)),
        'queue-context-'.Str::lower(Str::random(10)).'.test',
    );
    $centralStoragePath = storage_path();
    $central = DB::connection('central');
    $queuedJobId = null;

    try {
        initializeTestTenant($tenant);
        $job = new ProvisionTenant((string) Str::uuid(), 1);
        $queuedJobId = Queue::connection('central_database')->push(
            $job->beforeCommit(),
            '',
            'provisioning',
        );
        $payload = json_decode(
            (string) $central->table('jobs')->where('id', $queuedJobId)->value('payload'),
            true,
            flags: JSON_THROW_ON_ERROR,
        );

        expect(array_key_exists('tenant_id', $payload))->toBeFalse();

        $workerJob = Mockery::mock(QueueJob::class);
        $workerJob->shouldReceive('payload')->andReturn($payload);
        event(new JobProcessing('central_database', $workerJob));

        expect(tenancy()->initialized)->toBeFalse()
            ->and(storage_path())->toBe($centralStoragePath);
    } finally {
        if (tenancy()->initialized) {
            tenancy()->end();
        }

        if ($queuedJobId !== null) {
            $central->table('jobs')->where('id', $queuedJobId)->delete();
        }
    }
});

test('queue insert failure rolls back attempt and exposes only a safe error', function (): void {
    $central = DB::connection('central');
    $tenantId = 'queue-failure-'.Str::lower(Str::random(10));
    $jobsTable = 'jobs';
    $unavailableJobsTable = 'jobs_queue_failure_test';
    $caught = null;

    Schema::connection('central')->rename($jobsTable, $unavailableJobsTable);

    try {
        $central->beginTransaction();
        $tenant = makeQueueBoundaryTenant($tenantId);

        try {
            app(StartTenantProvisioning::class)->start(
                $tenant,
                'active',
                Hash::make('Queue-failure-password'),
            );
        } catch (TenantProvisioningException $exception) {
            $caught = $exception;
        } finally {
            if ($central->transactionLevel() > 0) {
                $central->rollBack();
            }
        }
    } finally {
        Schema::connection('central')->rename($unavailableJobsTable, $jobsTable);
    }

    expect($caught)->toBeInstanceOf(TenantProvisioningException::class)
        ->and($caught?->errorCode)->toBe(ProvisioningErrorCode::UnexpectedFailure)
        ->and($caught?->getPrevious())->toBeNull()
        ->and($caught?->getMessage())->toBe(ProvisioningErrorCode::UnexpectedFailure->safeMessage())
        ->and(Tenant::query()->find($tenantId))->toBeNull()
        ->and(DB::connection('central')->table('tenant_provisioning_attempts')
            ->where('tenant_id', $tenantId)
            ->exists())->toBeFalse();
});

test('provisioning queue safety invariant rejects unsafe configuration', function (): void {
    $original = config('queue.connections.central_database');
    $originalLease = config('tenancy.provisioning_lease_seconds');

    try {
        ProvisioningQueueConfiguration::assertValid();

        foreach ([
            ['driver' => 'redis'],
            ['connection' => 'tenant'],
            ['central' => false],
            ['table' => 'other_jobs'],
            ['queue' => 'default'],
            ['after_commit' => false],
            ['retry_after' => ProvisionTenant::TIMEOUT],
        ] as $override) {
            config()->set('queue.connections.central_database', [...$original, ...$override]);

            expect(fn () => ProvisioningQueueConfiguration::assertValid())
                ->toThrow(RuntimeException::class, 'unsafe');
        }

        $withoutCentralMarker = $original;
        unset($withoutCentralMarker['central']);
        config()->set('queue.connections.central_database', $withoutCentralMarker);
        expect(fn () => ProvisioningQueueConfiguration::assertValid())
            ->toThrow(RuntimeException::class, 'unsafe');

        config()->set('queue.connections.central_database', $original);
        foreach ([ProvisionTenant::TIMEOUT, (int) $original['retry_after']] as $unsafeLease) {
            config()->set('tenancy.provisioning_lease_seconds', $unsafeLease);

            expect(fn () => ProvisioningQueueConfiguration::assertValid())
                ->toThrow(RuntimeException::class, 'unsafe');
        }
    } finally {
        config()->set('queue.connections.central_database', $original);
        config()->set('tenancy.provisioning_lease_seconds', $originalLease);
    }
});

function makeQueueBoundaryTenant(string $id): Tenant
{
    return Tenant::query()->create([
        'id' => $id,
        'shop_name' => 'Queue Boundary '.$id,
        'owner_name' => 'Queue Owner',
        'email' => $id.'@example.test',
        'phone_number' => '09171234567',
        'status' => 'pending',
        'requested_status' => 'active',
    ]);
}

test('production provisioning worker always consumes central provisioning queue', function (): void {
    $compose = File::get(base_path('compose.production.yaml'));
    $worker = Str::of($compose)
        ->after('  central-provisioning-worker:')
        ->before('  scheduler:')
        ->toString();
    $runtimeEnvironment = File::get(base_path('docker/production/runtime.env.example'));

    expect($worker)->toContain('      - central_database')
        ->toContain('      - --queue=provisioning')
        ->not->toContain('profiles:')
        ->and($runtimeEnvironment)->toMatch('/^SESSION_DOMAIN=$/m');
});
