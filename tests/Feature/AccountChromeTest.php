<?php

use App\Models\CentralUser;
use App\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Blade;

uses(RefreshDatabase::class);

test('shared account chrome has no notification control or empty notification modal', function (): void {
    $admin = CentralUser::create([
        'name' => 'Chrome Admin',
        'email' => 'chrome-admin@example.test',
        'password' => 'password',
        'role' => 'super_admin',
        'is_active' => true,
    ]);

    $dashboard = $this->actingAs($admin, 'central')->get(route('admin.dashboard'))->assertOk();
    $header = Blade::render('<x-header />');

    foreach ([$dashboard->getContent(), $header] as $html) {
        $document = new DOMDocument;
        @$document->loadHTML($html);
        $xpath = new DOMXPath($document);

        expect($xpath->query('//*[@aria-label="Notifications" or @title="No new notifications"]')->length)->toBe(0)
            ->and($xpath->query('//*[@id="admin-notifications-title" or @name="admin-notifications"]')->length)->toBe(0)
            ->and($html)->not->toContain('No notifications are available.', 'admin-notifications');
    }
});

test('tenant administration omits the unused tenant username while retaining account controls', function (): void {
    $admin = CentralUser::create([
        'name' => 'Tenant Admin',
        'email' => 'tenant-admin@example.test',
        'password' => 'password',
        'role' => 'super_admin',
        'is_active' => true,
    ]);
    $tenant = Tenant::create([
        'id' => 'account-chrome-tenant',
        'shop_name' => 'Synthetic Shop',
        'owner_name' => 'Synthetic Owner',
        'email' => 'synthetic-owner@example.test',
        'phone_number' => '09171234567',
        'status' => 'inactive',
        'requested_status' => 'inactive',
    ]);

    $this->actingAs($admin, 'central');
    foreach ([
        route('admin.tenants.index'),
        route('admin.tenants.create'),
        route('admin.tenants.show', $tenant),
        route('admin.tenants.edit', $tenant),
    ] as $url) {
        $html = $this->get($url)->assertOk()->getContent();
        $document = new DOMDocument;
        @$document->loadHTML($html);
        $xpath = new DOMXPath($document);

        expect($xpath->query('//input[@name="username"]')->length)->toBe(0)
            ->and($xpath->query('//*[self::label or self::dt or self::p][normalize-space()="Username"]')->length)->toBe(0);
    }

    $this->get(route('admin.tenants.edit', $tenant))->assertSee('name="status"', false)
        ->assertSee('name="phone_number"', false);
    $this->get(route('admin.tenants.show', $tenant))->assertSee('Synthetic Shop');
});
