<?php

declare(strict_types=1);

use App\Actions\Sales\BuildOfflineOwnerKeyAction;
use App\Models\CentralUser;
use App\Support\Legal\PolicyDocument;
use Illuminate\Foundation\Testing\DatabaseMigrations;

uses(DatabaseMigrations::class);

beforeEach(function (): void {
    config()->set('legal.require_terms_acceptance', true);
    ensureTestBackupReaderAccountExists();
    $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);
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
        ->assertSee('legal-gate-reader')
        ->assertSee('aria-label="Terms and Privacy Policy"', false)
        ->assertSee('inline-terms-title')
        ->assertSee('inline-privacy-title')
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
