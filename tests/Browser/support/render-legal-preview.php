<?php

declare(strict_types=1);

use App\Actions\Testing\BrowserFixtureManager;
use App\Support\Legal\PolicyDocument;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ViewErrorBag;

require dirname(__DIR__, 3).'/vendor/autoload.php';
$application = require dirname(__DIR__, 3).'/bootstrap/app.php';
$application->make(Kernel::class)->bootstrap();
app(BrowserFixtureManager::class)->assertSafe();
URL::forceRootUrl(config('app.url'));

$terms = app(PolicyDocument::class)->load('terms');
$privacy = app(PolicyDocument::class)->load('privacy');
$terms['isDraft'] = false;
$privacy['isDraft'] = false;

$html = view('legal.accept', [
    'terms' => $terms,
    'privacy' => $privacy,
    'tenantContext' => false,
    'offlineDeviceOwnerKey' => null,
    'acceptStoreRoute' => 'legal.accept.store',
    'logoutRoute' => 'admin.logout',
    'errors' => new ViewErrorBag,
])->render();
File::ensureDirectoryExists(storage_path('framework/testing/legal-pages'));
File::put(storage_path('framework/testing/legal-pages/accept-preview.html'), $html);
URL::forceRootUrl(getenv('BROWSER_TENANT_URL') ?: 'http://browser-e2e.localhost:18084');
$tenantHtml = view('legal.accept', [
    'terms' => $terms,
    'privacy' => $privacy,
    'tenantContext' => true,
    'offlineDeviceOwnerKey' => str_repeat('a', 64),
    'acceptStoreRoute' => 'tenant.legal.accept.store',
    'logoutRoute' => 'logout',
    'errors' => new ViewErrorBag,
])->render();
File::put(storage_path('framework/testing/legal-pages/tenant-accept-preview.html'), $tenantHtml);
echo "Rendered synthetic acceptance UI preview; no account or business writes.\n";
