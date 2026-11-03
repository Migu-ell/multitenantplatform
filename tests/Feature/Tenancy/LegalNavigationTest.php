<?php

use Illuminate\Support\Str;

test('tenant legal pages keep guests and signed-in users on their workspace host', function (): void {
    $suffix = Str::lower(Str::random(6));
    [$tenant, $admin] = provisionTestTenant('legal_nav_'.$suffix, 'legal-nav-'.$suffix.'.test');
    $baseUrl = 'http://'.$tenant->domains->first()->domain;

    foreach (['/terms' => '/privacy', '/privacy' => '/terms'] as $path => $opposite) {
        $this->get($baseUrl.$path)
            ->assertOk()
            ->assertSee('href="/login"', false)
            ->assertSee('Return to login')
            ->assertSee('href="'.$opposite.'"', false)
            ->assertDontSee('href="'.rtrim(config('app.url'), '/').$opposite.'"', false);
    }

    $this->actingAs($admin, 'web')->withSession(['tenant_context_id' => $tenant->id]);

    foreach (['/terms', '/privacy'] as $path) {
        $this->get($baseUrl.$path)
            ->assertOk()
            ->assertSee('href="/dashboard"', false)
            ->assertSee('Return to dashboard');
    }
});
