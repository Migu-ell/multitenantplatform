<?php

declare(strict_types=1);

use App\Actions\Testing\BrowserFixtureManager;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ViewErrorBag;

require dirname(__DIR__, 3).'/vendor/autoload.php';
$application = require dirname(__DIR__, 3).'/bootstrap/app.php';
$application->make(Kernel::class)->bootstrap();
app(BrowserFixtureManager::class)->assertSafe();

$previewDirectory = storage_path('framework/testing/password-code');
if (! is_dir($previewDirectory) && ! mkdir($previewDirectory, 0700, true) && ! is_dir($previewDirectory)) {
    throw new RuntimeException('Unable to create password-code preview directory.');
}
chmod($previewDirectory, 0700);

$tenantId = 'browser-shop-refinements-20261009';
$tenant = Tenant::query()->findOrFail($tenantId);
if ($tenant->status !== 'active' || ! $tenant->domains()->where('domain', $tenantId.'.localhost')->exists()) {
    throw new RuntimeException('The existing synthetic review shop is not ready.');
}

// Previews are generated in the browser-only stack and never submit a request.
$browserUrl = parse_url(getenv('BROWSER_TENANT_URL') ?: 'http://browser-e2e.localhost:18084');
$scheme = $browserUrl['scheme'] ?? 'http';
$port = isset($browserUrl['port']) ? ':'.$browserUrl['port'] : '';
URL::forceRootUrl($scheme.'://'.$tenantId.'.localhost'.$port);
$common = ['errors' => new ViewErrorBag];
$write = static function (string $name, string $html) use ($previewDirectory): void {
    $path = $previewDirectory.'/'.$name.'.html';
    if (file_put_contents($path, $html, LOCK_EX) === false) {
        throw new RuntimeException('Unable to write password-code preview.');
    }
    chmod($path, 0600);
};

$write('forgot', view('auth.forgot-password', $common)->render());
$write('reset', view('auth.reset-password', $common + [
    'email' => 'preview-admin@example.test',
    'challengeId' => '00000000-0000-4000-8000-000000000001',
])->render());

tenancy()->initialize($tenant);
try {
    $admin = User::query()->where('role', 'shop_admin')->firstOrFail();
    Auth::guard('web')->setUser($admin);
    $common += [
        'challengeId' => '00000000-0000-4000-8000-000000000001',
        'recipientEmail' => 'preview-admin@example.test',
    ];
    $write('change', view('auth.change-password', $common)->render());
    $member = new User(['name' => 'Synthetic Staff', 'email' => 'preview-staff@example.test', 'role' => 'cashier']);
    $member->id = 999999;
    $write('staff', view('app.staff.password', $common + ['member' => $member])->render());
} finally {
    Auth::guard('web')->forgetUser();
    tenancy()->end();
}

echo "Rendered four synthetic password-code previews; no account or password writes.\n";
