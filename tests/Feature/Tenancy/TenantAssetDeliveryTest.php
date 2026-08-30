<?php

use Illuminate\Foundation\Vite;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Stancl\Tenancy\Controllers\TenantAssetsController;
use Stancl\Tenancy\Vite as TenantAwareVite;

test('tenant pages use the shared Vite build while same-path tenant uploads remain isolated', function (): void {
    [$tenant] = provisionTestTenant('asset-delivery', 'asset-delivery.test');
    [$otherTenant] = provisionTestTenant('other-assets', 'other-assets.test');
    $manifestFilename = 'manifest-asset-boundary-'.Str::uuid().'.json';
    $manifestPath = public_path('build/'.$manifestFilename);

    try {
        $this->withVite();
        app(Vite::class)->useManifestFilename($manifestFilename);
        File::ensureDirectoryExists(dirname($manifestPath));
        File::put($manifestPath, json_encode([
            'resources/css/app.css' => [
                'file' => 'assets/app-boundary.css',
                'src' => 'resources/css/app.css',
                'isEntry' => true,
            ],
            'resources/js/app.js' => [
                'file' => 'assets/app-boundary.js',
                'src' => 'resources/js/app.js',
                'isEntry' => true,
            ],
        ], JSON_THROW_ON_ERROR));

        initializeTestTenant($tenant);
        Storage::disk('public')->put('uploads/receipt.txt', 'first tenant upload');
        Storage::disk('local')->put('uploads/private.txt', 'must remain private');
        tenancy()->end();

        initializeTestTenant($otherTenant);
        Storage::disk('public')->put('uploads/receipt.txt', 'second tenant upload');
        tenancy()->end();

        expect(app(Vite::class))->toBeInstanceOf(TenantAwareVite::class);

        $this->get('http://asset-delivery.test/login')
            ->assertOk()
            ->assertSee('http://asset-delivery.test/build/assets/app-boundary.css', false)
            ->assertSee('http://asset-delivery.test/build/assets/app-boundary.js', false)
            ->assertDontSee('/tenancy/assets/build/', false);

        $firstAssetResponse = $this->get('http://asset-delivery.test/tenancy/assets/uploads/receipt.txt')
            ->assertOk();
        $secondAssetResponse = $this->get('http://other-assets.test/tenancy/assets/uploads/receipt.txt')
            ->assertOk();

        expect(file_get_contents($firstAssetResponse->baseResponse->getFile()->getPathname()))
            ->toBe('first tenant upload')
            ->and(file_get_contents($secondAssetResponse->baseResponse->getFile()->getPathname()))
            ->toBe('second tenant upload');

        $this->get('http://localhost/tenancy/assets/uploads/receipt.txt')
            ->assertNotFound();

        initializeTestTenant($tenant);
        expect(fn () => app(TenantAssetsController::class)->asset('uploads/private.txt'))
            ->toThrow(Exception::class, 'Accessing a nonexistent file');
        tenancy()->end();
    } finally {
        initializeTestTenant($tenant);
        Storage::disk('public')->delete('uploads/receipt.txt');
        Storage::disk('local')->delete('uploads/private.txt');
        tenancy()->end();

        initializeTestTenant($otherTenant);
        Storage::disk('public')->delete('uploads/receipt.txt');
        tenancy()->end();

        File::delete($manifestPath);
    }

    expect(tenancy()->initialized)->toBeFalse();
});
