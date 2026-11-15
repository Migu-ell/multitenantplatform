<?php

declare(strict_types=1);

use App\Actions\Testing\BrowserFixtureManager;
use App\Support\Legal\PolicyDocument;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\MessageBag;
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

$html = view('auth.login', [
    'renewal' => true,
    'termsRequired' => true,
    'terms' => $terms,
    'privacy' => $privacy,
    'tenantContext' => false,
    'offlineDeviceOwnerKey' => null,
    'acceptStoreRoute' => 'legal.accept.store',
    'logoutRoute' => 'admin.logout',
    'errors' => new ViewErrorBag,
])->render();
File::ensureDirectoryExists(storage_path('framework/testing/legal-pages'));
File::put(storage_path('framework/testing/legal-pages/accept-preview.html'), str_replace(url('/').'/', '/', $html));
URL::forceRootUrl(getenv('BROWSER_TENANT_URL') ?: 'http://browser-e2e.localhost:18084');
$tenantHtml = view('auth.login', [
    'renewal' => true,
    'termsRequired' => true,
    'terms' => $terms,
    'privacy' => $privacy,
    'tenantContext' => true,
    'offlineDeviceOwnerKey' => str_repeat('a', 64),
    'acceptStoreRoute' => 'tenant.legal.accept.store',
    'logoutRoute' => 'logout',
    'errors' => new ViewErrorBag,
])->render();
File::put(storage_path('framework/testing/legal-pages/tenant-accept-preview.html'), str_replace(url('/').'/', '/', $tenantHtml));
$fallbackErrors = new ViewErrorBag;
$fallbackErrors->put('default', new MessageBag([
    'terms_accepted' => ['Read and agree to the Terms to continue.'],
]));
$fallbackHtml = view('auth.login', [
    'renewal' => false,
    'termsRequired' => true,
    'terms' => $terms,
    'privacy' => $privacy,
    'tenantContext' => true,
    'offlineDeviceOwnerKey' => null,
    'errors' => $fallbackErrors,
])->render();
File::put(storage_path('framework/testing/legal-pages/login-agreement-error-preview.html'), str_replace(url('/').'/', '/', $fallbackHtml));
echo "Rendered synthetic acceptance UI preview; no account or business writes.\n";
