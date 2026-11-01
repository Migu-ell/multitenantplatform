<?php

use App\Models\CentralUser;
use App\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Vite;
use Illuminate\Support\MessageBag;
use Illuminate\Support\ViewErrorBag;
use Illuminate\View\Middleware\ShareErrorsFromSession;

uses(RefreshDatabase::class);

test('tenant access confirmations explain retained records', function (): void {
    $this->withVite();
    app(Vite::class)->useHotFile(storage_path('framework/testing/tenant-access-no-hot-file'))
        ->createAssetPathsUsing(fn (string $path): string => 'http://localhost/'.$path);
    $admin = CentralUser::create(['name' => 'Synthetic Lifecycle Admin', 'email' => 'tenant-access@example.test', 'password' => 'password', 'role' => 'super_admin', 'is_active' => true]);
    foreach (['active', 'inactive'] as $status) {
        Tenant::create(['id' => 'access-'.$status, 'shop_name' => 'Synthetic '.$status.' shop', 'owner_name' => 'Synthetic Owner', 'email' => $status.'@review.test', 'status' => $status, 'requested_status' => $status]);
    }

    $response = $this->actingAs($admin, 'central')->get(route('admin.tenants.index'))->assertOk();
    $html = $response->getContent();
    expect($html)->toContain('tenant-access-confirm', 'tenant-delete-confirm', 'Activate tenant', 'Deactivate tenant', 'Its database and activity history will be retained')
        ->not->toContain('onsubmit="return confirm(');
    $directory = storage_path('framework/testing/tenant-access-20261031');
    if (! is_dir($directory)) {
        mkdir($directory, 0755, true);
    }
    file_put_contents($directory.'/preview.html', $html);
});

test('activation errors are shown in the list without opening tenant creation', function (): void {
    $admin = CentralUser::create(['name' => 'Synthetic Lifecycle Admin', 'email' => 'tenant-errors@example.test', 'password' => 'password', 'role' => 'super_admin', 'is_active' => true]);
    $errors = (new ViewErrorBag)->put('default', new MessageBag(['tenant_activation' => 'Provisioning must complete before activation.']));
    $this->withoutMiddleware(ShareErrorsFromSession::class);
    view()->share('errors', $errors);
    $errorHtml = $this->actingAs($admin, 'central')
        ->get(route('admin.tenants.index'))->assertOk()->getContent();
    $document = new DOMDocument;
    @$document->loadHTML($errorHtml);
    $xpath = new DOMXPath($document);
    expect($xpath->query('//p[@role="alert" and contains(., "must complete before activation")]')->length)->toBe(1);
    $createModal = $xpath->query('//*[@id="modal-tenant-create"]/../..')->item(0);
    expect($createModal?->getAttribute('style'))->toBe('display: none;');
});
