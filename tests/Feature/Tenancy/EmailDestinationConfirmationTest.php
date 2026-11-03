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
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;

function destinationConfirmationFixture(): array
{
    Notification::fake();
    [$tenant, $user] = provisionTestTenant('destination-confirmation', 'destination-confirmation.test');
    $actor = CentralUser::create(['name' => 'Synthetic Approver', 'email' => 'destination-approver@example.test', 'password' => 'synthetic-password', 'role' => 'super_admin', 'is_active' => true]);
    $data = ['email' => 'new-destination@example.test', 'expected_email' => $user->email, 'expected_tenant_email' => $tenant->email, 'current_password' => 'synthetic-password'];

    return [$tenant, $user, $actor, $data];
}

function destinationRequest(Tenant $tenant, User $user, CentralUser $actor, array $data): array
{
    $codes = app(CentralAdministratorEmailChallenge::class);
    $id = $codes->issue($actor, $tenant, $user->id, $data);
    $mail = Notification::sent($actor, CentralAdministratorEmailCodeNotification::class)->last()->toMail($actor);
    preg_match('/six-digit code is: ([0-9]{6})/', implode(' ', $mail->introLines), $matches);
    app(UpdateAdministratorEmail::class)->update($tenant, $user->id, $actor, [...$data, 'challenge_id' => $id, 'code' => $matches[1]]);
    $url = null;
    Notification::assertSentOnDemand(AdministratorEmailConfirmationNotification::class, function ($notification, $channels, $recipient) use (&$url, $data): bool {
        if ($recipient->routes['mail'] === $data['email']) {
            $url = $notification->toMail($recipient)->actionUrl;

            return true;
        }

        return false;
    });
    preg_match('/#token=([a-f0-9]{64})\z/', $url, $tokens);

    return [$tenant->fresh()->getAttribute(AdministratorEmailConfirmation::ATTRIBUTE)['request_id'], $tokens[1], $url];
}

test('old login remains unchanged until an explicit destination confirmation POST', function (): void {
    [$tenant, $user, $actor, $data] = destinationConfirmationFixture();
    [$id, $token, $url] = destinationRequest($tenant, $user, $actor, $data);
    expect($tenant->fresh()->email)->toBe($data['expected_tenant_email']);
    initializeTestTenant($tenant);
    expect($user->fresh()->email)->toBe($data['expected_email'])->and($user->fresh()->email_verified_at)->toBeNull();
    tenancy()->end();
    $this->get(strtok($url, '#'))->assertOk()->assertHeader('Referrer-Policy', 'no-referrer')->assertDontSee($data['email']);
    expect($tenant->fresh()->email)->toBe($data['expected_tenant_email']);
    $this->post(route('email-change.confirm.submit', [$tenant, $id]), ['token' => $token])->assertOk()->assertViewHas('state', 'success');
    expect($tenant->fresh()->email)->toBe($data['email']);
    initializeTestTenant($tenant->fresh());
    expect($user->fresh()->email)->toBe($data['email'])->and($user->fresh()->email_verified_at)->not->toBeNull();
    tenancy()->end();
    expect(app(UpdateAdministratorEmail::class)->confirm($tenant, $id, $token))->toBe($data['email'])
        ->and($tenant->fresh()->getAttribute('administrator_email_changes'))->toHaveCount(1);
});

test('destination proof expiry changed actor and changed target refuse mutation', function (string $fault): void {
    [$tenant, $user, $actor, $data] = destinationConfirmationFixture();
    [$id, $token] = destinationRequest($tenant, $user, $actor, $data);
    if ($fault === 'expiry') {
        $this->travel(31)->minutes();
    } elseif ($fault === 'actor') {
        $actor->forceFill(['is_active' => false])->save();
    } elseif ($fault === 'target') {
        initializeTestTenant($tenant);
        $user->fresh()->forceFill(['password' => 'changed-synthetic-password'])->save();
        tenancy()->end();
    } else {
        $token = str_repeat('0', 64);
    }
    expect(fn () => app(UpdateAdministratorEmail::class)->confirm($tenant, $id, $token))->toThrow(ValidationException::class);
    expect($tenant->fresh()->email)->toBe($data['expected_tenant_email']);
    initializeTestTenant($tenant);
    expect($user->fresh()->email)->toBe($data['expected_email']);
    tenancy()->end();
})->with(['expiry', 'actor', 'target', 'token']);

test('cancelling an unconfirmed request invalidates the destination link without changing login', function (): void {
    [$tenant, $user, $actor, $data] = destinationConfirmationFixture();
    [$id, $token] = destinationRequest($tenant, $user, $actor, $data);
    app(UpdateAdministratorEmail::class)->cancel($tenant, $user->id, $actor, 'central');
    expect(fn () => app(UpdateAdministratorEmail::class)->confirm($tenant, $id, $token))->toThrow(ValidationException::class);
    expect($tenant->fresh()->email)->toBe($data['expected_tenant_email'])
        ->and(AdministratorEmailConfirmation::context($tenant->fresh()))->toBeNull();
});

test('replacing a request invalidates the earlier link', function (): void {
    [$tenant, $user, $actor, $data] = destinationConfirmationFixture();
    [$oldId, $oldToken] = destinationRequest($tenant, $user, $actor, $data);
    $this->travel(61)->seconds();
    destinationRequest($tenant, $user, $actor, [...$data, 'email' => 'second-destination@example.test']);
    expect(fn () => app(UpdateAdministratorEmail::class)->confirm($tenant, $oldId, $oldToken))->toThrow(ValidationException::class);
    expect($tenant->fresh()->email)->toBe($data['expected_tenant_email']);
});

test('unavailable destination mail leaves the old login and verification state intact with no new link', function (): void {
    [$tenant, $user, $actor, $data] = destinationConfirmationFixture();
    $id = app(CentralAdministratorEmailChallenge::class)->issue($actor, $tenant, $user->id, $data);
    $mail = Notification::sent($actor, CentralAdministratorEmailCodeNotification::class)->last()->toMail($actor);
    preg_match('/six-digit code is: ([0-9]{6})/', implode(' ', $mail->introLines), $matches);
    config()->set('mail.default', 'log');
    expect(fn () => app(UpdateAdministratorEmail::class)->update($tenant, $user->id, $actor, [...$data, 'challenge_id' => $id, 'code' => $matches[1]]))->toThrow(ValidationException::class);
    expect(AdministratorEmailConfirmation::context($tenant->fresh()))->toBeNull()
        ->and($tenant->fresh()->email)->toBe($data['expected_tenant_email']);
    initializeTestTenant($tenant);
    expect($user->fresh()->email)->toBe($data['expected_email'])->and($user->fresh()->email_verified_at)->toBeNull();
    tenancy()->end();
    Notification::assertSentOnDemandTimes(AdministratorEmailConfirmationNotification::class, 0);
});

test('a freshly authorized central approver can recover an expired interrupted self-service confirmation', function (): void {
    [$tenant, $user, $actor, $data] = destinationConfirmationFixture();
    initializeTestTenant($tenant);
    $codes = app(TenantPasswordChallenge::class);
    $challenge = $codes->issue($user, 'email_change', $user, ['new_email' => $data['email']]);
    $mail = Notification::sent($user, TenantPasswordCodeNotification::class)->last()->toMail($user);
    preg_match('/six-digit code is: ([0-9]{6})/', implode(' ', $mail->introLines), $matches);
    app(UpdateAdministratorEmail::class)->requestSelf($tenant, $user, [...$data, 'name' => $user->name, 'challenge_id' => $challenge, 'code' => $matches[1]], $codes);
    tenancy()->end();
    $url = null;
    Notification::assertSentOnDemand(AdministratorEmailConfirmationNotification::class, function ($notification, $channels, $recipient) use (&$url): bool {
        $url = $notification->toMail($recipient)->actionUrl;

        return true;
    });
    preg_match('/#token=([a-f0-9]{64})\z/', $url, $tokens);
    $pending = $tenant->fresh()->getAttribute(AdministratorEmailConfirmation::ATTRIBUTE);
    $interrupted = new class(app(MySqlTenantProvisioningLock::class), app(ScopedIssuedTenantConnection::class), app(AssessTenantRuntimeReadiness::class), app(CentralAdministratorEmailChallenge::class)) extends UpdateAdministratorEmail
    {
        protected function finalize(Tenant $tenant, array $intent, int $actorId): void
        {
            throw new RuntimeException('Synthetic self-service central commit interruption.');
        }
    };
    expect(fn () => $interrupted->confirm($tenant, $pending['request_id'], $tokens[1]))->toThrow(RuntimeException::class);
    $operation = $tenant->fresh()->getAttribute('administrator_email_change')['operation_id'];
    $this->travel(31)->minutes();
    expect(fn () => app(UpdateAdministratorEmail::class)->confirm($tenant, $pending['request_id'], $tokens[1]))->toThrow(ValidationException::class);
    Notification::fake();
    [$newId, $newToken] = destinationRequest($tenant, $user, $actor, $data);
    expect($newId)->toBe($pending['request_id']);
    app(UpdateAdministratorEmail::class)->confirm($tenant, $newId, $newToken);
    $history = $tenant->fresh()->getAttribute('administrator_email_changes');
    expect($tenant->fresh()->email)->toBe($data['email'])->and($history)->toHaveCount(1)
        ->and($history[0]['operation_id'])->toBe($operation)
        ->and($history[0]['started_actor_type'])->toBe('self')
        ->and($history[0]['completed_actor_type'])->toBe('central');
});
