<?php

use App\Models\User;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Str;

test('tenant pages share compact mobile hooks without removing summaries or navigation', function (): void {
    $suffix = Str::lower(Str::random(8));
    [$tenant, $admin] = provisionTestTenant('mobile_'.$suffix, 'mobile-'.$suffix.'.test');
    $base = 'http://'.$tenant->domains->first()->domain;

    foreach (['dashboard', 'products', 'sales', 'staff', 'repair-jobs', 'quotations', 'rma', 'customers', 'analytics'] as $page) {
        $this->actingAs($admin, 'web')->withSession(['tenant_context_id' => $tenant->id])
            ->get($base.'/'.$page)->assertOk()
            ->assertSee('data-mobile-workspace', false)
            ->assertSee('workspace-hero', false)
            ->assertSee('workspace-page-frame', false)
            ->assertSee('aria-label="Close navigation"', false);
    }

    initializeTestTenant($tenant);
    $staff = collect(['cashier', 'technician'])->mapWithKeys(fn ($role) => [$role => User::create([
        'name' => 'Mobile '.$role, 'email' => $role.'@mobile-'.$suffix.'.test',
        'password' => 'password', 'role' => $role, 'is_active' => true,
    ])]);
    tenancy()->end();
    foreach ($staff as $role => $user) {
        $this->actingAs($user, 'web')->withSession(['tenant_context_id' => $tenant->id])
            ->get($base.'/dashboard')->assertOk()
            ->assertSee('workspace-hero-actions', false)
            ->assertSee('workspace-hero-stats', false)
            ->assertSee(ucfirst($role).' Dashboard');
    }
});

test('compact shared headers retain all values descriptions and live bindings', function (): void {
    $stats = [
        ['label' => 'Active Products', 'value' => '12,345', 'description' => 'Across all categories'],
        ['label' => 'Sales Value Today', 'value' => '123,456,789.00'],
        ['label' => 'Pending Claims', 'value' => '9'],
    ];
    $html = Blade::render('<x-records-hero eyebrow="Shop" title="Inventory" description="Stock overview" :stats="$stats" :live="true" />', ['stats' => $stats]);
    $document = new DOMDocument;
    @$document->loadHTML($html);
    $xpath = new DOMXPath($document);
    expect($xpath->query('//div[contains(concat(" ", normalize-space(@class), " "), " workspace-hero-stat ")]')->length)->toBe(3)
        ->and($html)->toContain('12,345', '123,456,789.00', 'Across all categories', 'pageSummary[2]');
});
