<?php

use App\Models\CentralUser;
use App\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

function managementAdmin(): CentralUser
{
    return CentralUser::create([
        'name' => 'Management Admin', 'email' => 'management-admin@example.test',
        'password' => 'password', 'role' => 'super_admin', 'is_active' => true,
    ]);
}

function managementTenant(string $id, string $status = 'inactive'): Tenant
{
    return Tenant::create([
        'id' => $id, 'shop_name' => 'Shop '.$id, 'owner_name' => 'Owner '.$id,
        'email' => $id.'@example.test', 'phone_number' => '09171234567',
        'status' => $status, 'requested_status' => 'inactive',
    ]);
}

test('administration pages share compact mobile headers and retain desktop layout classes', function (): void {
    $tenant = managementTenant('management-mobile');
    $this->actingAs(managementAdmin(), 'central');
    foreach ([
        route('admin.dashboard'), route('admin.tenants.index'), route('admin.tenants.create'),
        route('admin.tenants.show', $tenant), route('admin.tenants.edit', $tenant),
        route('admin.settings.index'), route('admin.reports.index'),
    ] as $url) {
        $this->get($url)->assertOk()
            ->assertSee('data-mobile-workspace', false)
            ->assertSee('workspace-hero', false)
            ->assertSee('lg:ml-72', false)
            ->assertSee('aria-label="Close navigation"', false);
    }
});

test('tenant search matches identity fields while preserving filters and sort', function (): void {
    $admin = managementAdmin();
    $target = managementTenant('management-target');
    managementTenant('management-other');
    foreach ([$target->shop_name, $target->owner_name, $target->email, $target->id] as $search) {
        $this->actingAs($admin, 'central')->get(route('admin.tenants.index', ['q' => $search, 'sort' => 'name_asc', 'status' => 'inactive']))
            ->assertOk()->assertViewHas('tenants', fn ($tenants) => $tenants->total() === 1 && $tenants->first()->id === $target->id)
            ->assertSee('Search tenants')->assertSee('Delete tenant')
            ->assertDontSee('aria-label="Delete '.$target->shop_name.'"', false);
    }
    $this->get(route('admin.tenants.index', ['q' => 'management-target', 'status' => 'active']))
        ->assertViewHas('tenants', fn ($tenants) => $tenants->total() === 0);
});

test('tenant search is below the dark header and retains current list filters', function (): void {
    $response = $this->actingAs(managementAdmin(), 'central')
        ->get(route('admin.tenants.index', ['status' => 'inactive', 'sort' => 'name_asc', 'deleted' => 1]))->assertOk();
    $document = new DOMDocument;
    @$document->loadHTML($response->getContent());
    $xpath = new DOMXPath($document);
    expect($xpath->query('//section[@id="tenant-management-header"]//form[@role="search"]')->length)->toBe(0)
        ->and($xpath->query('//section[@id="tenant-management-header"]/following-sibling::div[1]//form[@role="search"]')->length)->toBe(1);
    foreach (['status' => 'inactive', 'sort' => 'name_asc', 'deleted' => '1'] as $name => $value) {
        expect($xpath->query('//form[@role="search"]//input[@name="'.$name.'" and @value="'.$value.'"]')->length)->toBe(1);
    }
});

test('deleting a tenant retains its record and domain and restoration never reactivates access', function (): void {
    $admin = managementAdmin();
    $tenant = managementTenant('management-delete');
    $tenant->domains()->create(['domain' => 'management-delete.test']);

    $this->actingAs($admin, 'central')->delete(route('admin.tenants.archive', $tenant))
        ->assertRedirect(route('admin.tenants.index'));
    expect(Tenant::find($tenant->id))->toBeNull()
        ->and(Tenant::withTrashed()->findOrFail($tenant->id)->trashed())->toBeTrue()
        ->and($tenant->domains()->count())->toBe(1);
    $this->get(route('admin.tenants.index'))->assertViewHas('tenants', fn ($tenants) => $tenants->total() === 0);
    $this->get(route('admin.tenants.index', ['deleted' => 1]))->assertOk()
        ->assertViewHas('tenants', fn ($tenants) => $tenants->total() === 1)->assertSee('Restore');
    $this->get('http://management-delete.test/login')->assertNotFound();
    $this->post(route('admin.tenants.restore', $tenant))->assertRedirect(route('admin.tenants.index'));
    expect(Tenant::findOrFail($tenant->id)->status)->toBe('inactive');
    $this->get('http://management-delete.test/login')->assertForbidden();
});

test('tenant deletion is restricted to super admins and cannot interrupt provisioning', function (): void {
    $tenant = managementTenant('management-pending', 'pending');
    $this->delete(route('admin.tenants.archive', $tenant))->assertRedirect(route('admin.login'));
    $this->actingAs(managementAdmin(), 'central')->delete(route('admin.tenants.archive', $tenant))
        ->assertSessionHasErrors('tenant_delete');
    expect(Tenant::findOrFail($tenant->id)->trashed())->toBeFalse();
    $staff = CentralUser::create(['name' => 'Staff', 'email' => 'management-staff@example.test', 'password' => 'password', 'role' => 'cashier', 'is_active' => true]);
    $this->actingAs($staff, 'central')->withSession(['password_hash_central' => $staff->password])
        ->delete(route('admin.tenants.archive', $tenant))->assertForbidden();
    $this->post(route('admin.tenants.restore', $tenant))->assertForbidden();
});

test('advanced report options are collapsed by default and expand when applied', function (): void {
    $this->actingAs(managementAdmin(), 'central');
    $tenant = managementTenant('management-report-filter');
    $response = $this->get(route('admin.reports.index', ['tenant_id' => $tenant->id]))->assertOk()->assertSee('More options');
    $document = new DOMDocument;
    @$document->loadHTML($response->getContent());
    $xpath = new DOMXPath($document);
    expect($xpath->query('//details[@id="report-advanced-filters" and @open]')->length)->toBe(0);
    $response = $this->get(route('admin.reports.index', ['tenant_id' => $tenant->id, 'actor_role' => 'cashier', 'outcome' => 'completed']))->assertOk();
    @$document->loadHTML($response->getContent());
    $xpath = new DOMXPath($document);
    expect($xpath->query('//details[@id="report-advanced-filters" and @open]')->length)->toBe(1)
        ->and($xpath->query('//details[@id="report-advanced-filters"]//select[@name="actor_role"]/option[@value="cashier" and @selected]')->length)->toBe(1);
});

test('delete actions are only offered and accepted for inactive tenants', function (string $status): void {
    $tenant = managementTenant('management-status-'.$status, $status);
    $response = $this->actingAs(managementAdmin(), 'central')->get(route('admin.tenants.index'))->assertOk();
    $document = new DOMDocument;
    @$document->loadHTML($response->getContent());
    $xpath = new DOMXPath($document);
    expect($xpath->query('//article/footer//button[contains(normalize-space(), "Delete tenant")]')->length)
        ->toBe($status === 'inactive' ? 1 : 0);

    $response = $this->delete(route('admin.tenants.archive', $tenant));
    if ($status === 'inactive') {
        $response->assertRedirect(route('admin.tenants.index'))->assertSessionHasNoErrors();
        expect(Tenant::withTrashed()->findOrFail($tenant->id)->trashed())->toBeTrue();
    } else {
        $response->assertSessionHasErrors('tenant_delete');
        expect(Tenant::findOrFail($tenant->id)->status)->toBe($status)
            ->and(Tenant::findOrFail($tenant->id)->trashed())->toBeFalse();
    }
})->with(['active', 'inactive', 'pending', 'provisioning', 'failed']);
