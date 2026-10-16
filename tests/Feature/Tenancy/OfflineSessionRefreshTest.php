<?php

declare(strict_types=1);

use App\Actions\Sales\BuildOfflineOwnerKeyAction;
use App\Models\Product;
use App\Models\Sale;
use App\Models\StockLog;
use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Cookie;

function offlineSessionFixture(): array
{
    $suffix = Str::lower(Str::random(8));
    [$tenant, $admin] = provisionTestTenant('offline_session_'.$suffix, 'offline-session-'.$suffix.'.test');
    initializeTestTenant($tenant);
    $cashier = User::create([
        'name' => 'Synthetic cashier', 'email' => 'cashier-'.$suffix.'@example.test',
        'password' => 'cashier-password', 'role' => 'cashier', 'is_active' => true,
    ]);
    $technician = User::create([
        'name' => 'Synthetic technician', 'email' => 'technician-'.$suffix.'@example.test',
        'password' => 'technician-password', 'role' => 'technician', 'is_active' => true,
    ]);
    $product = Product::create([
        'sku' => 'SESSION-'.$suffix, 'name' => 'Synthetic untouched stock',
        'price' => '10.00', 'cost' => '5.00', 'stock' => 7,
        'low_stock_threshold' => 1, 'tracks_stock' => true, 'is_active' => true,
    ]);
    tenancy()->end();

    return [$tenant, $admin, $cashier, $technician, $product];
}

function offlineSessionRememberCookie($response): Cookie
{
    $name = Auth::guard('web')->getRecallerName();
    foreach ($response->headers->getCookies() as $cookie) {
        if ($cookie->getName() === $name) {
            return $cookie;
        }
    }

    throw new LogicException('A synthetic remember cookie was not issued.');
}

test('session refresh returns only current authorized owner and session CSRF without business writes', function (): void {
    [$tenant, $admin, $cashier, $technician, $product] = offlineSessionFixture();
    $base = 'http://'.$tenant->domains->first()->domain;
    initializeTestTenant($tenant);
    $expectedAdmin = app(BuildOfflineOwnerKeyAction::class)->execute($tenant, $admin);
    $expectedCashier = app(BuildOfflineOwnerKeyAction::class)->execute($tenant, $cashier);
    tenancy()->end();

    foreach ([[$admin, $expectedAdmin], [$cashier, $expectedCashier]] as [$actor, $expected]) {
        $response = $this->actingAs($actor, 'web')
            ->withSession(['tenant_context_id' => $tenant->id])
            ->getJson($base.'/sales/offline-session?owner_key='.str_repeat('f', 64))
            ->assertOk()
            ->assertJsonStructure(['data' => ['owner_key', 'csrf_token']])
            ->assertJsonPath('data.owner_key', $expected)
            ->assertHeader('Cache-Control', 'no-store, private');
        expect($response->json('data.csrf_token'))->toBe(session()->token());
        expect(array_keys($response->json('data')))->toBe(['owner_key', 'csrf_token']);
    }
    $this->actingAs($technician, 'web')->withSession(['tenant_context_id' => $tenant->id])
        ->getJson($base.'/sales/offline-session')->assertForbidden();
    initializeTestTenant($tenant);
    expect(Sale::count())->toBe(0)
        ->and(StockLog::count())->toBe(0)
        ->and($product->fresh()->stock)->toBe(7)
        ->and($admin->fresh()->getAuthPassword())->toBe($admin->getAuthPassword());
});

test('guest JSON refresh is unauthorized', function (): void {
    [$tenant] = offlineSessionFixture();
    $this->getJson('http://'.$tenant->domains->first()->domain.'/sales/offline-session')
        ->assertUnauthorized();
});

test('policy renewal allows session recovery but first-time policy acceptance remains required', function (): void {
    config()->set('legal.require_terms_acceptance', true);
    [$tenant, $admin] = offlineSessionFixture();
    $base = 'http://'.$tenant->domains->first()->domain;
    initializeTestTenant($tenant);
    $admin->forceFill(['terms_accepted_at' => now()->subDay(), 'terms_accepted_version' => 'older-synthetic-version'])->save();
    tenancy()->end();

    $this->actingAs($admin, 'web')->withSession(['tenant_context_id' => $tenant->id])
        ->getJson($base.'/sales/offline-session')->assertOk();

    initializeTestTenant($tenant);
    $admin->forceFill(['terms_accepted_at' => null, 'terms_accepted_version' => null])->save();
    tenancy()->end();
    $this->actingAs($admin, 'web')->withSession(['tenant_context_id' => $tenant->id])
        ->getJson($base.'/sales/offline-session')->assertStatus(428);
});

test('remembered session refresh rebuilds tenant binding and rotates session CSRF', function (): void {
    [$tenant, $admin] = offlineSessionFixture();
    $base = 'http://'.$tenant->domains->first()->domain;
    $login = $this->post($base.'/login', [
        'email' => $admin->email, 'password' => 'password', 'remember' => '1',
    ])->assertRedirect('/dashboard');
    $cookie = offlineSessionRememberCookie($login);
    $oldCsrf = session()->token();
    $this->flushSession();
    Auth::forgetGuards();

    $response = $this->call('GET', $base.'/sales/offline-session', [], [$cookie->getName() => $cookie->getValue()], [], ['HTTP_ACCEPT' => 'application/json'])
        ->assertOk();
    initializeTestTenant($tenant);
    $expectedOwner = app(BuildOfflineOwnerKeyAction::class)->execute($tenant, $admin);
    tenancy()->end();
    expect($response->json('data.owner_key'))->toBe($expectedOwner)
        ->and($response->json('data.csrf_token'))->toBe(session()->token())
        ->and($response->json('data.csrf_token'))->not->toBe($oldCsrf)
        ->and(session('tenant_context_id'))->toBe((string) $tenant->id);
});

test('stale password or mismatched tenant binding cannot refresh offline session', function (): void {
    [$tenant, $admin] = offlineSessionFixture();
    $base = 'http://'.$tenant->domains->first()->domain;
    $login = $this->post($base.'/login', [
        'email' => $admin->email, 'password' => 'password', 'remember' => '1',
    ])->assertRedirect('/dashboard');
    $cookie = offlineSessionRememberCookie($login);

    $this->flushSession()->withSession(['tenant_context_id' => 'another-tenant']);
    Auth::forgetGuards();
    $this->call('GET', $base.'/sales/offline-session', [], [$cookie->getName() => $cookie->getValue()], [], ['HTTP_ACCEPT' => 'application/json'])
        ->assertForbidden();

    initializeTestTenant($tenant);
    $admin->fresh()->update(['password' => 'changed-synthetic-password']);
    tenancy()->end();
    $this->flushSession();
    Auth::forgetGuards();
    $this->call('GET', $base.'/sales/offline-session', [], [$cookie->getName() => $cookie->getValue()], [], ['HTTP_ACCEPT' => 'application/json'])
        ->assertUnauthorized();
});
