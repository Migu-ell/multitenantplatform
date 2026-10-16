<?php

use App\Actions\Tenancy\ProvisionTenant as ProvisionTenantAction;
use App\Actions\Tenancy\StartTenantProvisioning;
use App\Enums\ProvisioningAttemptState;
use App\Enums\ProvisioningErrorCode;
use App\Enums\ProvisioningStage;
use App\Enums\TenantDatabaseOwnerKind;
use App\Exceptions\TenantProvisioningException;
use App\Jobs\ProvisionTenant;
use App\Models\Tenant;
use App\Models\TenantProvisioningAttempt;
use App\Models\User;
use App\Support\Tenancy\MySqlTenantIdentifier;
use App\Tenancy\MySqlRuntimeAccountManager;
use App\Tenancy\MySqlTenantProvisioningLock;
use App\Tenancy\SafeMySqlDatabaseManager;
use App\Tenancy\ScopedIssuedTenantConnection;
use App\Tenancy\TenantDatabaseOwnershipMarker;
use App\Tenancy\TenantMigrationRunner;
use App\Tenancy\TenantRuntimeCredentialIssuer;
use App\Tenancy\TenantRuntimePrivilegeVerifier;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

beforeEach(function (): void {
    Queue::fake();
});

test('provisioning resumes safely from every durable checkpoint', function (ProvisioningStage $stage): void {
    [$tenant, $attempt, $plainPassword] = prepareOrchestratorAttemptAt($stage);

    app(ProvisionTenantAction::class)->provision(
        (string) $attempt->getKey(),
        (int) $attempt->run_generation,
    );

    $tenant->refresh();
    $attempt->refresh();

    expect($attempt->state)->toBe(ProvisioningAttemptState::Succeeded)
        ->and($attempt->stage)->toBe(ProvisioningStage::Verified)
        ->and($attempt->execution_count)->toBe(1)
        ->and($attempt->error_code)->toBeNull()
        ->and($attempt->completed_at)->not->toBeNull()
        ->and($tenant->status)->toBe('active')
        ->and($tenant->provisioned_at)->not->toBeNull()
        ->and($tenant->domains()->where('domain', $tenant->getTenantKey().'.localhost')->exists())->toBeTrue();

    tenancy()->initialize($tenant);
    try {
        $administrator = User::query()->where('email', $tenant->email)->firstOrFail();
        expect(Hash::check($plainPassword, (string) $administrator->getRawOriginal('password')))->toBeTrue();
    } finally {
        tenancy()->end();
    }
})->with([
    'pending' => ProvisioningStage::Pending,
    'claimed' => ProvisioningStage::Claimed,
    'database created' => ProvisioningStage::DatabaseCreated,
    'migrated' => ProvisioningStage::Migrated,
    'runtime granted' => ProvisioningStage::RuntimeGranted,
    'administrator created' => ProvisioningStage::AdminCreated,
    'verified' => ProvisioningStage::Verified,
]);

test('normal activation does not read legacy copy records', function (): void {
    [$tenant, $attempt] = prepareOrchestratorAttemptAt(ProvisioningStage::Verified);
    $legacyCopyReads = 0;

    DB::listen(static function (QueryExecuted $event) use (&$legacyCopyReads): void {
        if ($event->connectionName === 'central'
            && preg_match('/\btenant_data_copies\b/i', $event->sql) === 1
        ) {
            $legacyCopyReads++;
        }
    });

    app(ProvisionTenantAction::class)->provision(
        (string) $attempt->getKey(),
        (int) $attempt->run_generation,
    );

    expect($attempt->fresh()->state)->toBe(ProvisioningAttemptState::Succeeded)
        ->and($tenant->fresh()->status)->toBe('active')
        ->and($legacyCopyReads)->toBe(0);
});

test('legacy readiness still requires its copy record', function (): void {
    [$tenant, $attempt] = prepareOrchestratorAttemptAt(ProvisioningStage::Verified);
    app(ProvisionTenantAction::class)->provision(
        (string) $attempt->getKey(),
        (int) $attempt->run_generation,
    );

    // Model a legacy attempt with otherwise complete provisioning evidence.
    DB::connection('central')->table('tenant_provisioning_attempts')
        ->where('id', $attempt->getKey())
        ->update([
            'workflow' => 'legacy_copy',
            'admin_created_at' => null,
            'data_copied_at' => now(),
        ]);
    $legacyCopyReads = 0;
    DB::listen(static function (QueryExecuted $event) use (&$legacyCopyReads): void {
        if ($event->connectionName === 'central'
            && preg_match('/\btenant_data_copies\b/i', $event->sql) === 1
        ) {
            $legacyCopyReads++;
        }
    });

    expect($tenant->fresh()->isReadyForActivation())->toBeFalse()
        ->and($legacyCopyReads)->toBeGreaterThan(0);
});

test('duplicate job and stale failed callback cannot overwrite success', function (): void {
    [$tenant, $attempt] = prepareOrchestratorAttemptAt(ProvisioningStage::Pending);
    $action = app(ProvisionTenantAction::class);
    $attemptId = (string) $attempt->getKey();

    $action->provision($attemptId, 1);
    $action->provision($attemptId, 1);
    (new ProvisionTenant($attemptId, 1))->failed(new RuntimeException('raw stale failure'));

    expect($attempt->fresh()->state)->toBe(ProvisioningAttemptState::Succeeded)
        ->and($attempt->fresh()->execution_count)->toBe(1)
        ->and($attempt->fresh()->error_code)->toBeNull()
        ->and($tenant->fresh()->status)->toBe('active')
        ->and($tenant->fresh()->provisioning_error)->toBeNull();
});

test('central outage exposes only safe provisioning errors and failure callback never throws', function (): void {
    $action = app(ProvisionTenantAction::class);
    $attemptId = (string) Str::uuid();
    $originalDatabase = config('database.connections.central.database');
    $caught = null;

    DB::purge('central');
    config()->set('database.connections.central.database', $originalDatabase.'_unavailable');

    try {
        try {
            $action->provision($attemptId, 1);
        } catch (Throwable $exception) {
            $caught = $exception;
        }

        (new ProvisionTenant($attemptId, 1))->failed(new RuntimeException('controlled raw failure'));
    } finally {
        DB::purge('central');
        config()->set('database.connections.central.database', $originalDatabase);
        DB::reconnect('central');
    }

    expect($caught)->toBeInstanceOf(TenantProvisioningException::class)
        ->and($caught?->errorCode)->toBe(ProvisioningErrorCode::UnexpectedFailure)
        ->and($caught?->getPrevious())->toBeNull()
        ->and($caught?->getMessage())->toBe(ProvisioningErrorCode::UnexpectedFailure->safeMessage());
});

test('recent running duplicate is a no-op while first worker owns advisory lock', function (): void {
    [$tenant, $attempt] = makeOrchestratorAttempt();
    $attempt->forceFill([
        'state' => ProvisioningAttemptState::Running,
        'stage' => ProvisioningStage::Claimed,
        'execution_count' => 1,
        'claimed_at' => now(),
    ])->save();
    $tenant->forceFill(['status' => 'provisioning'])->save();
    $pdo = independentProvisionerPdo();
    $lockName = 'tp:'.substr(hash('sha256', (string) $tenant->getTenantKey()), 0, 60);
    $acquire = $pdo->prepare('SELECT GET_LOCK(?, 0)');
    $acquire->execute([$lockName]);
    expect((int) $acquire->fetchColumn())->toBe(1);

    try {
        app(ProvisionTenantAction::class)->provision((string) $attempt->getKey(), 1);
    } finally {
        $release = $pdo->prepare('SELECT RELEASE_LOCK(?)');
        $release->execute([$lockName]);
        expect((int) $release->fetchColumn())->toBe(1);
    }

    expect($attempt->fresh()->state)->toBe(ProvisioningAttemptState::Running)
        ->and($attempt->fresh()->execution_count)->toBe(1)
        ->and($attempt->fresh()->error_code)->toBeNull()
        ->and($tenant->fresh()->status)->toBe('provisioning')
        ->and($tenant->fresh()->provisioning_error)->toBeNull();
});

test('release_guard discards pooled connection and preserves callback exception', function (): void {
    [$tenant] = makeOrchestratorAttempt();
    $originalConnection = DB::connection('tenant_lifecycle_lock');
    $originalConnectionObjectId = spl_object_id($originalConnection);
    $callbackException = new RuntimeException('controlled callback failure');
    $caught = null;

    try {
        app(MySqlTenantProvisioningLock::class)->run(
            $tenant,
            function () use ($tenant, $originalConnection, $callbackException): never {
                $lockName = 'tp:'.substr(hash('sha256', (string) $tenant->getTenantKey()), 0, 60);
                $released = $originalConnection->selectOne(
                    'SELECT RELEASE_LOCK(?) AS released',
                    [$lockName],
                );
                expect((int) ($released->released ?? 0))->toBe(1);

                throw $callbackException;
            },
        );
    } catch (Throwable $exception) {
        $caught = $exception;
    }

    expect($caught)->toBe($callbackException)
        ->and(spl_object_id(DB::connection('tenant_lifecycle_lock')))
        ->not->toBe($originalConnectionObjectId);
});

test('expired running execution lease is reclaimed after worker loss', function (): void {
    [$tenant, $attempt] = makeOrchestratorAttempt();
    $attempt->forceFill([
        'state' => ProvisioningAttemptState::Running,
        'stage' => ProvisioningStage::Claimed,
        'execution_count' => 1,
        'claimed_at' => now()->subSeconds(
            (int) config('tenancy.provisioning_lease_seconds') + 1,
        ),
    ])->save();
    $tenant->forceFill(['status' => 'provisioning'])->save();

    app(ProvisionTenantAction::class)->provision((string) $attempt->getKey(), 1);

    expect($attempt->fresh()->state)->toBe(ProvisioningAttemptState::Succeeded)
        ->and($attempt->fresh()->execution_count)->toBe(2)
        ->and($tenant->fresh()->status)->toBe('active');
});

test('deactivation after dispatch cannot be changed back to active by provisioning', function (): void {
    [$tenant, $attempt] = makeOrchestratorAttempt('active');

    DB::connection('central')->transaction(function () use ($tenant, $attempt): void {
        $lockedTenant = Tenant::query()->whereKey($tenant->getTenantKey())->lockForUpdate()->firstOrFail();
        $lockedAttempt = TenantProvisioningAttempt::query()->whereKey($attempt->getKey())->lockForUpdate()->firstOrFail();
        $lockedTenant->forceFill([
            'status' => 'inactive',
            'requested_status' => 'inactive',
        ])->save();
        $lockedAttempt->forceFill(['desired_status' => 'inactive'])->save();
    });

    app(ProvisionTenantAction::class)->provision((string) $attempt->getKey(), 1);

    expect($tenant->fresh()->status)->toBe('inactive')
        ->and($tenant->fresh()->requested_status)->toBe('inactive')
        ->and($attempt->fresh()->state)->toBe(ProvisioningAttemptState::Succeeded)
        ->and($attempt->fresh()->desired_status)->toBe('inactive');
});

test('existing unsafe tenant database is quarantined and never adopted', function (
    string $markerMode,
    ProvisioningErrorCode $expectedError,
): void {
    [$tenant, $attempt] = makeOrchestratorAttempt();
    createOrchestratorDatabase($tenant);

    if ($markerMode !== 'unmarked') {
        app(TenantDatabaseOwnershipMarker::class)->create(
            DB::connection('tenant_provisioner'),
            $tenant,
            $markerMode === 'legacy'
                ? TenantDatabaseOwnerKind::LegacyCopy
                : TenantDatabaseOwnerKind::Provisioning,
            (string) Str::uuid(),
        );
    }

    try {
        app(ProvisionTenantAction::class)->provision((string) $attempt->getKey(), 1);
        $this->fail('Expected unsafe database refusal.');
    } catch (TenantProvisioningException $exception) {
        expect($exception->errorCode)->toBe($expectedError)
            ->and($exception->getMessage())->toBe($expectedError->safeMessage())
            ->and($exception->getPrevious())->toBeNull();
    }

    $manager = app(SafeMySqlDatabaseManager::class);
    $manager->setConnection('tenant_provisioner');

    expect($manager->databaseExists(MySqlTenantIdentifier::databaseNameFor($tenant)))->toBeTrue()
        ->and($attempt->fresh()->state)->toBe(ProvisioningAttemptState::Failed)
        ->and($attempt->fresh()->error_code)->toBe($expectedError)
        ->and($tenant->fresh()->status)->toBe('failed')
        ->and($tenant->fresh()->provisioning_error)->toBe($expectedError->safeMessage())
        ->and($tenant->fresh()->provisioning_error)->not->toContain('SQL')
        ->and($tenant->fresh()->provisioning_error)->not->toContain('mysql');
})->with([
    'unmarked' => ['unmarked', ProvisioningErrorCode::DatabaseExistsUnmarked],
    'mismatched attempt marker' => ['mismatch', ProvisioningErrorCode::DatabaseMarkerMismatch],
    'legacy marker' => ['legacy', ProvisioningErrorCode::DatabaseMarkerMismatch],
]);

test('advisory lock timeout records a safe failure and same generation resumes later', function (): void {
    [$tenant, $attempt] = makeOrchestratorAttempt();
    $pdo = independentProvisionerPdo();
    $lockName = 'tp:'.substr(hash('sha256', (string) $tenant->getTenantKey()), 0, 60);
    $acquire = $pdo->prepare('SELECT GET_LOCK(?, 0)');
    $acquire->execute([$lockName]);
    expect((int) $acquire->fetchColumn())->toBe(1);
    $originalTimeout = config('tenancy.provisioning_lock_timeout');
    config()->set('tenancy.provisioning_lock_timeout', 0);

    try {
        expect(fn () => app(ProvisionTenantAction::class)->provision((string) $attempt->getKey(), 1))
            ->toThrow(TenantProvisioningException::class, ProvisioningErrorCode::DatabaseLockTimeout->safeMessage());
    } finally {
        config()->set('tenancy.provisioning_lock_timeout', $originalTimeout);
        $release = $pdo->prepare('SELECT RELEASE_LOCK(?)');
        $release->execute([$lockName]);
        expect((int) $release->fetchColumn())->toBe(1);
    }

    expect($attempt->fresh()->state)->toBe(ProvisioningAttemptState::Failed)
        ->and($attempt->fresh()->error_code)->toBe(ProvisioningErrorCode::DatabaseLockTimeout);

    app(ProvisionTenantAction::class)->provision((string) $attempt->getKey(), 1);

    expect($attempt->fresh()->state)->toBe(ProvisioningAttemptState::Succeeded)
        ->and($attempt->fresh()->execution_count)->toBe(2)
        ->and($tenant->fresh()->status)->toBe('active');
});

test('domain collision fails safely and retry completes after collision is removed', function (): void {
    [$tenant, $attempt] = makeOrchestratorAttempt();
    $blocker = Tenant::query()->create([
        'id' => 'domain-blocker-'.Str::lower(Str::random(10)),
        'shop_name' => 'Domain Blocker',
        'owner_name' => 'Domain Owner',
        'email' => 'domain-blocker-'.Str::lower(Str::random(10)).'@example.test',
        'status' => 'inactive',
        'requested_status' => 'inactive',
    ]);
    $GLOBALS['provisioned_test_tenant_ids'][(string) $blocker->getTenantKey()] = true;
    $blockerDomain = $blocker->domains()->create([
        'domain' => $tenant->getTenantKey().'.localhost',
    ]);

    expect(fn () => app(ProvisionTenantAction::class)->provision((string) $attempt->getKey(), 1))
        ->toThrow(TenantProvisioningException::class, ProvisioningErrorCode::DomainCreateFailed->safeMessage());

    expect($attempt->fresh()->state)->toBe(ProvisioningAttemptState::Failed)
        ->and($attempt->fresh()->stage)->toBe(ProvisioningStage::Verified)
        ->and($attempt->fresh()->error_code)->toBe(ProvisioningErrorCode::DomainCreateFailed)
        ->and($tenant->fresh()->status)->toBe('failed');

    $blockerDomain->delete();
    app(ProvisionTenantAction::class)->provision((string) $attempt->getKey(), 1);

    expect($attempt->fresh()->state)->toBe(ProvisioningAttemptState::Succeeded)
        ->and($tenant->fresh()->status)->toBe('active')
        ->and($tenant->domains()->where('domain', $tenant->getTenantKey().'.localhost')->count())->toBe(1);
});

test('late-stage repair reapplies new password hash without rehashing it', function (ProvisioningStage $failedStage): void {
    [$tenant, $attempt] = prepareOrchestratorAttemptAt($failedStage, 'active', 'Old-password');
    $newPlainPassword = 'New-password-'.Str::random(12);
    $newPasswordHash = Hash::make($newPlainPassword);
    $originalRounds = config('hashing.bcrypt.rounds');
    config()->set('hashing.bcrypt.rounds', (int) $originalRounds + 1);
    app('hash')->forgetDrivers();

    try {
        expect(Hash::needsRehash($newPasswordHash))->toBeTrue();
        $restarted = app(StartTenantProvisioning::class)->start(
            $tenant->fresh(),
            (string) $tenant->fresh()->requested_status,
            $newPasswordHash,
        );

        expect($restarted->run_generation)->toBe(2)
            ->and($restarted->stage)->toBe(ProvisioningStage::DatabaseCreated)
            ->and($restarted->migrated_at)->toBeNull()
            ->and($restarted->runtime_granted_at)->toBeNull()
            ->and($restarted->admin_created_at)->toBeNull()
            ->and($restarted->verified_at)->toBeNull();

        app(ProvisionTenantAction::class)->provision(
            (string) $restarted->getKey(),
            (int) $restarted->run_generation,
        );
    } finally {
        config()->set('hashing.bcrypt.rounds', $originalRounds);
        app('hash')->forgetDrivers();
    }

    tenancy()->initialize($tenant->fresh());
    try {
        $storedHash = (string) User::query()
            ->where('email', $tenant->email)
            ->firstOrFail()
            ->getRawOriginal('password');
    } finally {
        tenancy()->end();
    }

    expect($storedHash)->toBe($newPasswordHash)
        ->and(Hash::check($newPlainPassword, $storedHash))->toBeTrue()
        ->and($attempt->fresh()->state)->toBe(ProvisioningAttemptState::Succeeded)
        ->and($tenant->fresh()->status)->toBe('active');
})->with([
    'administrator created' => ProvisioningStage::AdminCreated,
    'verified' => ProvisioningStage::Verified,
]);

test('repair replays migrations and runtime grants before verification', function (string $failureMode): void {
    [$tenant, $attempt] = prepareOrchestratorAttemptAt(
        ProvisioningStage::Verified,
        'active',
        'Repair-replay-password',
    );
    $credential = $tenant->runtimeDatabaseCredential()->firstOrFail();
    $provisioner = DB::connection('tenant_provisioner');
    $database = MySqlTenantIdentifier::databaseNameFor($tenant);

    if ($failureMode === 'revoked grant') {
        $account = $provisioner->getPdo()->quote($credential->runtime_username)
            .'@'.$provisioner->getPdo()->quote($credential->runtime_account_host);
        $provisioner->unprepared("REVOKE ALL PRIVILEGES, GRANT OPTION FROM {$account}");
    } else {
        $quotedDatabase = MySqlTenantIdentifier::quoteIdentifier($database);
        $provisioner->unprepared(
            "DROP TABLE {$quotedDatabase}.`tenant_runtime_privilege_probes`",
        );
        $provisioner->delete(
            "DELETE FROM {$quotedDatabase}.`migrations` WHERE `migration` = ?",
            ['2026_07_20_000000_create_tenant_runtime_privilege_probes_table'],
        );
    }

    $restarted = app(StartTenantProvisioning::class)->start(
        $tenant,
        'active',
        (string) $attempt->admin_password_hash,
    );
    expect($restarted->stage)->toBe(ProvisioningStage::DatabaseCreated);

    app(ProvisionTenantAction::class)->provision(
        (string) $restarted->getKey(),
        (int) $restarted->run_generation,
    );

    $restarted->refresh();
    app(TenantRuntimePrivilegeVerifier::class)->verify(
        $tenant->fresh(),
        $tenant->runtimeDatabaseCredential()->firstOrFail(),
    );

    expect($restarted->state)->toBe(ProvisioningAttemptState::Succeeded)
        ->and($restarted->migrated_at)->not->toBeNull()
        ->and($restarted->runtime_granted_at)->not->toBeNull()
        ->and($restarted->verified_at)->not->toBeNull()
        ->and($provisioner->selectOne(
            'SELECT 1 AS present FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ?',
            [$database, 'tenant_runtime_privilege_probes'],
        ))->not->toBeNull();
})->with([
    'revoked grant',
    'missing probe migration',
]);

test('stale generation cannot run or fail a repaired attempt', function (): void {
    [$tenant, $attempt] = makeOrchestratorAttempt();
    $attempt->forceFill([
        'state' => ProvisioningAttemptState::Failed,
        'stage' => ProvisioningStage::Claimed,
        'error_code' => ProvisioningErrorCode::UnexpectedFailure,
        'failed_at' => now(),
    ])->save();
    $newHash = Hash::make('Repaired-password');
    $restarted = app(StartTenantProvisioning::class)->start($tenant, 'active', $newHash);

    app(ProvisionTenantAction::class)->provision((string) $attempt->getKey(), 1);
    (new ProvisionTenant((string) $attempt->getKey(), 1))->failed(new RuntimeException('stale raw error'));

    expect($restarted->fresh()->run_generation)->toBe(2)
        ->and($restarted->fresh()->state)->toBe(ProvisioningAttemptState::Pending)
        ->and($restarted->fresh()->error_code)->toBeNull()
        ->and($tenant->fresh()->status)->toBe('pending')
        ->and($tenant->fresh()->provisioning_error)->toBeNull();
});

/**
 * @return array{Tenant, TenantProvisioningAttempt, string, string}
 */
function makeOrchestratorAttempt(
    string $desiredStatus = 'active',
    string $plainPassword = 'Temporary-password',
): array {
    $id = 'provision-'.Str::lower(Str::random(10));
    $tenant = Tenant::query()->create([
        'id' => $id,
        'shop_name' => 'Provisioning '.$id,
        'owner_name' => 'Provisioning Owner',
        'email' => $id.'@example.test',
        'phone_number' => '09171234567',
        'status' => 'pending',
        'requested_status' => $desiredStatus,
    ]);
    $GLOBALS['provisioned_test_tenant_ids'][$id] = true;
    $GLOBALS['provisioned_test_tenant_databases'][$id] = true;
    $GLOBALS['provisioned_test_tenant_runtime_accounts'][$id] = true;
    $passwordHash = Hash::make($plainPassword);
    $attempt = app(StartTenantProvisioning::class)->start(
        $tenant,
        $desiredStatus,
        $passwordHash,
    );

    return [$tenant, $attempt, $plainPassword, $passwordHash];
}

/**
 * @return array{Tenant, TenantProvisioningAttempt, string, string}
 */
function prepareOrchestratorAttemptAt(
    ProvisioningStage $stage,
    string $desiredStatus = 'active',
    string $plainPassword = 'Temporary-password',
): array {
    [$tenant, $attempt, $plainPassword, $passwordHash] = makeOrchestratorAttempt(
        $desiredStatus,
        $plainPassword,
    );
    $attempt->forceFill([
        'state' => ProvisioningAttemptState::Running,
        'stage' => $stage === ProvisioningStage::Pending
            ? ProvisioningStage::Pending
            : ProvisioningStage::Claimed,
        'claimed_at' => $stage === ProvisioningStage::Pending ? null : now(),
    ])->save();

    if (orchestratorStageRank($stage) >= orchestratorStageRank(ProvisioningStage::DatabaseCreated)) {
        createOrchestratorDatabase($tenant);
        app(TenantDatabaseOwnershipMarker::class)->create(
            DB::connection('tenant_provisioner'),
            $tenant,
            TenantDatabaseOwnerKind::Provisioning,
            (string) $attempt->getKey(),
        );
        $attempt->forceFill([
            'stage' => ProvisioningStage::DatabaseCreated,
            'database_created_at' => now(),
        ])->save();
    }

    if (orchestratorStageRank($stage) >= orchestratorStageRank(ProvisioningStage::Migrated)) {
        app(TenantMigrationRunner::class)->migrate($tenant);
        $attempt->forceFill([
            'stage' => ProvisioningStage::Migrated,
            'migrated_at' => now(),
        ])->save();
    }

    if (orchestratorStageRank($stage) >= orchestratorStageRank(ProvisioningStage::RuntimeGranted)) {
        $credential = app(TenantRuntimeCredentialIssuer::class)->issueFor($tenant, $attempt);
        app(MySqlRuntimeAccountManager::class)->grant($tenant, $credential);
        $attempt->forceFill([
            'stage' => ProvisioningStage::RuntimeGranted,
            'runtime_granted_at' => now(),
        ])->save();
    }

    if (orchestratorStageRank($stage) >= orchestratorStageRank(ProvisioningStage::AdminCreated)) {
        $credential = $tenant->runtimeDatabaseCredential()->firstOrFail();
        app(MySqlTenantProvisioningLock::class)->run(
            $tenant,
            fn () => app(ScopedIssuedTenantConnection::class)->runForRunning(
                $tenant,
                $attempt,
                $credential,
                fn (string $connectionName) => DB::connection($connectionName)
                    ->table('users')
                    ->insert([
                        'name' => $tenant->owner_name,
                        'email' => $tenant->email,
                        'password' => $passwordHash,
                        'role' => 'shop_admin',
                        'is_active' => 1,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]),
            ),
        );
        $attempt->forceFill([
            'stage' => ProvisioningStage::AdminCreated,
            'admin_created_at' => now(),
        ])->save();
    }

    if ($stage === ProvisioningStage::Verified) {
        $credential = $tenant->runtimeDatabaseCredential()->firstOrFail();
        app(TenantRuntimePrivilegeVerifier::class)->verify($tenant, $credential);
        $attempt->forceFill([
            'stage' => ProvisioningStage::Verified,
            'verified_at' => now(),
        ])->save();
    }

    $attempt->forceFill([
        'state' => ProvisioningAttemptState::Failed,
        'error_code' => ProvisioningErrorCode::UnexpectedFailure,
        'failed_at' => now(),
    ])->save();
    $tenant->forceFill([
        'status' => 'failed',
        'provisioning_error' => ProvisioningErrorCode::UnexpectedFailure->safeMessage(),
        'provisioning_failed_at' => now(),
    ])->save();

    return [$tenant, $attempt, $plainPassword, $passwordHash];
}

function createOrchestratorDatabase(Tenant $tenant): void
{
    $manager = app(SafeMySqlDatabaseManager::class);
    $manager->setConnection('tenant_provisioner');
    $manager->createDatabase($tenant);
}

function orchestratorStageRank(ProvisioningStage $stage): int
{
    return match ($stage) {
        ProvisioningStage::Pending => 0,
        ProvisioningStage::Claimed => 1,
        ProvisioningStage::DatabaseCreated => 2,
        ProvisioningStage::Migrated => 3,
        ProvisioningStage::RuntimeGranted => 4,
        ProvisioningStage::AdminCreated => 5,
        ProvisioningStage::Verified => 6,
    };
}

function independentProvisionerPdo(): PDO
{
    $config = config('database.connections.tenant_provisioner');
    $dsn = sprintf(
        'mysql:host=%s;port=%s;dbname=%s;charset=%s',
        $config['host'],
        $config['port'],
        $config['database'],
        $config['charset'],
    );

    return new PDO($dsn, $config['username'], $config['password'], [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    ]);
}
