<?php

use App\Actions\Tenancy\UpdateAdministratorEmail;
use App\Models\CentralUser;
use App\Models\Tenant;
use App\Notifications\CentralAdministratorEmailCodeNotification;
use App\Support\Auth\CentralAdministratorEmailChallenge;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;

function centralEmailCodeFixture(): array
{
    Notification::fake();
    $actor = CentralUser::create(['name' => 'Synthetic Central Approver', 'email' => 'central-approver@example.test', 'password' => 'synthetic-password', 'role' => 'super_admin', 'is_active' => true]);
    $tenant = Tenant::create(['id' => 'central-code-binding', 'shop_name' => 'Synthetic Shop', 'owner_name' => 'Synthetic Owner', 'email' => 'old@example.test', 'status' => 'inactive', 'requested_status' => 'inactive']);
    $data = ['current_password' => 'synthetic-password', 'email' => 'new@example.test', 'expected_email' => 'old@example.test', 'expected_tenant_email' => 'old@example.test'];
    $codes = app(CentralAdministratorEmailChallenge::class);
    $id = $codes->issue($actor, $tenant, 1, $data);
    $notification = Notification::sent($actor, CentralAdministratorEmailCodeNotification::class)->last();
    preg_match('/six-digit code is: ([0-9]{6})/', implode(' ', $notification->toMail($actor)->introLines), $matches);

    return [$actor, $tenant, [...$data, 'challenge_id' => $id, 'code' => $matches[1]], $codes];
}

test('central code is delivered to persisted actor and consumed exactly once', function (): void {
    [$actor, $tenant, $data, $codes] = centralEmailCodeFixture();
    Notification::assertSentToTimes($actor, CentralAdministratorEmailCodeNotification::class, 1);
    $cached = app('password-code.cache')->get('central-administrator-email-code:'.$actor->id.':challenge:'.$data['challenge_id']);
    expect($cached)->not->toHaveKey('code')->and($cached['digest'])->not->toBe($data['code']);
    $codes->consume($actor, $tenant, 1, $data);
    expect(fn () => $codes->consume($actor, $tenant, 1, $data))->toThrow(ValidationException::class);
});

test('central code rejects changed payload actor fingerprint and expiry', function (string $change): void {
    [$actor, $tenant, $data, $codes] = centralEmailCodeFixture();
    if ($change === 'email') {
        $data['email'] = 'different@example.test';
    } elseif ($change === 'expiry') {
        $this->travel(10)->minutes();
    } elseif ($change === 'actor') {
        $actor->email = 'changed-actor@example.test';
        $actor->save();
    } else {
        $data['expected_email'] = 'changed-old@example.test';
    }
    expect(fn () => $codes->consume($actor, $tenant, 1, $data))->toThrow(ValidationException::class);
    expect(UpdateAdministratorEmail::pendingContext($tenant->fresh()))->toBeNull();
})->with(['email', 'expiry', 'actor', 'old-email']);

test('five incorrect central codes exhaust the challenge and resend is limited', function (): void {
    [$actor, $tenant, $data, $codes] = centralEmailCodeFixture();
    expect(fn () => $codes->issue($actor, $tenant, 1, $data))->toThrow(ValidationException::class);
    $wrong = [...$data, 'code' => $data['code'] === '000000' ? '000001' : '000000'];
    for ($i = 0; $i < 5; $i++) {
        expect(fn () => $codes->consume($actor, $tenant, 1, $wrong))->toThrow(ValidationException::class);
    }
    expect(fn () => $codes->consume($actor, $tenant, 1, $data))->toThrow(ValidationException::class);
});

test('an exhausted central challenge remains unusable when cache invalidation fails', function (): void {
    [$actor, $tenant, $data, $codes] = centralEmailCodeFixture();
    $cache = app('password-code.cache');
    $failingInvalidation = new class($cache)
    {
        public function __construct(private readonly mixed $delegate) {}

        public function forget(string $key): bool
        {
            return false;
        }

        public function __call(string $name, array $arguments): mixed
        {
            return $this->delegate->{$name}(...$arguments);
        }
    };
    app()->instance('password-code.cache', $failingInvalidation);
    try {
        $wrong = [...$data, 'code' => $data['code'] === '000000' ? '000001' : '000000'];
        for ($i = 0; $i < 5; $i++) {
            expect(fn () => $codes->consume($actor, $tenant, 1, $wrong))->toThrow(ValidationException::class);
        }
        $key = 'central-administrator-email-code:'.$actor->id.':challenge:'.$data['challenge_id'];
        expect($cache->get($key)['attempts'])->toBe(5);
        expect(fn () => $codes->consume($actor, $tenant, 1, $data))->toThrow(ValidationException::class);
    } finally {
        app()->instance('password-code.cache', $cache);
    }
});

test('log transport cannot expose a central code', function (): void {
    [$actor, $tenant, $data, $codes] = centralEmailCodeFixture();
    config()->set('mail.default', 'log');
    Notification::fake();
    expect(fn () => $codes->issue($actor, $tenant, 1, $data))->toThrow(ValidationException::class);
    Notification::assertNothingSent();
});

test('another central actor and a different tenant or target cannot use an issued code', function (): void {
    [$actor, $tenant, $data, $codes] = centralEmailCodeFixture();
    $other = CentralUser::create(['name' => 'Synthetic Other Approver', 'email' => 'other-approver@example.test', 'password' => 'synthetic-password', 'role' => 'super_admin', 'is_active' => true]);
    expect(fn () => $codes->consume($other, $tenant, 1, $data))->toThrow(ValidationException::class);
    expect(fn () => $codes->consume($actor, $tenant, 2, $data))->toThrow(ValidationException::class);
    $differentTenant = new Tenant(['id' => 'different-central-code-tenant']);
    expect(fn () => $codes->consume($actor, $differentTenant, 1, $data))->toThrow(ValidationException::class);
    $codes->consume($actor, $tenant, 1, $data);
});

test('central issuance uses persisted recipient and a mail failure leaves no usable challenge', function (): void {
    [$actor, $tenant, $data, $codes] = centralEmailCodeFixture();
    $this->travel(61)->seconds();
    $actor->email = 'unpersisted-recipient@example.test';
    $id = $codes->issue($actor, $tenant, 1, $data);
    Notification::assertSentTo($actor, CentralAdministratorEmailCodeNotification::class, function ($notification, $channels, $recipient): bool {
        return $recipient->email === 'central-approver@example.test';
    });
    $this->travel(61)->seconds();
    Notification::shouldReceive('send')->once()->andThrow(new RuntimeException('Synthetic private provider diagnostics must not escape.'));
    expect(fn () => $codes->issue($actor, $tenant, 1, $data))->toThrow(ValidationException::class);
    expect(app('password-code.cache')->get('central-administrator-email-code:'.$actor->id.':active'))->toBeNull();
});

test('central issuance permits at most ten emails in a rolling hour', function (): void {
    [$actor, $tenant, $data, $codes] = centralEmailCodeFixture();
    for ($i = 1; $i < 10; $i++) {
        $this->travel(61)->seconds();
        $codes->issue($actor, $tenant, 1, $data);
    }
    $this->travel(61)->seconds();
    expect(fn () => $codes->issue($actor, $tenant, 1, $data))->toThrow(ValidationException::class);
    Notification::assertSentToTimes($actor, CentralAdministratorEmailCodeNotification::class, 10);
});
