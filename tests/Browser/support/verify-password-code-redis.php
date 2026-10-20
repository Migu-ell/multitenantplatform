<?php

declare(strict_types=1);

use App\Actions\Testing\BrowserFixtureManager;
use App\Models\Tenant;
use App\Models\User;
use App\Notifications\TenantPasswordCodeNotification;
use App\Support\Auth\TenantPasswordChallenge;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;

require dirname(__DIR__, 3).'/vendor/autoload.php';
$application = require dirname(__DIR__, 3).'/bootstrap/app.php';
$application->make(Kernel::class)->bootstrap();
app(BrowserFixtureManager::class)->assertSafe();
if (config('password_codes.store') !== 'redis') {
    throw new LogicException('This smoke check requires the configured Redis challenge store.');
}
$tenant = Tenant::findOrFail('browser-shop-refinements-20261009');
tenancy()->initialize($tenant);
try {
    $admin = User::where('role', 'shop_admin')->where('is_active', true)->firstOrFail();
    $before = DB::connection('tenant')->table('users')->orderBy('id')->get()->toJson();
    Notification::fake();
    $codes = app(TenantPasswordChallenge::class);
    $challenge = $codes->issue($admin, 'self_change', $admin);
    $notification = Notification::sent($admin, TenantPasswordCodeNotification::class)->sole();
    $message = implode(' ', $notification->toMail($admin)->introLines);
    if (! preg_match('/six-digit code is: ([0-9]{6})/', $message, $matches)) {
        throw new LogicException('The synthetic notification has no six-digit code.');
    }
    $cache = app('password-code.cache');
    $payload = $cache->get('tenant-password-code:challenge:'.$tenant->id.':'.$challenge);
    if (! is_array($payload) || in_array($matches[1], array_values($payload), true)) {
        throw new LogicException('Redis must retain only a keyed digest of the code.');
    }
    $writes = 0;
    $codes->complete($challenge, $matches[1], $admin, 'self_change', $admin, function () use (&$writes): void {
        $writes++;
    });
    $replayRejected = false;
    try {
        $codes->complete($challenge, $matches[1], $admin, 'self_change', $admin, function () use (&$writes): void {
            $writes++;
        });
    } catch (ValidationException) {
        $replayRejected = true;
    }
    if (! $replayRejected || $writes !== 1 || $before !== DB::connection('tenant')->table('users')->orderBy('id')->get()->toJson()) {
        throw new LogicException('The Redis challenge smoke check did not preserve account state.');
    }
    echo "Redis code storage, locked consumption and replay rejection passed; no account changed.\n";
} finally {
    tenancy()->end();
}
