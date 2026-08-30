<?php

use App\Enums\ProvisioningAttemptState;
use App\Enums\ProvisioningErrorCode;
use App\Enums\ProvisioningStage;
use App\Enums\TenantDatabaseOwnerKind;
use App\Exceptions\TenantProvisioningException;
use App\Models\Tenant;
use App\Models\TenantProvisioningAttempt;
use App\Support\Tenancy\MySqlTenantIdentifier;
use App\Tenancy\SafeMySqlDatabaseManager;
use App\Tenancy\TenantDatabaseOwnershipMarker;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use PHPUnit\Framework\Assert;

test('provisioning attempt migration stores encrypted hidden credentials with enum casts', function (): void {
    expect(Schema::connection('central')->hasColumns('tenant_provisioning_attempts', [
        'id',
        'tenant_id',
        'attempt_number',
        'run_generation',
        'execution_count',
        'state',
        'stage',
        'desired_status',
        'admin_password_hash',
        'error_code',
        'claimed_at',
        'database_created_at',
        'migrated_at',
        'runtime_granted_at',
        'admin_created_at',
        'verified_at',
        'completed_at',
        'failed_at',
    ]))->toBeTrue();

    $suffix = Str::lower(Str::random(10));
    $tenant = makeProvisioningFoundationTenant('attempt-'.$suffix);
    $passwordHash = Hash::make('Temporary-password-'.$suffix);
    $attempt = TenantProvisioningAttempt::startForTenant(
        $tenant,
        1,
        'active',
        $passwordHash,
    );
    $attempt->forceFill([
        'state' => ProvisioningAttemptState::Running,
        'stage' => ProvisioningStage::Claimed,
        'error_code' => ProvisioningErrorCode::MigrationFailed,
        'claimed_at' => now(),
    ])->save();

    $tenant->forceFill(['current_provisioning_attempt_id' => $attempt->getKey()])->save();
    $rawHash = DB::connection('central')
        ->table('tenant_provisioning_attempts')
        ->where('id', $attempt->getKey())
        ->value('admin_password_hash');

    expect($attempt->fresh()->state)->toBe(ProvisioningAttemptState::Running)
        ->and($attempt->fresh()->stage)->toBe(ProvisioningStage::Claimed)
        ->and($attempt->fresh()->error_code)->toBe(ProvisioningErrorCode::MigrationFailed)
        ->and($attempt->fresh()->admin_password_hash)->toBe($passwordHash)
        ->and($rawHash)->not->toBe($passwordHash)
        ->and($attempt->fresh()->toArray())->not->toHaveKey('admin_password_hash')
        ->and((new TenantProvisioningAttempt)->isFillable('tenant_id'))->toBeFalse()
        ->and((new TenantProvisioningAttempt)->isFillable('state'))->toBeFalse()
        ->and($tenant->fresh()->currentProvisioningAttempt->is($attempt))->toBeTrue()
        ->and($attempt->fresh()->tenant->is($tenant))->toBeTrue();
});

test('current provisioning attempt must belong to the same tenant', function (): void {
    $suffix = Str::lower(Str::random(10));
    $tenantA = makeProvisioningFoundationTenant('attempt-owner-a-'.$suffix);
    $tenantB = makeProvisioningFoundationTenant('attempt-owner-b-'.$suffix);
    $attempt = TenantProvisioningAttempt::startForTenant(
        $tenantA,
        1,
        'active',
        Hash::make('Temporary-password-'.$suffix),
    );

    $tenantA->forceFill(['current_provisioning_attempt_id' => $attempt->getKey()])->save();
    expect($tenantA->fresh()->currentProvisioningAttempt->is($attempt))->toBeTrue();

    expect(fn () => DB::connection('central')->table('tenants')
        ->where('id', $tenantB->getTenantKey())
        ->update(['current_provisioning_attempt_id' => $attempt->getKey()]))
        ->toThrow(QueryException::class);
});

test('provisioning attempt ownership identifiers are immutable in the model', function (): void {
    $suffix = Str::lower(Str::random(10));
    $tenant = makeProvisioningFoundationTenant('attempt-immutable-'.$suffix);
    $attempt = TenantProvisioningAttempt::startForTenant(
        $tenant,
        1,
        'active',
        Hash::make('Temporary-password-'.$suffix),
    );

    foreach (['id' => (string) Str::uuid(), 'tenant_id' => 'other-'.$suffix, 'attempt_number' => 2] as $attribute => $value) {
        $candidate = $attempt->fresh();
        $candidate->forceFill([$attribute => $value]);

        expect(fn () => $candidate->save())
            ->toThrow(LogicException::class, "{$attribute} cannot be changed");
    }
});

test('provisioning ownership foreign keys restrict identifier updates', function (): void {
    $suffix = Str::lower(Str::random(10));
    $tenant = makeProvisioningFoundationTenant('attempt-fk-'.$suffix);
    $otherTenant = makeProvisioningFoundationTenant('attempt-fk-other-'.$suffix);
    $attempt = TenantProvisioningAttempt::startForTenant(
        $tenant,
        1,
        'active',
        Hash::make('Temporary-password-'.$suffix),
    );
    $tenant->forceFill(['current_provisioning_attempt_id' => $attempt->getKey()])->save();

    expect(fn () => DB::connection('central')->table('tenant_provisioning_attempts')
        ->where('id', $attempt->getKey())
        ->update(['tenant_id' => $otherTenant->getTenantKey()]))
        ->toThrow(QueryException::class)
        ->and(fn () => DB::connection('central')->table('tenant_provisioning_attempts')
            ->where('id', $attempt->getKey())
            ->update(['id' => (string) Str::uuid()]))
        ->toThrow(QueryException::class)
        ->and(fn () => DB::connection('central')->table('tenants')
            ->where('id', $tenant->getTenantKey())
            ->update(['id' => 'attempt-fk-renamed-'.$suffix]))
        ->toThrow(QueryException::class);
});

test('provisioning attempt factory rejects unrecognized password hashes', function (string $passwordHash): void {
    $suffix = Str::lower(Str::random(10));
    $tenant = makeProvisioningFoundationTenant('attempt-hash-'.$suffix);

    expect(fn () => TenantProvisioningAttempt::startForTenant($tenant, 1, 'active', $passwordHash))
        ->toThrow(InvalidArgumentException::class, 'recognized password hash');
})->with([
    'plain text' => 'temporary-password',
    'malformed bcrypt' => '$2y$10$malformed',
]);

test('ownership marker creates reads and verifies a provisioning marker', function (): void {
    $tenant = makeProvisioningFoundationDatabase('marker-match');
    $token = (string) Str::uuid();
    $marker = app(TenantDatabaseOwnershipMarker::class);
    $connection = DB::connection('central');

    $marker->create($connection, $tenant, TenantDatabaseOwnerKind::Provisioning, $token);

    expect($marker->read($connection, $tenant))->toBe([
        'tenant_id' => (string) $tenant->getTenantKey(),
        'database_name' => MySqlTenantIdentifier::databaseNameFor($tenant),
        'owner_type' => TenantDatabaseOwnerKind::Provisioning->value,
        'owner_token' => $token,
    ])->and($marker->assertOwnedBy(
        $connection,
        $tenant,
        TenantDatabaseOwnerKind::Provisioning,
        $token,
    ))->toHaveKey('owner_token', $token);
});

test('ownership marker rejects an existing unmarked database', function (): void {
    $tenant = makeProvisioningFoundationDatabase('marker-missing');

    expectProvisioningMarkerError(
        fn () => app(TenantDatabaseOwnershipMarker::class)->assertOwnedBy(
            DB::connection('central'),
            $tenant,
            TenantDatabaseOwnerKind::Provisioning,
            (string) Str::uuid(),
        ),
        ProvisioningErrorCode::DatabaseExistsUnmarked,
    );
});

test('ownership marker rejects a mismatched owner token', function (): void {
    $tenant = makeProvisioningFoundationDatabase('marker-token');
    $marker = app(TenantDatabaseOwnershipMarker::class);
    $connection = DB::connection('central');

    $marker->create($connection, $tenant, TenantDatabaseOwnerKind::Provisioning, (string) Str::uuid());

    expectProvisioningMarkerError(
        fn () => $marker->assertOwnedBy(
            $connection,
            $tenant,
            TenantDatabaseOwnerKind::Provisioning,
            (string) Str::uuid(),
        ),
        ProvisioningErrorCode::DatabaseMarkerMismatch,
    );
});

test('ownership marker keeps legacy copy and provisioning ownership distinct', function (): void {
    $tenant = makeProvisioningFoundationDatabase('marker-owner');
    $token = (string) Str::uuid();
    $marker = app(TenantDatabaseOwnershipMarker::class);
    $connection = DB::connection('central');

    $marker->create($connection, $tenant, TenantDatabaseOwnerKind::LegacyCopy, $token);
    expect($marker->assertOwnedBy(
        $connection,
        $tenant,
        TenantDatabaseOwnerKind::LegacyCopy,
        $token,
    ))->toHaveKey('owner_type', TenantDatabaseOwnerKind::LegacyCopy->value);

    expectProvisioningMarkerError(
        fn () => $marker->assertOwnedBy(
            $connection,
            $tenant,
            TenantDatabaseOwnerKind::Provisioning,
            $token,
        ),
        ProvisioningErrorCode::DatabaseMarkerMismatch,
    );
});

function makeProvisioningFoundationTenant(string $id): Tenant
{
    $tenant = Tenant::query()->create([
        'id' => $id,
        'shop_name' => 'Provisioning Foundation '.$id,
        'owner_name' => 'Test Owner',
        'email' => $id.'@example.test',
        'phone_number' => '09171234567',
        'status' => 'pending',
        'requested_status' => 'active',
    ]);

    $GLOBALS['provisioned_test_tenant_ids'][(string) $tenant->getTenantKey()] = true;

    return $tenant;
}

function makeProvisioningFoundationDatabase(string $purpose): Tenant
{
    assertDestructiveTestEnvironment();

    $tenant = makeProvisioningFoundationTenant($purpose.'-'.Str::lower(Str::random(10)));
    $GLOBALS['provisioned_test_tenant_databases'][(string) $tenant->getTenantKey()] = true;

    $manager = app(SafeMySqlDatabaseManager::class);
    $manager->setConnection('tenant_provisioner');
    $manager->createDatabase($tenant);

    return $tenant;
}

function expectProvisioningMarkerError(callable $operation, ProvisioningErrorCode $errorCode): void
{
    try {
        $operation();
    } catch (TenantProvisioningException $exception) {
        expect($exception->errorCode)->toBe($errorCode)
            ->and($exception->getMessage())->toBe($errorCode->safeMessage());

        return;
    }

    Assert::fail("Expected provisioning error [{$errorCode->value}] was not thrown.");
}
