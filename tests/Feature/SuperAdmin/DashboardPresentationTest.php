<?php

use App\Models\CentralUser;
use App\Models\Tenant;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

test('the platform dashboard presents each metric once and exposes accessible chart data', function (): void {
    $admin = CentralUser::create([
        'name' => 'Dashboard Admin', 'email' => 'dashboard-admin@example.test',
        'password' => 'password', 'role' => 'super_admin', 'is_active' => true,
    ]);

    $response = $this->actingAs($admin, 'central')->get(route('admin.dashboard'))
        ->assertOk()->assertSee('Platform Dashboard')->assertSee('Updated')
        ->assertSee(route('admin.reports.index'), false)
        ->assertSee(route('admin.tenants.index'), false);

    $document = new DOMDocument;
    @$document->loadHTML($response->getContent());
    $xpath = new DOMXPath($document);

    expect($xpath->query('//dl[@aria-label="Tenant overview"]/div/dt')->length)->toBe(4)
        ->and($xpath->query('//dl[@aria-label="Tenant overview"]/div/dd')->length)->toBe(4)
        ->and($xpath->query('//*[contains(@class,"metric-card-label") and normalize-space()="Total Tenants"]')->length)->toBe(1)
        ->and($xpath->query('//section[@aria-labelledby="dashboard-title"]//*[contains(text(),"Total Tenants")]')->length)->toBe(0)
        ->and($xpath->query('//canvas[@id="tenantChart" and @role="img" and @aria-label]')->length)->toBe(1)
        ->and($xpath->query('//table/caption[contains(text(),"Monthly tenant registrations")]')->length)->toBe(1)
        ->and($xpath->query('//*[@role="region" and @tabindex="0" and @aria-label="Recent tenant registrations"]')->length)->toBe(1);
    $refresh = $xpath->query('//button[@aria-label="Refresh dashboard"]')->item(0);
    expect(trim($refresh->textContent))->toBe('')
        ->and($refresh->getAttribute('title'))->toBe('Refresh dashboard')
        ->and($xpath->query('//a[@href="'.route('admin.reports.index').'"]/following-sibling::button[@aria-label="Refresh dashboard"]')->length)->toBe(1);
});

test('monthly registration totals fill empty months and respect Manila month boundaries', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-10-29 12:00:00', 'Asia/Manila'));
    $admin = CentralUser::create([
        'name' => 'Monthly Admin', 'email' => 'monthly-admin@example.test',
        'password' => 'password', 'role' => 'super_admin', 'is_active' => true,
    ]);
    foreach ([
        'outside' => '2025-10-31 15:59:59',
        'first' => '2025-10-31 16:00:00',
        'september' => '2026-09-30 15:59:59',
        'october' => '2026-09-30 16:00:00',
        'october-two' => '2026-10-28 00:00:00',
        'future' => '2026-10-31 16:00:00',
    ] as $id => $createdAt) {
        $tenant = Tenant::create([
            'id' => 'monthly-'.$id, 'shop_name' => 'Monthly Shop', 'owner_name' => 'Owner',
            'email' => $id.'@example.test', 'phone_number' => '09171234567',
            'status' => 'inactive', 'requested_status' => 'inactive',
        ]);
        DB::connection('central')->table('tenants')->where('id', $tenant->id)->update(['created_at' => $createdAt]);
    }

    $this->actingAs($admin, 'central')->get(route('admin.dashboard'))->assertOk()
        ->assertViewHas('chartLabels', ['Nov 2025', 'Dec 2025', 'Jan 2026', 'Feb 2026', 'Mar 2026', 'Apr 2026', 'May 2026', 'Jun 2026', 'Jul 2026', 'Aug 2026', 'Sep 2026', 'Oct 2026'])
        ->assertViewHas('chartValues', [1, 0, 0, 0, 0, 0, 0, 0, 0, 0, 1, 2])
        ->assertViewHas('newTenants', 2)
        ->assertSee('New This Month')->assertDontSee('New This Week')
        ->assertSee('Monthly registrations from Nov 2025 to Oct 2026.');
});
