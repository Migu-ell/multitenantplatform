<?php

use App\Enums\ProvisioningAttemptState;
use App\Enums\ProvisioningErrorCode;
use App\Enums\ProvisioningStage;
use App\Enums\TenantDatabaseOwnerKind;
use App\Exceptions\TenantProvisioningException;
use App\Models\Tenant;
use App\Models\TenantDatabaseCredential;
use App\Models\TenantProvisioningAttempt;
use App\Support\Tenancy\MySqlTenantIdentifier;
use App\Tenancy\MySqlRuntimeAccountManager;
use App\Tenancy\SafeMySqlDatabaseManager;
use App\Tenancy\TenantDatabaseOwnershipMarker;
use App\Tenancy\TenantMigrationRunner;
use App\Tenancy\TenantRuntimeCredentialIssuer;
use App\Tenancy\TenantRuntimePrivilegeVerifier;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

test('runtime credential is encrypted hidden and canonical', function (): void {
    [$tenant] = provisionTestTenant('runtime-credential-'.Str::lower(Str::random(10)), 'runtime-credential.test');
    $credential = $tenant->runtimeDatabaseCredential()->firstOrFail();
    $storedPassword = DB::connection('central')->table('tenant_database_credentials')
        ->where('tenant_id', $tenant->getTenantKey())
        ->value('runtime_password');
    $storedCredential = (array) DB::connection('central')
        ->table('tenant_database_credentials')
        ->where('tenant_id', $tenant->getTenantKey())
        ->first();

    expect($credential->canonical_database_name)->toBe(MySqlTenantIdentifier::databaseNameFor($tenant))
        ->and($credential->runtime_username)->toBe(MySqlTenantIdentifier::runtimeUsernameFor($tenant))
        ->and($storedPassword)->not->toBe($credential->runtime_password)
        ->and($storedCredential)->not->toHaveKey('runtime_username')
        ->and($storedCredential['runtime_account_key'])->not->toContain($credential->runtime_username)
        ->and($credential->toArray())->not->toHaveKey('runtime_password');
});

test('runtime resolver ignores poisoned tenant JSON', function (): void {
    [$tenant] = provisionTestTenant('runtime-poison-'.Str::lower(Str::random(10)), 'runtime-poison.test');
    $credential = $tenant->runtimeDatabaseCredential()->firstOrFail();
    $tenant->forceFill([
        'tenancy_db_name' => 'testing_hijacked',
        'tenancy_db_username' => 'tr_aaaaaaaaaaaaaaaaaaaaaaaa',
        'tenancy_db_password' => 'poisoned',
        'tenancy_db_url' => 'mysql://attacker.invalid/hijacked',
    ])->save();

    $connection = $tenant->fresh()->database()->connection();

    expect($connection['database'])->toBe(MySqlTenantIdentifier::databaseNameFor($tenant))
        ->and($connection['username'])->toBe($credential->runtime_username)
        ->and($connection['password'])->toBe($credential->runtime_password)
        ->not->toHaveKey('url');
});

test('runtime credential resolver fails closed for missing partial and mismatched records', function (): void {
    assertDestructiveTestEnvironment();

    $tenant = Tenant::query()->create([
        'id' => 'runtime-fail-'.Str::lower(Str::random(10)),
        'shop_name' => 'Runtime Fail Closed',
        'owner_name' => 'Test Owner',
        'email' => 'runtime-fail-'.Str::lower(Str::random(10)).'@example.test',
        'status' => 'pending',
        'requested_status' => 'active',
    ]);
    $GLOBALS['provisioned_test_tenant_ids'][(string) $tenant->getTenantKey()] = true;

    expect(fn () => $tenant->database()->connection())->toThrow(DomainException::class);

    $attempt = TenantProvisioningAttempt::startForTenant($tenant, 1, 'active', Hash::make('password'));
    $tenant->forceFill(['current_provisioning_attempt_id' => $attempt->getKey()])->save();
    $attempt->forceFill([
        'state' => ProvisioningAttemptState::Running,
        'stage' => ProvisioningStage::Migrated,
    ])->save();
    $credential = app(TenantRuntimeCredentialIssuer::class)->issueFor($tenant, $attempt);
    $attempt->forceFill(['stage' => ProvisioningStage::RuntimeGranted])->save();

    $credential->forceFill(['runtime_password' => ''])->save();
    expect(fn () => $tenant->fresh()->database()->connection())->toThrow(DomainException::class);

    $credential->forceFill([
        'runtime_password' => 'non-empty-test-password',
        'canonical_database_name' => 'testing_other_tenant',
    ])->save();

    expect(fn () => $tenant->fresh()->database()->connection())->toThrow(DomainException::class);
});

test('same attempt keeps runtime secret while new attempt rotates it', function (): void {
    assertDestructiveTestEnvironment();
    $tenant = makeRuntimeCredentialTenant('runtime-rotate-'.Str::lower(Str::random(10)));
    $issuer = app(TenantRuntimeCredentialIssuer::class);
    $firstAttempt = TenantProvisioningAttempt::startForTenant($tenant, 1, 'active', Hash::make('password'));
    $tenant->forceFill(['current_provisioning_attempt_id' => $firstAttempt->getKey()])->save();
    $firstAttempt->forceFill([
        'state' => ProvisioningAttemptState::Running,
        'stage' => ProvisioningStage::Migrated,
    ])->save();
    $first = $issuer->issueFor($tenant, $firstAttempt);
    $same = $issuer->issueFor($tenant, $firstAttempt);
    $firstAttempt->forceFill(['state' => ProvisioningAttemptState::Failed])->save();

    $next = TenantProvisioningAttempt::startForTenant($tenant, 2, 'active', Hash::make('password'));
    $tenant->forceFill([
        'status' => 'failed',
        'provisioned_at' => null,
        'current_provisioning_attempt_id' => $next->getKey(),
    ])->save();
    $next->forceFill([
        'state' => ProvisioningAttemptState::Running,
        'stage' => ProvisioningStage::Migrated,
    ])->save();

    $manager = app(SafeMySqlDatabaseManager::class);
    $manager->setConnection('tenant_provisioner');
    $manager->createDatabase($tenant);
    $GLOBALS['provisioned_test_tenant_databases'][(string) $tenant->getTenantKey()] = true;
    app(TenantDatabaseOwnershipMarker::class)->create(
        DB::connection('tenant_provisioner'),
        $tenant,
        TenantDatabaseOwnerKind::Provisioning,
        (string) $next->getKey(),
    );
    app(TenantMigrationRunner::class)->migrate($tenant);

    $rotated = $issuer->issueFor($tenant, $next);
    $GLOBALS['provisioned_test_tenant_runtime_accounts'][(string) $tenant->getTenantKey()] = true;
    app(MySqlRuntimeAccountManager::class)->grant($tenant, $rotated);
    $next->forceFill([
        'stage' => ProvisioningStage::RuntimeGranted,
        'runtime_granted_at' => now(),
    ])->save();

    expect(fn () => $tenant->fresh()->database()->connection())->toThrow(DomainException::class);
    $runtime = runtimeCredentialPdo($tenant, $rotated);
    $database = (string) $runtime->query('SELECT DATABASE()')->fetchColumn();
    $grants = collect($runtime->query('SHOW GRANTS FOR CURRENT_USER')->fetchAll(PDO::FETCH_COLUMN))
        ->implode("\n");

    expect($same->runtime_password)->toBe($first->runtime_password)
        ->and($rotated->runtime_password)->not->toBe($first->runtime_password)
        ->and($rotated->credential_generation)->toBe($first->credential_generation + 1)
        ->and($database)->toBe(MySqlTenantIdentifier::databaseNameFor($tenant))
        ->and($grants)->toContain('SELECT, INSERT, UPDATE, DELETE');
});

test('retry revokes an open old-generation runtime session before rotation', function (): void {
    [$tenant] = provisionTestTenant(
        'runtime-live-revoke-'.Str::lower(Str::random(8)),
        'runtime-live-revoke.test',
    );
    $attempt = $tenant->currentProvisioningAttempt()->firstOrFail();
    $oldCredential = $tenant->runtimeDatabaseCredential()->firstOrFail();
    $oldSession = runtimeCredentialPdo($tenant, $oldCredential);
    expect((int) $oldSession->query('SELECT 1')->fetchColumn())->toBe(1);

    $tenant->forceFill([
        'status' => 'failed',
        'provisioned_at' => null,
    ])->save();
    $attempt->forceFill([
        'run_generation' => (int) $attempt->run_generation + 1,
        'state' => ProvisioningAttemptState::Running,
        'stage' => ProvisioningStage::Migrated,
        'runtime_granted_at' => null,
        'admin_created_at' => null,
        'verified_at' => null,
        'completed_at' => null,
    ])->save();

    expect(fn () => $tenant->fresh()->database()->connection())->toThrow(DomainException::class);

    app(MySqlRuntimeAccountManager::class)->revokeForRotation(
        $tenant->fresh(),
        $oldCredential,
        $attempt->fresh(),
    );

    expect(fn () => $oldSession->exec(
        "INSERT INTO categories (id, name, created_at, updated_at) VALUES (987654, 'stale', NULL, NULL)",
    ))->toThrow(PDOException::class)
        ->and(fn () => runtimeCredentialPdo($tenant, $oldCredential))
        ->toThrow(PDOException::class);

    $rotated = app(TenantRuntimeCredentialIssuer::class)->issueFor(
        $tenant->fresh(),
        $attempt->fresh(),
        true,
    );
    app(MySqlRuntimeAccountManager::class)->grant($tenant->fresh(), $rotated);

    expect($rotated->issued_for_run_generation)->toBe((int) $attempt->run_generation)
        ->and($rotated->credential_generation)->toBe((int) $oldCredential->credential_generation + 1)
        ->and((int) runtimeCredentialPdo($tenant, $rotated)->query('SELECT 1')->fetchColumn())->toBe(1);
});

test('retry rotates runtime access with restricted production-style accounts', function (): void {
    assertDestructiveTestEnvironment();
    [$tenant] = provisionTestTenant(
        'runtime-restricted-'.Str::lower(Str::random(8)),
        'runtime-restricted.test',
    );
    $attempt = $tenant->currentProvisioningAttempt()->firstOrFail();
    $oldCredential = $tenant->runtimeDatabaseCredential()->firstOrFail();
    $oldSession = runtimeCredentialPdo($tenant, $oldCredential);
    $admin = DB::connection('tenant_provisioner');
    $pdo = $admin->getPdo();
    $provisionerName = 'test_prov_'.Str::lower(Str::random(8));
    $reaperName = 'test_reaper_'.Str::lower(Str::random(8));
    $provisionerAccount = $pdo->quote($provisionerName)."@'%'";
    $reaperAccount = $pdo->quote($reaperName)."@'%'";
    $runtimeAccount = $pdo->quote((string) $oldCredential->runtime_username)
        .'@'.$pdo->quote((string) $oldCredential->runtime_account_host);
    $database = MySqlTenantIdentifier::quoteDatabaseGrantIdentifier(
        MySqlTenantIdentifier::databaseNameFor($tenant),
    );
    $provisionerPassword = Str::random(32);
    $reaperPassword = Str::random(32);
    $originalProvisioner = config('database.connections.tenant_provisioner');
    $originalReaper = config('database.connections.tenant_session_reaper');

    $tenant->forceFill(['status' => 'failed', 'provisioned_at' => null])->save();
    $attempt->forceFill([
        'run_generation' => (int) $attempt->run_generation + 1,
        'state' => ProvisioningAttemptState::Running,
        'stage' => ProvisioningStage::Migrated,
        'runtime_granted_at' => null,
        'admin_created_at' => null,
        'verified_at' => null,
        'completed_at' => null,
    ])->save();

    try {
        $pdo->exec("CREATE USER {$provisionerAccount} IDENTIFIED BY ".$pdo->quote($provisionerPassword));
        $pdo->exec("CREATE USER {$reaperAccount} IDENTIFIED BY ".$pdo->quote($reaperPassword));
        $pdo->exec("GRANT CREATE USER ON *.* TO {$provisionerAccount}");
        $pdo->exec("GRANT SELECT, INSERT, UPDATE, DELETE ON {$database}.* TO {$provisionerAccount} WITH GRANT OPTION");
        $pdo->exec("GRANT PROCESS, CONNECTION_ADMIN ON *.* TO {$reaperAccount}");

        $restrictedProvisioner = $originalProvisioner;
        $restrictedProvisioner['database'] = null;
        $restrictedProvisioner['username'] = $provisionerName;
        $restrictedProvisioner['password'] = $provisionerPassword;
        $restrictedReaper = $originalReaper;
        $restrictedReaper['database'] = null;
        $restrictedReaper['username'] = $reaperName;
        $restrictedReaper['password'] = $reaperPassword;
        DB::purge('tenant_provisioner');
        DB::purge('tenant_session_reaper');
        config()->set('database.connections.tenant_provisioner', $restrictedProvisioner);
        config()->set('database.connections.tenant_session_reaper', $restrictedReaper);

        try {
            DB::connection('tenant_provisioner')->select("SHOW GRANTS FOR {$runtimeAccount}");
            $this->fail('Restricted provisioner unexpectedly inspected another account.');
        } catch (QueryException $exception) {
            expect((int) ($exception->errorInfo[1] ?? 0))->toBe(1142);
        }

        app(MySqlRuntimeAccountManager::class)->revokeForRotation(
            $tenant->fresh(),
            $oldCredential,
            $attempt->fresh(),
        );

        expect(fn () => $oldSession->query('SELECT 1'))->toThrow(PDOException::class);
        $remainingGrants = $pdo->query("SHOW GRANTS FOR {$runtimeAccount}")->fetchAll(PDO::FETCH_COLUMN);
        expect($remainingGrants)->toHaveCount(1)
            ->and($remainingGrants[0])->toStartWith('GRANT USAGE ON *.* TO ');

        $rotated = app(TenantRuntimeCredentialIssuer::class)->issueFor(
            $tenant->fresh(),
            $attempt->fresh(),
            true,
        );
        app(MySqlRuntimeAccountManager::class)->grant($tenant->fresh(), $rotated);
        expect((int) runtimeCredentialPdo($tenant, $rotated)->query('SELECT 1')->fetchColumn())->toBe(1);
    } finally {
        DB::purge('tenant_provisioner');
        DB::purge('tenant_session_reaper');
        config()->set('database.connections.tenant_provisioner', $originalProvisioner);
        config()->set('database.connections.tenant_session_reaper', $originalReaper);
        $pdo->exec("DROP USER IF EXISTS {$reaperAccount}");
        $pdo->exec("DROP USER IF EXISTS {$provisionerAccount}");
    }
});

test('candidate credential stays unavailable until runtime grant checkpoint', function (): void {
    assertDestructiveTestEnvironment();
    $tenant = makeRuntimeCredentialTenant('runtime-checkpoint-'.Str::lower(Str::random(10)));
    $attempt = TenantProvisioningAttempt::startForTenant($tenant, 1, 'active', Hash::make('password'));
    $tenant->forceFill(['current_provisioning_attempt_id' => $attempt->getKey()])->save();
    $attempt->forceFill([
        'state' => ProvisioningAttemptState::Running,
        'stage' => ProvisioningStage::Migrated,
    ])->save();
    $credential = app(TenantRuntimeCredentialIssuer::class)->issueFor($tenant, $attempt);

    expect(fn () => $tenant->fresh()->database()->connection())->toThrow(DomainException::class);

    foreach ([
        ProvisioningStage::RuntimeGranted,
        ProvisioningStage::AdminCreated,
        ProvisioningStage::DataCopied,
        ProvisioningStage::Verified,
    ] as $stage) {
        $attempt->forceFill(['stage' => $stage])->save();
        expect(fn () => $tenant->fresh()->database()->connection())
            ->toThrow(DomainException::class);
    }
});

test('succeeded provisioning resolver rejects legacy-only evidence', function (): void {
    [$tenant] = provisionTestTenant(
        'runtime-workflow-'.Str::lower(Str::random(8)),
        'runtime-workflow.test',
    );
    $attempt = $tenant->currentProvisioningAttempt()->firstOrFail();
    $attempt->forceFill(['data_copied_at' => now()])->save();

    expect(fn () => $tenant->fresh()->database()->connection())
        ->toThrow(DomainException::class);
});

test('pending and claimed attempts cannot issue or grant runtime credentials', function (
    ProvisioningAttemptState $state,
    ProvisioningStage $stage,
): void {
    assertDestructiveTestEnvironment();
    $tenant = makeRuntimeCredentialTenant('runtime-early-'.Str::lower(Str::random(10)));
    $attempt = TenantProvisioningAttempt::startForTenant($tenant, 1, 'active', Hash::make('password'));
    $tenant->forceFill(['current_provisioning_attempt_id' => $attempt->getKey()])->save();
    $attempt->forceFill(['state' => $state, 'stage' => $stage])->save();
    $credential = new TenantDatabaseCredential;
    $credential->forceFill([
        'tenant_id' => $tenant->getTenantKey(),
        'canonical_database_name' => MySqlTenantIdentifier::databaseNameFor($tenant),
        'runtime_account_key' => TenantDatabaseCredential::runtimeAccountKey(
            (string) $tenant->getTenantKey(),
            (string) config('tenancy.runtime_account_host'),
        ),
        'runtime_account_host' => (string) config('tenancy.runtime_account_host'),
        'runtime_password' => 'not-used-before-migration',
        'issued_for_attempt_id' => $attempt->getKey(),
        'issued_for_run_generation' => (int) $attempt->run_generation,
        'credential_generation' => 1,
    ])->save();

    foreach ([
        fn () => app(TenantRuntimeCredentialIssuer::class)->issueFor($tenant, $attempt),
        fn () => app(MySqlRuntimeAccountManager::class)->grant($tenant, $credential),
    ] as $operation) {
        try {
            $operation();
            $this->fail('Expected early-stage attempt conflict.');
        } catch (TenantProvisioningException $exception) {
            expect($exception->errorCode)->toBe(ProvisioningErrorCode::AttemptConflict);
        }
    }
})->with([
    'pending' => [ProvisioningAttemptState::Pending, ProvisioningStage::Pending],
    'claimed' => [ProvisioningAttemptState::Running, ProvisioningStage::Claimed],
]);

test('stale attempt cannot issue or grant runtime credentials', function (): void {
    [$tenant] = provisionTestTenant('runtime-stale-'.Str::lower(Str::random(10)), 'runtime-stale.test');
    $oldAttempt = $tenant->currentProvisioningAttempt()->firstOrFail();
    $credential = $tenant->runtimeDatabaseCredential()->firstOrFail();
    $nextAttempt = TenantProvisioningAttempt::startForTenant($tenant, 2, 'active', Hash::make('password'));
    $tenant->forceFill([
        'status' => 'failed',
        'provisioned_at' => null,
        'current_provisioning_attempt_id' => $nextAttempt->getKey(),
    ])->save();

    foreach ([
        fn () => app(TenantRuntimeCredentialIssuer::class)->issueFor($tenant, $oldAttempt),
        fn () => app(MySqlRuntimeAccountManager::class)->grant($tenant, $credential),
    ] as $operation) {
        try {
            $operation();
            $this->fail('Expected stale attempt conflict.');
        } catch (TenantProvisioningException $exception) {
            expect($exception->errorCode)->toBe(ProvisioningErrorCode::AttemptConflict);
        }
    }
});

test('active tenant cannot rotate runtime credential to a new attempt', function (): void {
    [$tenant] = provisionTestTenant('runtime-active-'.Str::lower(Str::random(10)), 'runtime-active.test');
    $nextAttempt = TenantProvisioningAttempt::startForTenant($tenant, 2, 'active', Hash::make('password'));
    $tenant->forceFill(['current_provisioning_attempt_id' => $nextAttempt->getKey()])->save();
    $nextAttempt->forceFill([
        'state' => ProvisioningAttemptState::Running,
        'stage' => ProvisioningStage::Migrated,
    ])->save();

    try {
        app(TenantRuntimeCredentialIssuer::class)->issueFor($tenant, $nextAttempt);
        $this->fail('Expected active tenant credential rotation conflict.');
    } catch (TenantProvisioningException $exception) {
        expect($exception->errorCode)->toBe(ProvisioningErrorCode::AttemptConflict);
    }
});

test('runtime account host accepts exact IPv4 and valid netmask only', function (): void {
    TenantDatabaseCredential::assertRuntimeAccountHost('10.0.0.10');
    TenantDatabaseCredential::assertRuntimeAccountHost('172.30.0.0/255.255.255.0');

    foreach ([
        'db.internal',
        '10.0.0.%',
        '999.0.0.1',
        '0.0.0.0',
        '8.8.8.8',
        '0.0.0.0/0.0.0.0',
        '8.8.0.0/255.255.0.0',
        '10.0.0.0/255.0.0.0',
        '172.30.0.9/255.255.255.0',
        '172.30.0.0/255.0.255.0',
    ] as $host) {
        expect(fn () => TenantDatabaseCredential::assertRuntimeAccountHost($host))->toThrow(DomainException::class);
    }

    $optIn = config('tenancy.destructive_tests_allowed');
    config()->set('tenancy.destructive_tests_allowed', false);
    try {
        expect(fn () => TenantDatabaseCredential::assertRuntimeAccountHost('%'))->toThrow(DomainException::class);
    } finally {
        config()->set('tenancy.destructive_tests_allowed', $optIn);
    }
});

test('runtime account has DML only and cannot read central or another tenant', function (): void {
    [$tenantA] = provisionTestTenant('runtime-a-'.Str::lower(Str::random(10)), 'runtime-a.test');
    [$tenantB] = provisionTestTenant('runtime-b-'.Str::lower(Str::random(10)), 'runtime-b.test');
    $credential = $tenantA->runtimeDatabaseCredential()->firstOrFail();

    app(TenantRuntimePrivilegeVerifier::class)->verify($tenantA, $credential, $tenantB);

    expect(true)->toBeTrue();
});

test('session reaping fails closed without global mysql capabilities', function (): void {
    assertDestructiveTestEnvironment();
    $username = 'reaper_no_priv_'.Str::lower(Str::random(8));
    $password = 'restricted-'.Str::random(24);
    $original = config('database.connections.tenant_session_reaper');
    $admin = DB::connection('tenant_provisioner');
    $account = $admin->getPdo()->quote($username).'@'.$admin->getPdo()->quote('%');
    $quotedPassword = $admin->getPdo()->quote($password);
    $databaseName = (string) config('database.connections.central.database');
    expect($databaseName)->toMatch('/\A[a-zA-Z0-9_]+\z/D');
    $database = '`'.$databaseName.'`';
    $admin->getPdo()->exec("CREATE USER {$account} IDENTIFIED BY {$quotedPassword}");
    $admin->getPdo()->exec("GRANT SELECT ON {$database}.* TO {$account}");

    try {
        $restricted = $original;
        $restricted['database'] = (string) config('database.connections.central.database');
        $restricted['username'] = $username;
        $restricted['password'] = $password;
        DB::purge('tenant_session_reaper');
        config()->set('database.connections.tenant_session_reaper', $restricted);

        try {
            app(MySqlRuntimeAccountManager::class)->assertRotationCapability();
            $this->fail('Expected missing session-reaper capability to fail closed.');
        } catch (TenantProvisioningException $exception) {
            expect($exception->errorCode)->toBe(ProvisioningErrorCode::RuntimeGrantFailed);
        }
    } finally {
        DB::purge('tenant_session_reaper');
        config()->set('database.connections.tenant_session_reaper', $original);
        DB::connection('tenant_provisioner')->getPdo()->exec("DROP USER IF EXISTS {$account}");
    }
});

test('runtime account grants are reset on retry', function (): void {
    [$tenant] = provisionTestTenant('runtime-grants-'.Str::lower(Str::random(10)), 'runtime-grants.test');
    $credential = $tenant->runtimeDatabaseCredential()->firstOrFail();
    $attempt = $tenant->currentProvisioningAttempt()->firstOrFail();
    $tenant->forceFill([
        'status' => 'failed',
        'provisioned_at' => null,
    ])->save();
    $attempt->forceFill([
        'state' => ProvisioningAttemptState::Running,
        'stage' => ProvisioningStage::RuntimeGranted,
        'completed_at' => null,
    ])->save();
    $provisioner = DB::connection('tenant_provisioner');
    $account = $provisioner->getPdo()->quote($credential->runtime_username).'@'.$provisioner->getPdo()->quote($credential->runtime_account_host);
    $database = MySqlTenantIdentifier::quoteDatabaseGrantIdentifier(MySqlTenantIdentifier::databaseNameFor($tenant));

    $provisioner->unprepared("GRANT CREATE ON {$database}.* TO {$account}");
    app(MySqlRuntimeAccountManager::class)->grant($tenant, $credential);

    app(TenantRuntimePrivilegeVerifier::class)->verify($tenant, $credential);

    expect(true)->toBeTrue();
});

test('runtime password never reaches Laravel query events during account grant', function (): void {
    [$tenant] = provisionTestTenant('runtime-redaction-'.Str::lower(Str::random(10)), 'runtime-redaction.test');
    $credential = $tenant->runtimeDatabaseCredential()->firstOrFail();
    $attempt = $tenant->currentProvisioningAttempt()->firstOrFail();
    $tenant->forceFill([
        'status' => 'failed',
        'provisioned_at' => null,
    ])->save();
    $attempt->forceFill([
        'state' => ProvisioningAttemptState::Running,
        'stage' => ProvisioningStage::RuntimeGranted,
        'completed_at' => null,
    ])->save();
    $secret = (string) $credential->runtime_password;
    $observedQueries = [];

    DB::listen(static function (QueryExecuted $event) use (&$observedQueries): void {
        $observedQueries[] = [
            'sql' => $event->sql,
            'bindings' => $event->bindings,
        ];
    });
    app(MySqlRuntimeAccountManager::class)->grant($tenant, $credential);
    DB::connection('central')->selectOne('SELECT 1 AS listener_probe');

    expect($observedQueries)->not->toBeEmpty();
    foreach ($observedQueries as $query) {
        expect($query['sql'])->not->toContain($secret);
        foreach ($query['bindings'] as $binding) {
            if (is_string($binding)) {
                expect($binding)->not->toContain($secret);
            }
        }
    }
});

function makeRuntimeCredentialTenant(string $id): Tenant
{
    $tenant = Tenant::query()->create([
        'id' => $id,
        'shop_name' => 'Runtime Credential '.$id,
        'owner_name' => 'Test Owner',
        'email' => $id.'@example.test',
        'phone_number' => '09171234567',
        'status' => 'pending',
        'requested_status' => 'active',
    ]);
    $GLOBALS['provisioned_test_tenant_ids'][(string) $tenant->getTenantKey()] = true;

    return $tenant;
}

function runtimeCredentialPdo(
    Tenant $tenant,
    TenantDatabaseCredential $credential,
): PDO {
    $template = config('database.connections.tenant_template');
    $host = (string) ($template['host'] ?? '');
    $port = (string) ($template['port'] ?? '3306');
    $database = MySqlTenantIdentifier::databaseNameFor($tenant);

    return new PDO(
        "mysql:host={$host};port={$port};dbname={$database};charset=utf8mb4",
        (string) $credential->runtime_username,
        (string) $credential->runtime_password,
        [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_EMULATE_PREPARES => false,
        ],
    );
}
