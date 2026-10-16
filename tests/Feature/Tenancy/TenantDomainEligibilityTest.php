<?php

use App\Contracts\Tenancy\TenantRuntimeConnectionResolver;
use App\Enums\ProvisioningAttemptState;
use App\Enums\ProvisioningErrorCode;
use App\Enums\ProvisioningStage;
use App\Http\Middleware\EnsureTenantDomainIsEligible;
use App\Models\CentralUser;
use App\Models\Tenant;
use App\Models\TenantProvisioningAttempt;
use App\Support\Tenancy\HostOnlySessionConfiguration;
use App\Support\Tenancy\MySqlTenantIdentifier;
use App\ValueObjects\TenantRuntimeCredentials;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Stancl\Tenancy\Events\TenancyInitialized;
use Stancl\Tenancy\Middleware\InitializeTenancyByDomain;
use Stancl\Tenancy\Middleware\PreventAccessFromCentralDomains;

test('pending running failed inactive and unready tenant domains fail before runtime resolution', function (
    string $tenantStatus,
    ?ProvisioningAttemptState $attemptState,
    ?ProvisioningStage $attemptStage,
    int $expectedStatus,
    string $expectedWorkspaceStatus,
): void {
    $tenant = makeTenantDomainState(
        'eligibility-'.$expectedWorkspaceStatus,
        $tenantStatus,
        $attemptState,
        $attemptStage,
    );
    $resolver = countingRuntimeResolver();
    Event::fake([TenancyInitialized::class]);

    foreach (['/login', '/tenancy/assets/private.txt'] as $path) {
        $this->getJson('http://'.$tenant->domains->first()->domain.$path)
            ->assertStatus($expectedStatus)
            ->assertJsonPath('workspace_status', $expectedWorkspaceStatus);
    }

    expect($resolver->calls)->toBe(0)
        ->and(tenancy()->initialized)->toBeFalse();
    Event::assertNotDispatched(TenancyInitialized::class);
})->with([
    'pending' => [
        'pending',
        ProvisioningAttemptState::Pending,
        ProvisioningStage::Pending,
        503,
        'pending',
    ],
    'running before verification' => [
        'provisioning',
        ProvisioningAttemptState::Running,
        ProvisioningStage::Migrated,
        503,
        'provisioning',
    ],
    'failed' => [
        'failed',
        ProvisioningAttemptState::Failed,
        ProvisioningStage::Migrated,
        503,
        'failed',
    ],
    'inactive' => [
        'inactive',
        null,
        null,
        403,
        'inactive',
    ],
    'active but unready' => [
        'active',
        null,
        null,
        503,
        'unavailable',
    ],
]);

test('unknown and invalid tenant hosts are rejected without runtime resolution', function (string $host): void {
    $resolver = countingRuntimeResolver();
    Event::fake([TenancyInitialized::class]);

    foreach (['/login', '/tenancy/assets/private.txt'] as $path) {
        $this->getJson("http://{$host}{$path}")
            ->assertNotFound()
            ->assertJsonMissingPath('workspace_status');
    }

    expect($resolver->calls)->toBe(0)
        ->and(tenancy()->initialized)->toBeFalse();
    Event::assertNotDispatched(TenancyInitialized::class);
})->with([
    'unknown trusted subdomain' => 'unknown.localhost',
    'invalid hostname label' => 'invalid_host.localhost',
]);

test('pending tenant domain renders a safe central status page', function (): void {
    $tenant = makeTenantDomainState(
        'eligibility-status-page',
        'pending',
        ProvisioningAttemptState::Pending,
        ProvisioningStage::Pending,
    );

    $this->get('http://'.$tenant->domains->first()->domain.'/login')
        ->assertServiceUnavailable()
        ->assertHeader('Retry-After', '60')
        ->assertSeeText('Workspace setup in progress')
        ->assertSeeText($tenant->shop_name)
        ->assertDontSee('SQLSTATE')
        ->assertDontSee('DB_PASSWORD');
});

test('application health route never initializes a pending tenant', function (): void {
    $tenant = makeTenantDomainState(
        'eligibility-health',
        'pending',
        ProvisioningAttemptState::Pending,
        ProvisioningStage::Pending,
    );
    $resolver = countingRuntimeResolver();

    $this->getJson('http://'.$tenant->domains->first()->domain.'/up')
        ->assertOk()
        ->assertJsonPath('status', 'up');

    expect($resolver->calls)->toBe(0)
        ->and(tenancy()->initialized)->toBeFalse()
        ->and(tenant())->toBeNull();
});

test('hostless local temporary storage routes are disabled', function (): void {
    expect(config('filesystems.disks.local.serve'))->toBeFalse()
        ->and(Route::getRoutes()->getByName('storage.local'))->toBeNull()
        ->and(Route::getRoutes()->getByName('storage.local.upload'))->toBeNull();
});

test('verified active tenant initializes once and returns to central context', function (): void {
    [$tenant] = provisionTestTenant('eligible-active', 'eligible-active.test');
    $resolver = countingRuntimeResolver();
    $initialized = 0;
    Event::listen(TenancyInitialized::class, function () use (&$initialized): void {
        $initialized++;
    });

    $this->get('http://eligible-active.test/login')
        ->assertOk()
        ->assertSeeText('Sign in to Test eligible-active');

    expect($resolver->calls)->toBeGreaterThan(0)
        ->and($initialized)->toBe(1)
        ->and(tenancy()->initialized)->toBeFalse()
        ->and($tenant->fresh()->status)->toBe('active');
});

test('verified active tenant can serve tenant assets through the guarded route', function (): void {
    [$tenant] = provisionTestTenant('eligible-assets', 'eligible-assets.test');
    $assetPath = 'eligibility/tenant-asset.txt';
    initializeTestTenant($tenant);
    Storage::disk('public')->put($assetPath, 'tenant asset boundary');
    tenancy()->end();

    try {
        $response = $this->get('http://eligible-assets.test/tenancy/assets/'.$assetPath)
            ->assertOk();

        expect(file_get_contents($response->baseResponse->getFile()->getPathname()))
            ->toBe('tenant asset boundary');
    } finally {
        initializeTestTenant($tenant);
        Storage::disk('public')->delete($assetPath);
        tenancy()->end();
    }

    expect(tenancy()->initialized)->toBeFalse();
});

test('tenant provisioned inactive becomes eligible after later activation', function (): void {
    [$tenant] = provisionTestTenant(
        'eligible-later-activation',
        'eligible-later-activation.test',
        ['status' => 'inactive'],
    );
    tenancy()->end();
    $tenant->forceFill(['requested_status' => 'active'])->save();
    $tenant->activate();

    $this->get('http://eligible-later-activation.test/login')
        ->assertOk()
        ->assertSeeText('Sign in to Test eligible-later-activation');

    expect(tenancy()->initialized)->toBeFalse()
        ->and($tenant->fresh()->status)->toBe('active')
        ->and($tenant->currentProvisioningAttempt->desired_status)->toBe('inactive');
});

test('active tenant with a corrupted encrypted credential fails closed without details', function (): void {
    [$tenant] = provisionTestTenant('eligibility-corrupt', 'eligibility-corrupt.test');
    tenancy()->end();
    DB::connection('central')
        ->table('tenant_database_credentials')
        ->where('tenant_id', $tenant->getTenantKey())
        ->update(['runtime_password' => 'not-an-encrypted-value']);
    $resolver = countingRuntimeResolver();

    $this->getJson('http://eligibility-corrupt.test/login')
        ->assertServiceUnavailable()
        ->assertJsonPath('workspace_status', 'unavailable')
        ->assertJsonMissingPath('exception');

    expect($resolver->calls)->toBe(0)
        ->and(tenancy()->initialized)->toBeFalse();
});

test('eligibility middleware ends tenant context when downstream throws', function (): void {
    provisionTestTenant('eligibility-throws', 'eligibility-throws.test');
    tenancy()->end();

    Route::get('/_eligibility/throws', fn () => throw new RuntimeException('downstream test failure'))
        ->middleware([
            EnsureTenantDomainIsEligible::class,
            InitializeTenancyByDomain::class,
            PreventAccessFromCentralDomains::class,
        ]);

    try {
        $this->withoutExceptionHandling()
            ->get('http://eligibility-throws.test/_eligibility/throws');
    } catch (RuntimeException $exception) {
        expect($exception->getMessage())->toBe('downstream test failure');
    }

    expect(tenancy()->initialized)->toBeFalse()
        ->and(tenant())->toBeNull();
});

test('central tenant detail stays central for unavailable tenants', function (): void {
    $tenant = makeTenantDomainState(
        'central-unavailable',
        'failed',
        ProvisioningAttemptState::Failed,
        ProvisioningStage::Migrated,
    );
    $resolver = countingRuntimeResolver();
    $admin = CentralUser::query()->create([
        'name' => 'Platform Admin',
        'email' => 'platform-admin@example.test',
        'password' => Hash::make('password'),
        'role' => 'super_admin',
        'is_active' => true,
    ]);

    $this->actingAs($admin, 'central')
        ->get('http://localhost/admin/tenants/'.$tenant->getTenantKey())
        ->assertOk()
        ->assertSeeText('Staff is unavailable while provisioning needs repair')
        ->assertSeeText('MAGJP did not query an unverified tenant runtime');

    expect($resolver->calls)->toBe(0)
        ->and(tenancy()->initialized)->toBeFalse();
});

test('central tenant detail reads staff only for a verified reachable database', function (): void {
    [$tenant, $tenantAdmin] = provisionTestTenant(
        'central-available',
        'central-available.test',
    );
    tenancy()->end();
    $admin = makeCentralPlatformAdmin('available');

    $this->actingAs($admin, 'central')
        ->get('http://localhost/admin/tenants/'.$tenant->getTenantKey())
        ->assertOk()
        ->assertSeeText($tenantAdmin->email)
        ->assertSeeText('1 account loaded from this tenant workspace');

    expect(tenancy()->initialized)->toBeFalse();
});

test('central tenant detail handles an unexpected tenant database outage safely', function (): void {
    [$tenant] = provisionTestTenant('central-outage', 'central-outage.test');
    tenancy()->end();
    $databaseName = MySqlTenantIdentifier::databaseNameFor($tenant);
    DB::purge('tenant');
    DB::connection('tenant_provisioner')->statement(
        'DROP DATABASE '.MySqlTenantIdentifier::quoteIdentifier($databaseName),
    );
    $admin = makeCentralPlatformAdmin('outage');

    $this->actingAs($admin, 'central')
        ->get('http://localhost/admin/tenants/'.$tenant->getTenantKey())
        ->assertOk()
        ->assertSeeText('Staff could not be loaded safely')
        ->assertDontSee('SQLSTATE')
        ->assertDontSee($databaseName);

    expect(tenancy()->initialized)->toBeFalse()
        ->and(tenant())->toBeNull();
});

test('session cookies are host-only for central and tenant domains', function (): void {
    provisionTestTenant('host-only-session', 'host-only-session.test');

    expect(config('session.domain'))->toBeNull();

    $centralCookies = $this->get('http://localhost/admin/login')->headers->getCookies();
    $tenantCookies = $this->get('http://host-only-session.test/login')->headers->getCookies();

    expect($centralCookies)->not->toBeEmpty()
        ->and($tenantCookies)->not->toBeEmpty();

    foreach ([...$centralCookies, ...$tenantCookies] as $cookie) {
        expect($cookie->getDomain())->toBeNull();
    }

    expect(file_get_contents(base_path('.env.example')))->toMatch('/^SESSION_DOMAIN=$/m')
        ->and(file_get_contents(base_path('docker/production/runtime.env.example')))->toMatch('/^SESSION_DOMAIN=$/m')
        ->and(file_get_contents(base_path('docs/cloudflare-tunnel-testing.md')))
        ->not->toMatch('/^SESSION_DOMAIN=\\./m');
});

test('production-like environments reject shared session cookie domains at startup', function (): void {
    $originalDomain = config('session.domain');
    $originalSecure = config('session.secure');
    $originalHttpOnly = config('session.http_only');

    try {
        config()->set('session.domain', '.example.test');

        expect(fn () => HostOnlySessionConfiguration::assertValid('production'))
            ->toThrow(
                RuntimeException::class,
                'SESSION_DOMAIN must be empty',
            );

        HostOnlySessionConfiguration::assertValid('testing');
        config()->set('session.secure', true);
        config()->set('session.http_only', true);
        config()->set('session.domain', '');
        HostOnlySessionConfiguration::assertValid('staging');
        config()->set('session.domain', null);
        HostOnlySessionConfiguration::assertValid('production');
    } finally {
        config()->set('session.domain', $originalDomain);
        config()->set('session.secure', $originalSecure);
        config()->set('session.http_only', $originalHttpOnly);
    }
});

test('production authentication cookies must be secure and HttpOnly', function (): void {
    config()->set('session.domain', null);
    config()->set('session.secure', false);
    config()->set('session.http_only', true);
    expect(fn () => HostOnlySessionConfiguration::assertValid('production'))
        ->toThrow(RuntimeException::class, 'Secure and HttpOnly');
    config()->set('session.secure', true);
    config()->set('session.http_only', false);
    expect(fn () => HostOnlySessionConfiguration::assertValid('staging'))
        ->toThrow(RuntimeException::class, 'Secure and HttpOnly');
    config()->set('session.http_only', true);
    HostOnlySessionConfiguration::assertValid('production');
});

function makeTenantDomainState(
    string $id,
    string $tenantStatus,
    ?ProvisioningAttemptState $attemptState,
    ?ProvisioningStage $attemptStage,
): Tenant {
    $tenant = Tenant::query()->create([
        'id' => $id,
        'shop_name' => 'Eligibility '.$id,
        'owner_name' => 'Eligibility Owner',
        'email' => $id.'@example.test',
        'phone_number' => '09171234567',
        'status' => $tenantStatus,
        'requested_status' => $tenantStatus === 'inactive' ? 'inactive' : 'active',
    ]);
    $tenant->domains()->create(['domain' => $id.'.localhost']);

    if ($attemptState !== null && $attemptStage !== null) {
        $attempt = TenantProvisioningAttempt::startForTenant(
            $tenant,
            1,
            $tenant->requested_status,
            Hash::make('password'),
        );
        $attempt->forceFill([
            'state' => $attemptState,
            'stage' => $attemptStage,
            'claimed_at' => $attemptState === ProvisioningAttemptState::Pending ? null : now(),
            'failed_at' => $attemptState === ProvisioningAttemptState::Failed ? now() : null,
            'error_code' => $attemptState === ProvisioningAttemptState::Failed
                ? ProvisioningErrorCode::UnexpectedFailure
                : null,
        ])->save();
        $tenant->forceFill(['current_provisioning_attempt_id' => $attempt->getKey()])->save();
    }

    return $tenant->fresh('domains');
}

function countingRuntimeResolver(): object
{
    $delegate = app(TenantRuntimeConnectionResolver::class);
    $resolver = new class($delegate) implements TenantRuntimeConnectionResolver
    {
        public int $calls = 0;

        public function __construct(private readonly TenantRuntimeConnectionResolver $delegate) {}

        public function resolve(Tenant $tenant): TenantRuntimeCredentials
        {
            $this->calls++;

            return $this->delegate->resolve($tenant);
        }
    };

    app()->instance(TenantRuntimeConnectionResolver::class, $resolver);

    return $resolver;
}

function makeCentralPlatformAdmin(string $suffix): CentralUser
{
    return CentralUser::query()->create([
        'name' => 'Platform Admin',
        'email' => "platform-admin-{$suffix}@example.test",
        'password' => Hash::make('password'),
        'role' => 'super_admin',
        'is_active' => true,
    ]);
}
