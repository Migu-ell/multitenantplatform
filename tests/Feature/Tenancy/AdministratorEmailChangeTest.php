<?php

use App\Actions\Tenancy\AssessTenantRuntimeReadiness;
use App\Actions\Tenancy\UpdateAdministratorEmail;
use App\Models\CentralUser;
use App\Models\Tenant;
use App\Models\User;
use App\Notifications\AdministratorEmailConfirmationNotification;
use App\Notifications\CentralAdministratorEmailCodeNotification;
use App\Notifications\TenantPasswordCodeNotification;
use App\Support\Auth\AdministratorEmailConfirmation;
use App\Support\Auth\CentralAdministratorEmailChallenge;
use App\Support\Auth\TenantPasswordChallenge;
use App\Tenancy\MySqlTenantProvisioningLock;
use App\Tenancy\ScopedIssuedTenantConnection;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;

function emailChangeUpdate(UpdateAdministratorEmail $action, Tenant $tenant, int $id, CentralUser $actor, array $data): void
{
    Notification::fake();
    app('password-code.cache')->forget('central-administrator-email-code:'.$actor->id.':resend');
    $challenge = app(CentralAdministratorEmailChallenge::class)->issue($actor, $tenant, $id, $data);
    $notification = Notification::sent($actor, CentralAdministratorEmailCodeNotification::class)->last();
    preg_match('/six-digit code is: ([0-9]{6})/', implode(' ', $notification->toMail($actor)->introLines), $matches);
    $action->update($tenant, $id, $actor, [...$data, 'challenge_id' => $challenge, 'code' => $matches[1]]);
    $confirmationUrl = null;
    Notification::assertSentOnDemand(AdministratorEmailConfirmationNotification::class, function ($notification, $channels, $recipient) use (&$confirmationUrl): bool {
        $confirmationUrl = $notification->toMail($recipient)->actionUrl;

        return true;
    });
    preg_match('/#token=([a-f0-9]{64})\z/', $confirmationUrl, $tokens);
    $pending = $tenant->fresh()->getAttribute(AdministratorEmailConfirmation::ATTRIBUTE);
    $action->confirm($tenant, $pending['request_id'], $tokens[1]);
}

function emailChangeActor(): CentralUser
{
    return CentralUser::create(['name' => 'Synthetic Platform Admin', 'email' => 'platform-email-change@example.test', 'password' => 'platform-password', 'role' => 'super_admin', 'is_active' => true]);
}

function emailChangeData(Tenant $tenant, User $administrator): array
{
    return ['email' => 'replacement@example.test', 'expected_email' => $administrator->email,
        'expected_tenant_email' => $tenant->email, 'current_password' => 'platform-password'];
}

test('direct action calls without central email verification create no durable intent or tenant writes', function (): void {
    [$tenant, $administrator] = provisionTestTenant('email-change-no-code', 'email-change-no-code.test');
    $actor = emailChangeActor();
    $data = emailChangeData($tenant, $administrator);
    expect(fn () => app(UpdateAdministratorEmail::class)->update($tenant, $administrator->id, $actor, $data))->toThrow(ValidationException::class);
    expect(UpdateAdministratorEmail::pendingContext($tenant->fresh()))->toBeNull()
        ->and($tenant->fresh()->email)->toBe($data['expected_tenant_email']);
    initializeTestTenant($tenant);
    expect($administrator->fresh()->email)->toBe($data['expected_email']);
    tenancy()->end();
});

test('platform email changes preserve the existing tenant administrator and sync central contact', function (): void {
    [$tenant, $administrator] = provisionTestTenant('email-change-preserve', 'email-change-preserve.test');
    $actor = emailChangeActor();
    $original = $administrator->getAttributes();
    $data = emailChangeData($tenant, $administrator);
    emailChangeUpdate(app(UpdateAdministratorEmail::class), $tenant, $administrator->id, $actor, $data);
    expect($tenant->fresh()->email)->toBe($data['email'])
        ->and(UpdateAdministratorEmail::pendingContext($tenant->fresh()))->toBeNull();
    initializeTestTenant($tenant->fresh());
    $fresh = User::findOrFail($administrator->id);
    expect(User::count())->toBe(1)->and($fresh->email)->toBe($data['email'])
        ->and($fresh->password)->toBe($original['password'])->and($fresh->role)->toBe('shop_admin')
        ->and($fresh->name)->toBe($original['name'])->and($fresh->email_verified_at)->not->toBeNull()
        ->and($fresh->remember_token)->not->toBe($original['remember_token'] ?? null);
    tenancy()->end();
    $history = $tenant->fresh()->getAttribute('administrator_email_changes');
    expect($history)->toHaveCount(1)->and($history[0]['administrator_id'])->toBe($administrator->id)
        ->and($history[0])->not->toHaveKey('receipt');
});

test('a retry after tenant commit recovers the pending central update using the original form', function (bool $rotateRememberToken): void {
    [$tenant, $administrator] = provisionTestTenant('email-change-interrupted', 'email-change-interrupted.test');
    $actor = emailChangeActor();
    $data = emailChangeData($tenant, $administrator);
    $interrupted = new class(app(MySqlTenantProvisioningLock::class), app(ScopedIssuedTenantConnection::class), app(AssessTenantRuntimeReadiness::class), app(CentralAdministratorEmailChallenge::class)) extends UpdateAdministratorEmail
    {
        protected function finalize(Tenant $tenant, array $intent, int $actorId): void
        {
            throw new RuntimeException('Synthetic central finalization interruption.');
        }
    };
    expect(fn () => emailChangeUpdate($interrupted, $tenant, $administrator->id, $actor, $data))->toThrow(RuntimeException::class);
    $pending = UpdateAdministratorEmail::pendingContext($tenant->fresh());
    expect($tenant->fresh()->email)->toBe($data['expected_tenant_email'])
        ->and($pending)->toHaveKeys(['administrator_id', 'email', 'expected_email', 'expected_tenant_email'])
        ->and($pending)->not->toHaveKey('receipt');
    expect(fn () => UpdateAdministratorEmail::assertNoPendingChange($tenant->id, $administrator->id))->toThrow(ValidationException::class);
    if ($rotateRememberToken) {
        initializeTestTenant($tenant->fresh());
        User::findOrFail($administrator->id)->forceFill(['remember_token' => 'synthetic-logout-rotated-token'])->save();
        tenancy()->end();
    }
    emailChangeUpdate(app(UpdateAdministratorEmail::class), $tenant, $administrator->id, $actor, $data);
    expect($tenant->fresh()->email)->toBe($data['email'])
        ->and(UpdateAdministratorEmail::pendingContext($tenant->fresh()))->toBeNull()
        ->and($tenant->fresh()->getAttribute('administrator_email_changes'))->toHaveCount(1);
    initializeTestTenant($tenant->fresh());
    expect(User::findOrFail($administrator->id)->email)->toBe($data['email']);
    tenancy()->end();
})->with(['unchanged token' => false, 'logout rotated token' => true]);

test('platform changes reject stale and wrong administrator targets without storing an intent', function (string $invalid): void {
    [$tenant, $administrator] = provisionTestTenant('email-change-'.$invalid, 'email-change-'.$invalid.'.test');
    $data = emailChangeData($tenant, $administrator);
    $target = $administrator->id;
    if ($invalid === 'login-stale') {
        $data['expected_email'] = 'stale@example.test';
    } elseif ($invalid === 'contact-stale') {
        $data['expected_tenant_email'] = 'stale@example.test';
    } elseif ($invalid === 'missing') {
        $target = 999999;
    } else {
        initializeTestTenant($tenant);
        $staff = User::create(['name' => 'Synthetic Staff', 'email' => 'staff@example.test', 'password' => 'password', 'role' => 'cashier', 'is_active' => true]);
        $target = $staff->id;
        $data['expected_email'] = $staff->email;
        tenancy()->end();
    }
    expect(fn () => emailChangeUpdate(app(UpdateAdministratorEmail::class), $tenant, $target, emailChangeActor(), $data))->toThrow(ValidationException::class);
    expect($tenant->fresh()->email)->toBe($tenant->email)
        ->and(UpdateAdministratorEmail::pendingContext($tenant->fresh()))->toBeNull();
})->with(['login-stale', 'contact-stale', 'missing', 'staff']);

test('platform changes reject duplicate tenant and central emails', function (string $scope): void {
    [$tenant, $administrator] = provisionTestTenant('email-change-duplicate-'.$scope, 'email-change-duplicate-'.$scope.'.test');
    $data = emailChangeData($tenant, $administrator);
    if ($scope === 'tenant') {
        initializeTestTenant($tenant);
        User::create(['name' => 'Synthetic Staff', 'email' => $data['email'], 'password' => 'password', 'role' => 'cashier', 'is_active' => true]);
        tenancy()->end();
    } else {
        Tenant::create(['id' => 'email-change-duplicate-contact', 'shop_name' => 'Synthetic Other Shop', 'owner_name' => 'Synthetic Owner', 'email' => $data['email'], 'status' => 'inactive', 'requested_status' => 'inactive']);
    }
    expect(fn () => emailChangeUpdate(app(UpdateAdministratorEmail::class), $tenant, $administrator->id, emailChangeActor(), $data))->toThrow(ValidationException::class);
    expect(UpdateAdministratorEmail::pendingContext($tenant->fresh()))->toBeNull();
})->with(['tenant', 'central']);

test('platform changes allow ready inactive tenants and require a fresh actor password', function (): void {
    [$tenant, $administrator] = provisionTestTenant('email-change-inactive', 'email-change-inactive.test');
    $tenant->forceFill(['status' => 'inactive', 'requested_status' => 'inactive'])->save();
    $actor = emailChangeActor();
    $data = emailChangeData($tenant, $administrator);
    $actor->password = Hash::make('rotated-platform-password');
    $actor->save();
    expect(fn () => emailChangeUpdate(app(UpdateAdministratorEmail::class), $tenant, $administrator->id, $actor, $data))->toThrow(ValidationException::class);
    expect(UpdateAdministratorEmail::pendingContext($tenant->fresh()))->toBeNull();
    $data['current_password'] = 'rotated-platform-password';
    emailChangeUpdate(app(UpdateAdministratorEmail::class), $tenant, $administrator->id, $actor, $data);
    expect($tenant->fresh()->status)->toBe('inactive')->and($tenant->fresh()->email)->toBe($data['email']);
});

test('platform changes cannot mutate a tenant undergoing setup', function (): void {
    [$tenant, $administrator] = provisionTestTenant('email-change-setup', 'email-change-setup.test');
    $data = emailChangeData($tenant, $administrator);
    $tenant->forceFill(['status' => 'provisioning'])->save();
    expect(fn () => emailChangeUpdate(app(UpdateAdministratorEmail::class), $tenant, $administrator->id, emailChangeActor(), $data))->toThrow(ValidationException::class);
    expect(UpdateAdministratorEmail::pendingContext($tenant->fresh()))->toBeNull();
});

test('the email endpoint requires an active superadmin and confirmed email with current password', function (): void {
    [$tenant, $administrator] = provisionTestTenant('email-change-http', 'email-change-http.test');
    $url = route('admin.tenants.administrators.email.update', [$tenant, $administrator->id]);
    $data = [...emailChangeData($tenant, $administrator), 'email_confirmation' => 'replacement@example.test'];
    $this->put($url, $data)->assertRedirect(route('admin.login'));
    $actor = emailChangeActor();
    $actor->forceFill(['role' => 'cashier'])->save();
    $this->actingAs($actor, 'central')->put($url, $data)->assertForbidden();
    $actor->forceFill(['role' => 'super_admin'])->save();
    $this->actingAs($actor, 'central')->put($url, [...$data, 'current_password' => 'incorrect'])
        ->assertRedirect(route('admin.tenants.show', $tenant).'#administrator-email')
        ->assertSessionHasErrors('current_password', null, 'administratorEmail')
        ->assertSessionHas('administrator_id', $administrator->id);
    $this->put($url, [...$data, 'email_confirmation' => 'different@example.test'])
        ->assertSessionHasErrors('email', null, 'administratorEmail');
    expect($tenant->fresh()->email)->toBe($data['expected_tenant_email'])
        ->and(UpdateAdministratorEmail::pendingContext($tenant->fresh()))->toBeNull();
});

test('an administrator from another shop cannot be selected using its email', function (): void {
    [$tenant, $administrator] = provisionTestTenant('email-change-boundary-a', 'email-change-boundary-a.test');
    [$other, $otherAdministrator] = provisionTestTenant('email-change-boundary-b', 'email-change-boundary-b.test');
    $data = emailChangeData($tenant, $administrator);
    $data['expected_email'] = $otherAdministrator->email;
    expect(fn () => emailChangeUpdate(app(UpdateAdministratorEmail::class), $tenant, $otherAdministrator->id, emailChangeActor(), $data))->toThrow(ValidationException::class);
    expect($tenant->fresh()->email)->toBe($tenant->email)->and($other->fresh()->email)->toBe($other->email);
});

test('email changes invalidate an existing session and move login and recovery to the new address', function (): void {
    [$tenant, $administrator] = provisionTestTenant('email-change-auth', 'email-change-auth.test');
    $base = 'http://email-change-auth.test';
    $this->post($base.'/login', ['email' => $administrator->email, 'password' => 'password'])->assertRedirect();
    $data = emailChangeData($tenant, $administrator);
    emailChangeUpdate(app(UpdateAdministratorEmail::class), $tenant, $administrator->id, emailChangeActor(), $data);
    $this->get($base.'/dashboard')->assertRedirect($base.'/login');
    $this->post($base.'/login', ['email' => $administrator->email, 'password' => 'password'])->assertSessionHasErrors('email');
    $this->post($base.'/login', ['email' => $data['email'], 'password' => 'password'])->assertRedirect($base.'/dashboard');
    $this->post($base.'/logout')->assertRedirect();
    Notification::fake();
    $this->post($base.'/forgot-password', ['email' => $administrator->email])->assertRedirect($base.'/reset-password');
    Notification::assertNothingSent();
    $this->post($base.'/forgot-password', ['email' => $data['email']])->assertRedirect($base.'/reset-password');
    initializeTestTenant($tenant->fresh());
    Notification::assertSentTo(User::findOrFail($administrator->id), TenantPasswordCodeNotification::class);
    tenancy()->end();
});

test('a valid outstanding challenge cannot mutate an account while its platform email change is pending', function (): void {
    [$tenant, $administrator] = provisionTestTenant('email-change-pending-code', 'email-change-pending-code.test');
    Notification::fake();
    initializeTestTenant($tenant);
    $codes = app(TenantPasswordChallenge::class);
    $challenge = $codes->issue($administrator, 'forgot');
    $notification = Notification::sent($administrator, TenantPasswordCodeNotification::class)->last();
    $lines = implode(' ', $notification->toMail($administrator)->introLines);
    preg_match('/six-digit code is: ([0-9]{6})/', $lines, $matches);
    $tenant->setAttribute('administrator_email_change', ['administrator_id' => $administrator->id]);
    $tenant->save();
    $mutated = false;
    expect(function () use ($codes, $challenge, $matches, $administrator, &$mutated): void {
        $codes->complete($challenge, $matches[1], $administrator, 'forgot', null,
            function (User $target) use (&$mutated): void {
                $mutated = true;
                $target->forceFill(['name' => 'Must not be written'])->save();
            });
    })->toThrow(ValidationException::class);
    expect($mutated)->toBeFalse()->and($administrator->fresh()->name)->toBe($administrator->name);
    tenancy()->end();
});
