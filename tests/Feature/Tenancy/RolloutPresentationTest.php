<?php

use App\Models\CentralUser;
use Illuminate\Foundation\Vite;
use Illuminate\Support\Str;

test('combined rollout renders current tenant and administration surfaces with compiled assets', function (): void {
    $this->withVite();
    app(Vite::class)->useHotFile(storage_path('framework/testing/rollout-no-hot-file'))
        ->createAssetPathsUsing(fn (string $path): string => 'http://localhost:18084/'.$path);
    $suffix = Str::lower(Str::random(8));
    [$tenant, $owner] = provisionTestTenant('rollout_'.$suffix, 'rollout-'.$suffix.'.test');
    $directory = storage_path('framework/testing/rollout-review-20261031/previews');
    if (! is_dir($directory)) {
        mkdir($directory, 0755, true);
    }

    foreach (['dashboard', 'products', 'sales', 'staff', 'repair-jobs', 'quotations', 'rma', 'customers', 'analytics'] as $page) {
        $html = $this->actingAs($owner, 'web')->withSession(['tenant_context_id' => $tenant->id])
            ->get('http://'.$tenant->domains->first()->domain.'/'.$page)->assertOk()->getContent();
        $html = str_replace('http://'.$tenant->domains->first()->domain, 'http://localhost:18084', $html);
        file_put_contents($directory.'/tenant-'.$page.'.html', $html);
        expect($html)->toContain('data-mobile-workspace', '/build/assets/');
    }

    if (tenancy()->initialized) {
        tenancy()->end();
    }
    $central = CentralUser::create([
        'name' => 'Synthetic rollout reviewer', 'email' => 'rollout-reviewer@example.test',
        'password' => 'password', 'role' => 'super_admin', 'is_active' => true,
    ]);
    foreach (['dashboard', 'tenants.index', 'reports.index', 'settings.index'] as $route) {
        $html = $this->actingAs($central, 'central')->get(route('admin.'.$route))->assertOk()->getContent();
        file_put_contents($directory.'/admin-'.str_replace('.index', '', $route).'.html', $html);
        expect($html)->toContain('data-mobile-workspace', '/build/assets/');
    }
});
