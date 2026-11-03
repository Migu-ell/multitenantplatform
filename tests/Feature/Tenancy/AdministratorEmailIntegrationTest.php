<?php

use App\Actions\Tenancy\UpdateAdministratorEmail;
use App\Http\Controllers\SuperAdmin\TenantController;
use App\Http\Requests\SuperAdmin\UpdateTenantRequest;
use App\Models\CentralUser;
use App\Models\Tenant;
use App\Models\User;
use App\Notifications\AdministratorEmailConfirmationNotification;
use App\Notifications\CentralAdministratorEmailCodeNotification;
use App\Support\Auth\AdministratorEmailConfirmation;
use App\Support\Auth\CentralAdministratorEmailChallenge;
use App\Support\Auth\TenantSessionFingerprint;
use Illuminate\Support\Facades\Notification;

function integrationEmailAuthorization(CentralUser $actor, Tenant $tenant, User $administrator, array $data): array
{
    Notification::fake();
    $challenge = app(CentralAdministratorEmailChallenge::class)->issue($actor, $tenant, $administrator->id, $data);
    $notification = Notification::sent($actor, CentralAdministratorEmailCodeNotification::class)->last();
    preg_match('/six-digit code is: ([0-9]{6})/', implode(' ', $notification->toMail($actor)->introLines), $matches);

    return [...$data, 'challenge_id' => $challenge, 'code' => $matches[1]];
}

function integrationConfirmProposedEmail(Tenant $tenant): void
{
    $url = null;
    Notification::assertSentOnDemand(AdministratorEmailConfirmationNotification::class, function ($notification, $channels, $notifiable) use (&$url): bool {
        $url = $notification->toMail($notifiable)->actionUrl;

        return true;
    });
    parse_str(parse_url($url, PHP_URL_FRAGMENT), $fragment);
    $requestId = basename(parse_url($url, PHP_URL_PATH));
    app(UpdateAdministratorEmail::class)->confirm($tenant->fresh(), $requestId, $fragment['token']);
}

test('ready inactive tenant profiles expose the existing administrator email form', function (): void {
    [$tenant, $administrator] = provisionTestTenant('admin-email-inactive-ui', 'admin-email-inactive-ui.test');
    $tenant->forceFill(['status' => 'inactive', 'requested_status' => 'inactive'])->save();
    $actor = CentralUser::create(['name' => 'Platform Admin', 'email' => 'inactive-ui@example.test', 'password' => 'password', 'role' => 'super_admin', 'is_active' => true]);
    $this->actingAs($actor, 'central')->get(route('admin.tenants.show', $tenant))->assertOk()
        ->assertSee('Shop administrator email')->assertSee($administrator->email)
        ->assertSee(route('admin.tenants.administrators.email.code', [$tenant, $administrator->id]));
    expect(tenancy()->initialized)->toBeFalse();
});

test('a stale tenant details model cannot erase a pending administrator change', function (): void {
    [$stale, $administrator] = provisionTestTenant('admin-email-stale-details', 'admin-email-stale-details.test');
    $fresh = $stale->fresh();
    $pending = ['administrator_id' => $administrator->id, 'operation_id' => 'synthetic-operation', 'receipt' => 'private-marker'];
    $fresh->setAttribute('administrator_email_change', $pending);
    $fresh->setAttribute('administrator_email_changes', [['operation_id' => 'prior-operation']]);
    $fresh->save();
    $request = Mockery::mock(UpdateTenantRequest::class);
    $request->shouldReceive('validated')->once()->andReturn([
        'shop_name' => 'Updated shop', 'owner_name' => 'Updated owner',
        'phone_number' => '09171234567', 'business_address' => 'Synthetic address', 'status' => 'inactive',
    ]);
    app(TenantController::class)->update($request, $stale);
    $fresh->refresh();
    expect($fresh->shop_name)->toBe('Updated shop')
        ->and($fresh->getAttribute('administrator_email_change')['operation_id'])->toBe('synthetic-operation')
        ->and($fresh->getAttribute('administrator_email_changes'))->toHaveCount(1)
        ->and($fresh->toArray())->not->toHaveKeys(['administrator_email_change', 'administrator_email_changes']);
});

test('a completed HTTP email update preserves the account and redirects to its form', function (): void {
    [$tenant, $administrator] = provisionTestTenant('admin-email-http-success', 'admin-email-http-success.test');
    $actor = CentralUser::create(['name' => 'Platform Admin', 'email' => 'http-success@example.test', 'password' => 'platform-password', 'role' => 'super_admin', 'is_active' => true]);
    $oldFingerprint = TenantSessionFingerprint::for($administrator);
    $data = integrationEmailAuthorization($actor, $tenant, $administrator, [
        'email' => 'new-admin@example.test', 'email_confirmation' => 'new-admin@example.test',
        'expected_email' => $administrator->email, 'expected_tenant_email' => $tenant->email,
        'current_password' => 'platform-password',
    ]);
    $this->actingAs($actor, 'central')
        ->put(route('admin.tenants.administrators.email.update', [$tenant, $administrator->id]), [
            ...$data, 'administrator_id' => $administrator->id, 'email' => ' NEW-ADMIN@example.test ',
            'email_confirmation' => 'new-admin@example.test', 'expected_email' => $administrator->email,
            'expected_tenant_email' => $tenant->email, 'current_password' => 'platform-password',
        ])->assertSessionHasNoErrors()->assertRedirect(route('admin.tenants.show', $tenant).'#administrator-email');
    expect($tenant->fresh()->email)->toBe($administrator->email)
        ->and(AdministratorEmailConfirmation::context($tenant->fresh())['email'])->toBe('new-admin@example.test');
    initializeTestTenant($tenant);
    expect(User::findOrFail($administrator->id)->email)->toBe($administrator->email);
    tenancy()->end();
    integrationConfirmProposedEmail($tenant);
    expect($tenant->fresh()->email)->toBe('new-admin@example.test')
        ->and(UpdateAdministratorEmail::pendingContext($tenant->fresh()))->toBeNull();
    initializeTestTenant($tenant->fresh());
    $fresh = User::findOrFail($administrator->id);
    expect(TenantSessionFingerprint::for($fresh))->not->toBe($oldFingerprint)
        ->and($fresh->password)->toBe($administrator->password);
    tenancy()->end();
});

test('a rejected email change reopens its form and never flashes the superadmin password', function (): void {
    [$tenant, $administrator] = provisionTestTenant('admin-email-visible-error', 'admin-email-visible-error.test');
    $actor = CentralUser::create(['name' => 'Platform Admin', 'email' => 'visible-error@example.test', 'password' => 'platform-password', 'role' => 'super_admin', 'is_active' => true]);
    $this->actingAs($actor, 'central')->put(route('admin.tenants.administrators.email.update', [$tenant, $administrator->id]), [
        'email' => 'retry@example.test', 'email_confirmation' => 'retry@example.test',
        'expected_email' => $administrator->email, 'expected_tenant_email' => $tenant->email,
        'current_password' => 'incorrect-secret',
    ])->assertSessionHasErrors('current_password', null, 'administratorEmail')
        ->assertSessionMissing('_old_input.current_password');
    $response = $this->withCookie(config('session.cookie'), session()->getId())
        ->get(route('admin.tenants.show', $tenant))->assertOk()
        ->assertSee('role="alert"', false)->assertSee('retry@example.test')->assertDontSee('incorrect-secret');
    $document = new DOMDocument;
    @$document->loadHTML($response->getContent());
    $xpath = new DOMXPath($document);
    expect($xpath->query('//section[@id="administrator-email"]//details[@open]')->length)->toBe(1);
});

test('administrator email updates use the web account without privileged lifecycle credentials', function (): void {
    [$tenant, $administrator] = provisionTestTenant('admin-email-web-lock', 'admin-email-web-lock.test');
    $actor = CentralUser::create(['name' => 'Platform Admin', 'email' => 'web-lock@example.test', 'password' => 'platform-password', 'role' => 'super_admin', 'is_active' => true]);
    $lockConfiguration = config('database.connections.tenant_lifecycle_lock');
    try {
        config()->set('database.connections.tenant_lifecycle_lock.host', null);
        config()->set('database.connections.tenant_lifecycle_lock.username', null);
        config()->set('database.connections.tenant_lifecycle_lock.password', null);
        $data = integrationEmailAuthorization($actor, $tenant, $administrator, [
            'email' => 'web-lock-updated@example.test', 'expected_email' => $administrator->email,
            'expected_tenant_email' => $tenant->email, 'current_password' => 'platform-password',
        ]);
        app(UpdateAdministratorEmail::class)->update($tenant, $administrator->id, $actor, $data);
    } finally {
        config()->set('database.connections.tenant_lifecycle_lock', $lockConfiguration);
    }
    expect($tenant->fresh()->email)->toBe($tenant->email);
    integrationConfirmProposedEmail($tenant);
    expect($tenant->fresh()->email)->toBe('web-lock-updated@example.test');
});

test('requesting an email change code sends only to the acting superadmin without mutating accounts', function (): void {
    [$tenant, $administrator] = provisionTestTenant('admin-email-send-code', 'admin-email-send-code.test');
    $actor = CentralUser::create(['name' => 'Platform Admin', 'email' => 'acting-approver@example.test', 'password' => 'platform-password', 'role' => 'super_admin', 'is_active' => true]);
    Notification::fake();
    $this->actingAs($actor, 'central')->post(route('admin.tenants.administrators.email.code', [$tenant, $administrator->id]), [
        'email' => 'new-mailbox@example.test', 'email_confirmation' => 'new-mailbox@example.test',
        'expected_email' => $administrator->email, 'expected_tenant_email' => $tenant->email,
        'current_password' => 'platform-password',
    ])->assertSessionHasNoErrors()->assertSessionHas('administrator_email_challenge')
        ->assertSessionMissing('_old_input.current_password')->assertSessionMissing('_old_input.code');
    Notification::assertSentToTimes($actor, CentralAdministratorEmailCodeNotification::class, 1);
    Notification::assertCount(1);
    expect($tenant->fresh()->email)->toBe($tenant->email);
    initializeTestTenant($tenant);
    expect(User::findOrFail($administrator->id)->email)->toBe($administrator->email);
    tenancy()->end();
});
