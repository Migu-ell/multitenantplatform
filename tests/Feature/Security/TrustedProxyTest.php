<?php

use App\Http\Middleware\TrustConfiguredHosts;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\URL;
use Symfony\Component\HttpFoundation\Exception\SuspiciousOperationException;
use Symfony\Component\HttpFoundation\Request as SymfonyRequest;

beforeEach(function (): void {
    Route::get('/_security/proxy-verify', [
        'as' => 'security.proxy.verify',
        'middleware' => 'signed',
        'uses' => fn () => 'signature-valid',
    ]);

    Route::get('/_security/proxy-link', [
        'as' => 'security.proxy.link',
        'uses' => fn () => response()->json([
            'url' => URL::temporarySignedRoute('security.proxy.verify', now()->addMinute()),
        ]),
    ]);

    app('router')->getRoutes()->refreshNameLookups();
});

afterEach(function (): void {
    SymfonyRequest::setTrustedHosts([]);
});

test('a trusted internal proxy produces and verifies canonical HTTPS signed URLs', function (): void {
    $forwarded = [
        'Host' => 'localhost',
        'X-Forwarded-For' => '198.51.100.24',
        'X-Forwarded-Host' => 'attacker.example',
        'X-Forwarded-Proto' => 'https',
        'X-Forwarded-Port' => '443',
    ];

    $response = $this->withServerVariables(['REMOTE_ADDR' => '172.20.0.10'])
        ->withHeaders($forwarded)
        ->get('http://localhost/_security/proxy-link')
        ->assertOk();

    $signedUrl = $response->json('url');
    expect($signedUrl)->toStartWith('https://localhost/_security/proxy-verify')
        ->and($signedUrl)->not->toContain('attacker.example');

    $this->withServerVariables(['REMOTE_ADDR' => '172.20.0.10'])
        ->withHeaders($forwarded)
        ->get($signedUrl)
        ->assertOk()
        ->assertSeeText('signature-valid');
});

test('forwarded HTTPS is ignored from an untrusted public client', function (): void {
    $response = $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.50'])
        ->withHeaders([
            'Host' => 'localhost',
            'X-Forwarded-Proto' => 'https',
            'X-Forwarded-Port' => '443',
        ])
        ->get('http://localhost/_security/proxy-link')
        ->assertOk();

    expect($response->json('url'))->toStartWith('http://localhost/_security/proxy-verify');
});

test('trusted hosts accept the canonical tenant domain and reject an unrelated host', function (): void {
    config()->set('app.canonical_host', 'example.test');
    config()->set('app.trusted_hosts', ['custom-tenant.test']);
    SymfonyRequest::setTrustedHosts(app(TrustConfiguredHosts::class)->hosts());

    expect(SymfonyRequest::create('https://shop.example.test')->getHost())->toBe('shop.example.test')
        ->and(SymfonyRequest::create('https://custom-tenant.test')->getHost())->toBe('custom-tenant.test');

    expect(fn () => SymfonyRequest::create('https://attacker.example')->getHost())
        ->toThrow(SuspiciousOperationException::class);
});
