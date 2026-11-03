<?php

use App\Models\User;
use Illuminate\Support\Facades\Notification;

function accountNavigationFixture(string $suffix, string $role): array
{
    $domain = 'account-nav-'.str_replace('_', '-', $suffix).'.test';
    [$tenant, $admin] = provisionTestTenant('account_nav_'.$suffix, $domain);

    if ($role === 'shop_admin') {
        return [$tenant, $admin, 'http://'.$domain, $admin->email, 'password'];
    }

    initializeTestTenant($tenant);
    $staff = User::query()->create([
        'name' => 'Synthetic Staff',
        'username' => 'staff_'.$suffix,
        'password' => 'Synthetic password 123!',
        'role' => $role,
        'is_active' => true,
    ]);
    tenancy()->end();

    return [$tenant, $staff, 'http://'.$domain, $staff->username, 'Synthetic password 123!'];
}

test('shop users have one settings account destination', function (string $role): void {
    [, , $base, $login, $password] = accountNavigationFixture($role, $role);
    $this->post($base.'/login', ['email' => $login, 'password' => $password])->assertRedirect();

    $this->get($base.'/dashboard')->assertOk()
        ->assertSee('href="'.$base.'/settings"', false)
        ->assertDontSee('href="'.$base.'/profile"', false)
        ->assertDontSee('href="'.$base.'/password/change"', false)
        ->assertDontSee('href="'.$base.'/staff-password/change"', false);
    $settings = $this->get($base.'/settings')->assertOk()->assertViewHas('role', $role);
    $document = new DOMDocument;
    @$document->loadHTML($settings->getContent());
    $ids = [];
    foreach ((new DOMXPath($document))->query('//*[@id]') as $element) {
        $ids[] = $element->getAttribute('id');
    }
    expect(count($ids))->toBe(count(array_unique($ids)));
    $this->get($base.'/profile')->assertRedirect($base.'/settings');
    $this->get($base.($role === 'shop_admin' ? '/password/change' : '/staff-password/change'))
        ->assertRedirect($base.'/settings#account-password');
})->with(['shop_admin', 'cashier', 'technician']);

test('forced staff password page offers accessible length and confirmation feedback', function (): void {
    [$tenant, $staff, $base, $login, $password] = accountNavigationFixture('forced', 'cashier');
    initializeTestTenant($tenant);
    $staff->forceFill(['password_change_required' => true])->save();
    tenancy()->end();
    $this->post($base.'/login', ['email' => $login, 'password' => $password])->assertRedirect();

    $this->get($base.'/staff-password/change')->assertOk()
        ->assertSee('Choose your personal password')
        ->assertSee('At least 12 characters')
        ->assertSee('data-password-length-cross', false)
        ->assertSee('data-password-length-check', false)
        ->assertSee('aria-describedby="staff-password-confirmation-feedback"', false)
        ->assertSee('data-password-confirmation-error', false)
        ->assertSee('data-password-recovery-reset', false);
});

test('admin profile uses readable light panel headings', function (): void {
    [, , $base, $login, $password] = accountNavigationFixture('profile', 'shop_admin');
    $this->post($base.'/login', ['email' => $login, 'password' => $password])->assertRedirect();

    $this->get($base.'/settings')->assertOk()
        ->assertSee('Profile Information')
        ->assertSee('Update your name and email address.')
        ->assertDontSee('dark:text-gray-100', false)
        ->assertDontSee('dark:text-gray-400', false);
});

test('admin password code challenge retains otp and password feedback', function (): void {
    Notification::fake();
    [, , $base, $login, $password] = accountNavigationFixture('challenge', 'shop_admin');
    $this->post($base.'/login', ['email' => $login, 'password' => $password])->assertRedirect();
    $this->post($base.'/password/code', ['current_password' => $password])->assertRedirect($base.'/settings#account-password');

    $this->get($base.'/settings')->assertOk()
        ->assertSee('Six-digit email code')
        ->assertSee('autocomplete="one-time-code"', false)
        ->assertSee('name="challenge_id"', false)
        ->assertSee('At least 12 characters')
        ->assertSee('data-password-length-cross', false)
        ->assertSee('data-password-length-check', false)
        ->assertSee('aria-describedby="change-password-confirmation-feedback"', false)
        ->assertSee('data-password-confirmation-error', false);
});

test('staff settings access does not grant shop administration or profile writes', function (string $role): void {
    [, $staff, $base, $login, $password] = accountNavigationFixture('settings_'.$role, $role);
    $this->post($base.'/login', ['email' => $login, 'password' => $password])->assertRedirect();
    $this->get($base.'/settings')->assertOk()->assertViewMissing('presets')->assertViewMissing('challengeId');
    $this->put($base.'/settings/appearance', ['theme' => 'default'])->assertForbidden();
    $this->get($base.'/staff')->assertForbidden();
    $this->patch($base.'/profile', ['name' => 'Forged name', 'email' => 'forged@example.test'])->assertForbidden();
    $this->delete($base.'/profile')->assertForbidden();
    $this->post($base.'/password/code', ['current_password' => $password])->assertForbidden();
})->with(['cashier', 'technician']);

test('failed password code resend exposes the current password error in an open panel', function (): void {
    Notification::fake();
    [, , $base, $login, $password] = accountNavigationFixture('resend-error', 'shop_admin');
    $this->post($base.'/login', ['email' => $login, 'password' => $password])->assertRedirect();
    $this->post($base.'/password/code', ['current_password' => $password])->assertSessionHasNoErrors();
    $this->from($base.'/settings#account-password')->post($base.'/password/code', ['current_password' => 'incorrect current password'])
        ->assertSessionHasErrors('current_password');
    $response = $this->withCookie(config('session.cookie'), session()->getId())->get($base.'/settings')->assertOk();
    $document = new DOMDocument;
    @$document->loadHTML($response->getContent());
    $xpath = new DOMXPath($document);
    expect($xpath->query('//details[@id="password-resend" and @open]')->length)->toBe(1)
        ->and($xpath->query('//details[@id="password-resend"]//*[@data-input-error]')->length)->toBe(1);
});

test('email change challenge validation stays within account information', function (): void {
    Notification::fake();
    [, , $base, $login, $password] = accountNavigationFixture('email-error', 'shop_admin');
    $this->post($base.'/login', ['email' => $login, 'password' => $password])->assertRedirect();
    $this->post($base.'/password/code', ['current_password' => $password])->assertSessionHasNoErrors();
    $this->from($base.'/settings')->patch($base.'/profile', [
        'name' => 'Synthetic administrator', 'email' => 'proposed@example.test',
        'challenge_id' => 'invalid challenge', 'code' => '123456',
    ])->assertSessionHasErrors('challenge_id');
    $message = session('errors')->first('challenge_id');
    $response = $this->withCookie(config('session.cookie'), session()->getId())->get($base.'/settings')->assertOk();
    $document = new DOMDocument;
    @$document->loadHTML($response->getContent());
    $xpath = new DOMXPath($document);
    $passwordSection = $xpath->query('//section[@id="account-password"]')->item(0);
    expect($passwordSection->textContent)->not->toContain($message);
    expect(substr_count($response->getContent(), e($message)))->toBe(1);
});
