<?php

declare(strict_types=1);

use App\Support\Auth\TenantSessionFingerprint;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Cookie;

uses(DatabaseMigrations::class);

function rememberLoginCookie($response): Cookie
{
    $name = Auth::guard('web')->getRecallerName();
    foreach ($response->headers->getCookies() as $cookie) {
        if ($cookie->getName() === $name) {
            return $cookie;
        }
    }

    throw new LogicException('The remember cookie was not issued.');
}

test('checked remember login issues a host-only secure HttpOnly cookie for thirty days', function (): void {
    [$tenant, $admin] = provisionTestTenant('remember_duration', 'remember-duration.test');
    config()->set('session.secure', true);
    config()->set('session.domain', null);
    config()->set('auth.remember_minutes', 43_200);

    $startedAt = now()->timestamp;
    $response = $this->post('https://remember-duration.test/login', [
        'email' => $admin->email,
        'password' => 'password',
        'remember' => '1',
    ]);
    $response->assertRedirect('/dashboard');
    $cookie = rememberLoginCookie($response);
    expect($cookie->getDomain())->toBeNull()
        ->and($cookie->isHttpOnly())->toBeTrue()
        ->and($cookie->isSecure())->toBeTrue()
        ->and($cookie->getExpiresTime() - $startedAt)->toBeGreaterThanOrEqual(43_200 * 60 - 10)
        ->and($cookie->getExpiresTime() - $startedAt)->toBeLessThanOrEqual(43_200 * 60 + 10)
        ->and($response->headers->get('Set-Cookie'))->not->toBeNull();
});

test('unchecked login expires the device remember cookie without rotating other devices token', function (): void {
    [$tenant, $admin] = provisionTestTenant('remember_unchecked', 'remember-unchecked.test');
    $remembered = $this->post('http://remember-unchecked.test/login', [
        'email' => $admin->email,
        'password' => 'password',
        'remember' => '1',
    ]);
    $oldCookie = rememberLoginCookie($remembered);
    initializeTestTenant($tenant);
    $token = $admin->fresh()->getRememberToken();
    tenancy()->end();
    $this->flushSession();
    Auth::forgetGuards();

    $response = $this->post('http://remember-unchecked.test/login', [
        'email' => $admin->email,
        'password' => 'password',
    ]);
    $response->assertRedirect('/dashboard');
    $deletion = rememberLoginCookie($response);
    expect($oldCookie->getExpiresTime())->toBeGreaterThan(now()->timestamp)
        ->and($deletion->getExpiresTime())->toBeLessThan(now()->timestamp);
    initializeTestTenant($tenant);
    expect($admin->fresh()->getRememberToken())->toBe($token);
});

test('invalid remember checkbox values fail validation before authentication', function (): void {
    [$tenant, $admin] = provisionTestTenant('remember_invalid', 'remember-invalid.test');
    foreach (['on', 'unexpected'] as $remember) {
        $this->post('http://remember-invalid.test/login', [
            'email' => $admin->email, 'password' => 'password', 'remember' => $remember,
        ])->assertSessionHasErrors('remember');
    }
});

test('a valid remembered login restores missing tenant binding and password marker after session expiry', function (): void {
    [$tenant, $admin] = provisionTestTenant('remember_restore', 'remember-restore.test');
    $login = $this->post('http://remember-restore.test/login', [
        'email' => $admin->email, 'password' => 'password', 'remember' => '1',
    ]);
    $cookie = rememberLoginCookie($login);
    $this->flushSession();
    Auth::forgetGuards();
    $response = $this->call('GET', 'http://remember-restore.test/dashboard', [], [$cookie->getName() => $cookie->getValue()]);
    $response->assertOk();
    expect(session('tenant_context_id'))->toBe((string) $tenant->id)
        ->and(session(TenantSessionFingerprint::SESSION_KEY))->toBe(TenantSessionFingerprint::for($admin));
});

test('an explicitly mismatched tenant session binding is never overwritten by a remember cookie', function (): void {
    [$tenant, $admin] = provisionTestTenant('remember_mismatch', 'remember-mismatch.test');
    $login = $this->post('http://remember-mismatch.test/login', [
        'email' => $admin->email, 'password' => 'password', 'remember' => '1',
    ]);
    $cookie = rememberLoginCookie($login);
    $this->flushSession()->withSession(['tenant_context_id' => 'another-tenant']);
    Auth::forgetGuards();
    $this->call('GET', 'http://remember-mismatch.test/dashboard', [], [$cookie->getName() => $cookie->getValue()])
        ->assertForbidden();
});

test('a remembered cookie cannot authenticate another tenant with the same user ID', function (): void {
    [$firstTenant, $firstAdmin] = provisionTestTenant('remember_first', 'remember-first.test');
    [$secondTenant, $secondAdmin] = provisionTestTenant('remember_second', 'remember-second.test');
    $login = $this->post('http://remember-first.test/login', [
        'email' => $firstAdmin->email, 'password' => 'password', 'remember' => '1',
    ]);
    $cookie = rememberLoginCookie($login);
    $this->flushSession();
    Auth::forgetGuards();
    expect($firstAdmin->id)->toBe($secondAdmin->id);
    $this->call('GET', 'http://remember-second.test/dashboard', [], [$cookie->getName() => $cookie->getValue()])
        ->assertRedirect('http://remember-second.test/login');
});

test('remembered recovery respects password revocation inactive accounts and current roles', function (string $change): void {
    [$tenant, $admin] = provisionTestTenant('remember_'.$change, 'remember-'.$change.'.test');
    $base = 'http://remember-'.$change.'.test';
    $login = $this->post($base.'/login', [
        'email' => $admin->email, 'password' => 'password', 'remember' => '1',
    ]);
    $cookie = rememberLoginCookie($login);
    initializeTestTenant($tenant);
    if ($change === 'password') {
        $admin->update(['password' => 'new synthetic password 123!']);
        $admin->setRememberToken('rotated-remember-token');
        $admin->save();
    } elseif ($change === 'role') {
        $admin->update(['role' => 'technician']);
    } else {
        $admin->update(['is_active' => false]);
    }
    tenancy()->end();
    $this->flushSession();
    Auth::forgetGuards();
    $path = $change === 'role' ? '/products' : '/dashboard';
    $response = $this->call('GET', $base.$path, [], [$cookie->getName() => $cookie->getValue()]);
    if ($change === 'password') {
        $response->assertRedirect($base.'/login');
    } else {
        $response->assertForbidden();
    }
})->with(['password', 'role', 'inactive']);

test('logout expires the remember cookie and revokes the stored token', function (): void {
    [$tenant, $admin] = provisionTestTenant('remember_logout', 'remember-logout.test');
    $base = 'http://remember-logout.test';
    $login = $this->post($base.'/login', [
        'email' => $admin->email, 'password' => 'password', 'remember' => '1',
    ]);
    $cookie = rememberLoginCookie($login);
    initializeTestTenant($tenant);
    $oldToken = $admin->fresh()->getRememberToken();
    tenancy()->end();
    $logout = $this->call('POST', $base.'/logout', [], [$cookie->getName() => $cookie->getValue()]);
    $logout->assertRedirect();
    $deletion = rememberLoginCookie($logout);
    expect($deletion->getExpiresTime())->toBeLessThan(now()->timestamp);
    initializeTestTenant($tenant);
    expect($admin->fresh()->getRememberToken())->not->toBe($oldToken);
});
