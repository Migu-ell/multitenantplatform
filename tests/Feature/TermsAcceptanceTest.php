<?php

declare(strict_types=1);

use App\Actions\Sales\BuildOfflineOwnerKeyAction;
use App\Models\CentralUser;
use App\Models\User;
use App\Support\Legal\PolicyDocument;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Auth;

uses(DatabaseMigrations::class);

beforeEach(function (): void {
    config()->set('legal.require_terms_acceptance', true);
    ensureTestBackupReaderAccountExists();
    $this->withoutMiddleware(ThrottleRequests::class);
});

afterEach(function (): void {
    if (isset($GLOBALS['legal_documents_directory'])) {
        $directory = $GLOBALS['legal_documents_directory'];
        foreach (glob($directory.'/*.md') ?: [] as $file) {
            unlink($file);
        }
        rmdir($directory);
        unset($GLOBALS['legal_documents_directory']);
    }
});

function useSyntheticLegalDocuments(string $version = '1.0', bool $draft = false): void
{
    $directory = sys_get_temp_dir().'/mtp-legal-'.bin2hex(random_bytes(8));
    mkdir($directory, 0700);
    $GLOBALS['legal_documents_directory'] = $directory;
    app()->instance(PolicyDocument::class, new PolicyDocument($directory));
    writeSyntheticLegalDocuments($directory, $version, $draft);
}

function writeSyntheticLegalDocuments(string $directory, string $version, bool $draft = false): void
{
    $placeholder = $draft ? ' [Operator name]' : '';
    foreach (['terms' => 'Terms and Conditions', 'privacy' => 'Privacy Policy'] as $name => $title) {
        $filename = $name === 'terms' ? 'terms-of-service.md' : 'privacy-policy.md';
        file_put_contents($directory.'/'.$filename, "# {$title}\n\n**Multi Tenant Platform (MTP)**\n**Effective date:** 2020-01-01\n**Last updated:** 2020-01-01\n**Version:** {$version}\n\nSynthetic evaluation policy.{$placeholder}\n");
    }
}

test('draft policies do not gate access or record an acceptance', function (): void {
    useSyntheticLegalDocuments(draft: true);
    $admin = CentralUser::query()->create([
        'name' => 'Draft Admin',
        'email' => 'draft-admin@example.test',
        'password' => 'password',
        'role' => 'super_admin',
        'is_active' => true,
    ]);

    $this->actingAs($admin, 'central')
        ->get('http://localhost/admin/dashboard')->assertOk();
    $this->post('http://localhost/legal/accept', [
        'terms_accepted' => '1',
        'terms_version' => '1.0',
    ])->assertStatus(409);

    expect($admin->fresh()->terms_accepted_version)->toBeNull()
        ->and($admin->fresh()->terms_accepted_at)->toBeNull();
});

test('central administrators can continue without accepting finalized or renewed policies', function (): void {
    useSyntheticLegalDocuments();
    $admin = CentralUser::query()->create([
        'name' => 'Central Admin',
        'email' => 'accept-admin@example.test',
        'password' => 'password',
        'role' => 'super_admin',
        'is_active' => true,
    ]);

    $this->actingAs($admin, 'central')
        ->get('http://localhost/admin/dashboard')->assertOk();
    $this->get('http://localhost/legal/accept')
        ->assertRedirect('http://localhost/admin/dashboard');
    $this->getJson('http://localhost/admin/dashboard')
        ->assertOk();

    $this->post('http://localhost/legal/accept', [
        'terms_accepted' => '1',
        'terms_version' => '1.0',
    ])->assertStatus(409);
    expect($admin->fresh()->terms_accepted_version)->toBeNull()
        ->and($admin->fresh()->terms_accepted_at)->toBeNull();

    writeSyntheticLegalDocuments($GLOBALS['legal_documents_directory'], '2.0');
    $this->get('http://localhost/admin/dashboard')->assertOk();
    $this->get('http://localhost/legal/accept')
        ->assertRedirect('http://localhost/admin/dashboard');
    $this->post('http://localhost/legal/accept', [
        'terms_accepted' => '1',
        'terms_version' => '2.0',
    ])->assertStatus(409);
    expect($admin->fresh()->terms_accepted_version)->toBeNull()
        ->and($admin->fresh()->terms_accepted_at)->toBeNull();
});

test('tenant acceptance stays in its own database and does not satisfy another tenant', function (): void {
    useSyntheticLegalDocuments();
    [$firstTenant, $firstUser] = provisionTestTenant('legal-first', 'legal-first.test');
    [$secondTenant, $secondUser] = provisionTestTenant('legal-second', 'legal-second.test');

    $this->actingAs($firstUser, 'web')
        ->withSession(['tenant_context_id' => $firstTenant->getTenantKey()])
        ->get('http://legal-first.test/dashboard')
        ->assertRedirect('http://legal-first.test/legal/accept');
    $ownerKey = app(BuildOfflineOwnerKeyAction::class)->execute($firstTenant, $firstUser);
    $this->get('http://legal-first.test/legal/accept')
        ->assertOk()
        ->assertViewHas('tenantContext', true)
        ->assertViewHas('offlineDeviceOwnerKey', $ownerKey)
        ->assertViewIs('auth.login')
        ->assertSee('login-policy-reader')
        ->assertSee('aria-label="Full Terms and Conditions and Privacy Notice"', false)
        ->assertSee('login-policy-title')
        ->assertSee('Synthetic evaluation policy.')
        ->assertSee('name="magjp-offline-owner-key" content="'.$ownerKey.'"', false)
        ->assertSee('data-offline-logout');
    $this->postJson('http://legal-first.test/sales/offline-sync', [])
        ->assertStatus(428);
    $this->post('http://legal-first.test/legal/accept', [
        'terms_accepted' => '1',
        'terms_version' => '1.0',
    ])->assertRedirect('http://legal-first.test/dashboard');
    writeSyntheticLegalDocuments($GLOBALS['legal_documents_directory'], '2.0');
    $this->getJson('http://legal-first.test/dashboard')->assertStatus(428);
    $this->postJson('http://legal-first.test/sales/offline-sync', [])
        ->assertStatus(422);

    $this->actingAs($secondUser, 'web')
        ->withSession(['tenant_context_id' => $secondTenant->getTenantKey()])
        ->get('http://legal-second.test/dashboard')
        ->assertRedirect('http://legal-second.test/legal/accept');
    tenancy()->initialize($secondTenant);
    try {
        expect($secondUser->fresh()->terms_accepted_at)->toBeNull();
    } finally {
        tenancy()->end();
    }
});

test('tenant login requires current agreement and records it only after verified credentials', function (): void {
    useSyntheticLegalDocuments();
    [$tenant, $user, $password] = provisionTestTenant('legal-login', 'legal-login.test');
    $base = 'http://legal-login.test';
    $credentials = ['email' => $user->email, 'password' => $password];

    $this->get($base.'/login')->assertOk()->assertSee('login-policy-dialog')->assertSee('name="terms_version" value="1.0"', false);
    $this->from($base.'/login')->post($base.'/login', $credentials + ['remember' => '1'])
        ->assertSessionHasErrors('terms_accepted')->assertSessionMissing('tenant_context_id')
        ->assertCookieMissing(Auth::guard('web')->getRecallerName());
    $this->assertGuest('web');
    $this->post($base.'/login', $credentials + ['terms_accepted' => '1', 'terms_version' => 'old'])->assertSessionHasErrors('terms_version');
    $this->post($base.'/login', ['email' => $user->email, 'password' => 'wrong', 'terms_accepted' => '1', 'terms_version' => '1.0'])->assertSessionHasErrors('email');
    $this->assertGuest('web');
    expect(session()->getOldInput('password'))->toBeNull();
    initializeTestTenant($tenant);
    expect($user->fresh()->terms_accepted_at)->toBeNull();
    tenancy()->end();

    $this->post($base.'/login', $credentials + ['terms_accepted' => '1', 'terms_version' => '1.0'])
        ->assertSessionHasNoErrors()->assertRedirect('/dashboard');
    $this->get($base.'/dashboard')->assertOk();
    initializeTestTenant($tenant);
    $acceptedAt = (string) $user->fresh()->terms_accepted_at;
    expect($user->fresh()->terms_accepted_version)->toBe('1.0');
    tenancy()->end();
    $this->post($base.'/logout');
    $this->travel(1)->minutes();
    $this->post($base.'/login', $credentials)->assertSessionHasNoErrors()->assertRedirect('/dashboard');
    initializeTestTenant($tenant);
    expect((string) $user->fresh()->terms_accepted_at)->toBe($acceptedAt);
    tenancy()->end();
    $this->post($base.'/logout');
    writeSyntheticLegalDocuments($GLOBALS['legal_documents_directory'], '2.0');
    $this->post($base.'/login', $credentials)->assertSessionHasErrors('terms_accepted');
    $this->assertGuest('web');
    $this->post($base.'/login', $credentials + ['terms_accepted' => '1', 'terms_version' => '1.0'])->assertSessionHasErrors('terms_version');
    $this->post($base.'/login', $credentials + ['terms_accepted' => '1', 'terms_version' => '2.0'])->assertSessionHasNoErrors()->assertRedirect('/dashboard');
});

test('json login challenges only verified credentials and preserves acceptance on later sign in', function (): void {
    useSyntheticLegalDocuments();
    [$tenant, $user, $password] = provisionTestTenant('legal-json', 'legal-json.test');
    $base = 'http://legal-json.test';
    $credentials = ['email' => $user->email, 'password' => $password, 'terms_version' => '1.0'];

    $this->postJson($base.'/login', [...$credentials, 'password' => 'incorrect'])
        ->assertUnprocessable()->assertJsonValidationErrors('email')->assertJsonMissingValidationErrors('terms_accepted');
    $this->postJson($base.'/login', $credentials)
        ->assertUnprocessable()->assertJsonValidationErrors('terms_accepted');
    $this->assertGuest('web');
    $this->postJson($base.'/login', [...$credentials, 'terms_version' => 'old', 'terms_accepted' => '1'])
        ->assertUnprocessable()->assertJsonValidationErrors('terms_version');
    $this->assertGuest('web');
    initializeTestTenant($tenant);
    expect($user->fresh()->terms_accepted_at)->toBeNull();
    tenancy()->end();

    $this->postJson($base.'/login', [...$credentials, 'terms_accepted' => '1'])
        ->assertOk()->assertJsonPath('redirect_to', $base.'/dashboard');
    initializeTestTenant($tenant);
    $acceptedAt = (string) $user->fresh()->terms_accepted_at;
    tenancy()->end();
    $this->post($base.'/logout');
    $this->postJson($base.'/login', $credentials)
        ->assertOk()->assertJsonPath('redirect_to', $base.'/dashboard');
    initializeTestTenant($tenant);
    expect((string) $user->fresh()->terms_accepted_at)->toBe($acceptedAt);
    tenancy()->end();
    $this->post($base.'/logout');

    [$otherTenant, $otherUser, $otherPassword] = provisionTestTenant('legal-json-other', 'legal-json-other.test');
    $this->postJson('http://legal-json-other.test/login', [
        'email' => $otherUser->email, 'password' => $otherPassword, 'terms_version' => '1.0',
    ])->assertUnprocessable()->assertJsonValidationErrors('terms_accepted');
    $this->assertGuest('web');
    initializeTestTenant($otherTenant);
    expect($otherUser->fresh()->terms_accepted_at)->toBeNull();
    tenancy()->end();
});

test('disabled and draft policies permit tenant login without recording agreement', function (bool $draft): void {
    useSyntheticLegalDocuments(draft: $draft);
    if (! $draft) {
        config()->set('legal.require_terms_acceptance', false);
    }
    [$tenant, $user, $password] = provisionTestTenant('legal-inactive', 'legal-inactive.test');
    $this->get('http://legal-inactive.test/login')->assertOk()->assertDontSee('login-policy-dialog');
    $this->post('http://legal-inactive.test/login', ['email' => $user->email, 'password' => $password])->assertRedirect('/dashboard');
    initializeTestTenant($tenant);
    expect($user->fresh()->terms_accepted_at)->toBeNull();
    tenancy()->end();
})->with([true, false]);

test('central login is exempt while staff still change assigned passwords after agreeing at login', function (): void {
    useSyntheticLegalDocuments();
    $central = CentralUser::query()->create([
        'name' => 'Synthetic Central', 'email' => 'central-terms@test.invalid',
        'password' => 'password', 'role' => 'super_admin', 'is_active' => true,
    ]);
    $this->get('http://localhost/admin/login')->assertOk()->assertDontSee('login-policy-dialog');
    $this->post('http://localhost/admin/login', ['email' => $central->email, 'password' => 'password'])
        ->assertSessionHasNoErrors()->assertRedirect('http://localhost/admin/dashboard');
    expect($central->fresh()->terms_accepted_at)->toBeNull();
    $this->post('http://localhost/logout');

    [$tenant] = provisionTestTenant('legal-staff', 'legal-staff.test');
    initializeTestTenant($tenant);
    $staff = User::query()->create([
        'name' => 'Synthetic Terms Cashier', 'username' => 'terms_cashier',
        'password' => 'Synthetic assigned password', 'role' => 'cashier', 'is_active' => true,
    ]);
    $staff->forceFill(['password_change_required' => true])->save();
    tenancy()->end();
    $this->post('http://legal-staff.test/login', [
        'email' => 'terms_cashier', 'password' => 'Synthetic assigned password',
        'terms_accepted' => '1', 'terms_version' => '1.0',
    ])->assertSessionHasNoErrors()->assertRedirect('http://legal-staff.test/staff-password/change');
    $this->get('http://legal-staff.test/dashboard')->assertRedirect('http://legal-staff.test/staff-password/change');
    initializeTestTenant($tenant);
    expect($staff->fresh()->terms_accepted_version)->toBe('1.0');
    tenancy()->end();
});
