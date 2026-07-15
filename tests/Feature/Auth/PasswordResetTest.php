<?php

use App\Models\CentralUser;
use App\Models\User;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Auth\Passwords\PasswordBroker;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;

uses(DatabaseMigrations::class);

test('reset password link screen can be rendered', function () {
    provisionTestTenant('reset_screen', 'reset-screen.test');

    $response = $this->get('http://reset-screen.test/forgot-password');

    $response->assertStatus(200);
});

test('reset password link can be requested', function () {
    Notification::fake();

    [, $user] = provisionTestTenant('reset_link', 'reset-link.test');

    $this->post('http://reset-link.test/forgot-password', ['email' => $user->email]);

    Notification::assertSentTo($user, ResetPassword::class);
});

test('reset password screen can be rendered', function () {
    Notification::fake();

    [, $user] = provisionTestTenant('reset_form', 'reset-form.test');

    $this->post('http://reset-form.test/forgot-password', ['email' => $user->email]);

    Notification::assertSentTo($user, ResetPassword::class, function ($notification) {
        $response = $this->get('http://reset-form.test/reset-password/'.$notification->token);

        $response->assertStatus(200);

        return true;
    });
});

test('password can be reset with valid token', function () {
    Notification::fake();

    [$tenant, $user] = provisionTestTenant('reset_password', 'reset-password.test');

    $this->post('http://reset-password.test/forgot-password', ['email' => $user->email]);

    Notification::assertSentTo($user, ResetPassword::class, function ($notification) use ($tenant, $user) {
        $response = $this->post('http://reset-password.test/reset-password', [
            'token' => $notification->token,
            'email' => $user->email,
            'password' => 'new-password',
            'password_confirmation' => 'new-password',
        ]);

        $response
            ->assertSessionHasNoErrors()
            ->assertRedirect('http://reset-password.test/login');

        initializeTestTenant($tenant);
        expect(Hash::check('new-password', $user->fresh()->password))->toBeTrue();
        tenancy()->end();

        return true;
    });
});

test('tenant password reset tokens never touch the central database', function () {
    Notification::fake();

    [$tenant, $user] = provisionTestTenant('reset_isolation', 'reset-isolation.test');

    DB::connection('central')->table('password_reset_tokens')->delete();

    $this->post('http://reset-isolation.test/forgot-password', ['email' => $user->email])
        ->assertSessionHasNoErrors();

    $notification = Notification::sent($user, ResetPassword::class)->first();

    expect($notification)->not->toBeNull();

    initializeTestTenant($tenant);
    expect(DB::connection('tenant')->table('password_reset_tokens')->where('email', $user->email)->count())->toBe(1);
    tenancy()->end();

    expect(DB::connection('central')->table('password_reset_tokens')->count())->toBe(0);

    $this->post('http://reset-isolation.test/reset-password', [
        'token' => $notification->token,
        'email' => $user->email,
        'password' => 'isolated-password',
        'password_confirmation' => 'isolated-password',
    ])->assertSessionHasNoErrors();

    initializeTestTenant($tenant);
    expect(Hash::check('isolated-password', $user->fresh()->password))->toBeTrue()
        ->and(DB::connection('tenant')->table('password_reset_tokens')->count())->toBe(0);
    tenancy()->end();

    expect(DB::connection('central')->table('password_reset_tokens')->count())->toBe(0);
});

test('identical emails in different tenants cannot overwrite or cross-use reset tokens', function () {
    $email = 'shared-admin@example.test';
    [$firstTenant] = provisionTestTenant('reset_first', 'reset-first.test');
    [$secondTenant] = provisionTestTenant('reset_second', 'reset-second.test');

    initializeTestTenant($firstTenant);
    $firstUser = User::query()->create([
        'name' => 'Shared First Admin',
        'email' => $email,
        'password' => Hash::make('password'),
        'role' => 'shop_admin',
        'is_active' => true,
    ]);
    tenancy()->end();

    initializeTestTenant($secondTenant);
    $secondUser = User::query()->create([
        'name' => 'Shared Second Admin',
        'email' => $email,
        'password' => Hash::make('password'),
        'role' => 'shop_admin',
        'is_active' => true,
    ]);
    tenancy()->end();

    Notification::fake();
    $this->post('http://reset-first.test/forgot-password', ['email' => $email])
        ->assertSessionHasNoErrors();
    $firstToken = Notification::sent($firstUser, ResetPassword::class)->first()?->token;

    Notification::fake();
    $this->post('http://reset-second.test/forgot-password', ['email' => $email])
        ->assertSessionHasNoErrors();
    $secondToken = Notification::sent($secondUser, ResetPassword::class)->first()?->token;

    expect($firstToken)->toBeString()
        ->and($secondToken)->toBeString()
        ->and($secondToken)->not->toBe($firstToken);

    initializeTestTenant($firstTenant);
    $firstHash = DB::connection('tenant')->table('password_reset_tokens')->where('email', $email)->value('token');
    tenancy()->end();

    initializeTestTenant($secondTenant);
    $secondHash = DB::connection('tenant')->table('password_reset_tokens')->where('email', $email)->value('token');
    tenancy()->end();

    expect($firstHash)->toBeString()
        ->and($secondHash)->toBeString()
        ->and(Hash::check($firstToken, $firstHash))->toBeTrue()
        ->and(Hash::check($secondToken, $secondHash))->toBeTrue()
        ->and(Hash::check($firstToken, $secondHash))->toBeFalse()
        ->and(Hash::check($secondToken, $firstHash))->toBeFalse()
        ->and(DB::connection('central')->table('password_reset_tokens')->where('email', $email)->count())->toBe(0);

    $this->post('http://reset-second.test/reset-password', [
        'token' => $firstToken,
        'email' => $email,
        'password' => 'must-not-cross',
        'password_confirmation' => 'must-not-cross',
    ])->assertSessionHasErrors('email');

    initializeTestTenant($secondTenant);
    expect(Hash::check('must-not-cross', $secondUser->fresh()->password))->toBeFalse();
    tenancy()->end();

    $this->post('http://reset-second.test/reset-password', [
        'token' => $secondToken,
        'email' => $email,
        'password' => 'second-password',
        'password_confirmation' => 'second-password',
    ])->assertSessionHasNoErrors();

    $this->post('http://reset-first.test/reset-password', [
        'token' => $firstToken,
        'email' => $email,
        'password' => 'first-password',
        'password_confirmation' => 'first-password',
    ])->assertSessionHasNoErrors();

    initializeTestTenant($firstTenant);
    expect(Hash::check('first-password', $firstUser->fresh()->password))->toBeTrue();
    tenancy()->end();

    initializeTestTenant($secondTenant);
    expect(Hash::check('second-password', $secondUser->fresh()->password))->toBeTrue();
    tenancy()->end();
});

test('central super admin password resets use only the central broker', function () {
    $email = 'central-reset@example.test';
    $centralUser = CentralUser::query()->create([
        'name' => 'Central Reset Admin',
        'email' => $email,
        'password' => Hash::make('old-password'),
        'role' => 'super_admin',
        'is_active' => true,
    ]);
    [$tenant] = provisionTestTenant('central_reset_guard', 'central-reset-guard.test', ['email' => $email]);

    $token = Password::broker('central_users')->createToken($centralUser);

    expect(DB::connection('central')->table('password_reset_tokens')->where('email', $email)->count())->toBe(1);

    initializeTestTenant($tenant);
    expect(DB::connection('tenant')->table('password_reset_tokens')->where('email', $email)->count())->toBe(0);
    tenancy()->end();

    $status = Password::broker('central_users')->reset([
        'email' => $email,
        'password' => 'new-central-password',
        'password_confirmation' => 'new-central-password',
        'token' => $token,
    ], function (CentralUser $user, string $password): void {
        $user->forceFill(['password' => Hash::make($password)])->save();
    });

    expect($status)->toBe(PasswordBroker::PASSWORD_RESET)
        ->and(Hash::check('new-central-password', $centralUser->fresh()->password))->toBeTrue()
        ->and(DB::connection('central')->table('password_reset_tokens')->where('email', $email)->count())->toBe(0);

    initializeTestTenant($tenant);
    expect(DB::connection('tenant')->table('password_reset_tokens')->where('email', $email)->count())->toBe(0);
    tenancy()->end();
});
