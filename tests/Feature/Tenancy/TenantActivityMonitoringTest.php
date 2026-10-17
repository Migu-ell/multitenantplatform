<?php

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

test('staff activation toggles the account action and records actual tenant changes without submitted secrets', function (): void {
    $suffix = Str::lower(Str::random(6));
    [$tenant, $admin] = provisionTestTenant('activity_'.$suffix, 'activity-'.$suffix.'.test');
    $baseUrl = 'http://'.$tenant->domains->first()->domain;
    initializeTestTenant($tenant);
    $cashier = User::create([
        'name' => 'Activity Cashier', 'email' => 'cashier@example.test', 'password' => 'password',
        'role' => 'cashier', 'is_active' => true,
    ]);
    $technician = User::create([
        'name' => 'Activity Technician', 'email' => 'technician@example.test', 'password' => 'password',
        'role' => 'technician', 'is_active' => false,
    ]);
    tenancy()->end();
    $this->actingAs($admin, 'web')->withSession(['tenant_context_id' => $tenant->id]);
    $this->get($baseUrl.'/staff')->assertOk()
        ->assertSee($baseUrl.'/staff/'.$technician->id.'/activate', false);
    $this->delete($baseUrl.'/staff/'.$cashier->id)->assertRedirect($baseUrl.'/staff');
    $this->get($baseUrl.'/staff')->assertOk()
        ->assertSee($baseUrl.'/staff/'.$cashier->id.'/activate', false);
    $this->patch($baseUrl.'/staff/'.$cashier->id.'/activate')->assertRedirect($baseUrl.'/staff');
    $this->patch($baseUrl.'/staff/'.$technician->id.'/activate')->assertRedirect($baseUrl.'/staff');
    $this->post($baseUrl.'/products', ['password' => 'DO-NOT-STORE', 'token' => 'PRIVATE-TOKEN'])
        ->assertSessionHasErrors();

    $logs = DB::connection('central')->table('tenant_activity_logs')->where('tenant_id', $tenant->id)->get();
    expect($logs->where('category', 'staff'))->toHaveCount(3)
        ->and($logs->where('category', 'navigation')->count())->toBe(2)
        ->and($logs->pluck('actor_id')->unique()->all())->toBe([$admin->id])
        ->and($logs->where('outcome', 'validation_failed')->count())->toBe(1)
        ->and(json_encode($logs))->not->toContain('DO-NOT-STORE', 'PRIVATE-TOKEN');
    $deactivation = $logs->firstWhere('action', 'Deactivated staff account');
    $record = json_decode($deactivation->details, true)['records'][0];
    expect($record['id'])->toBe((string) $cashier->id)
        ->and((int) $record['fields']['is_active']['before'])->toBe(1)
        ->and((int) $record['fields']['is_active']['after'])->toBe(0);

    $this->actingAs($cashier, 'web')->withSession(['tenant_context_id' => $tenant->id])
        ->patch($baseUrl.'/staff/'.$technician->id.'/activate')->assertForbidden();
    $this->get($baseUrl.'/page-summary/dashboard')->assertOk();
    expect(DB::connection('central')->table('tenant_activity_logs')->where('category', 'navigation')->count())->toBe(2);
});

test('tenant sign-ins and sign-outs are recorded without passwords or session identifiers', function (): void {
    $suffix = Str::lower(Str::random(6));
    [$tenant] = provisionTestTenant('activity_auth_'.$suffix, 'activity-auth-'.$suffix.'.test');
    $baseUrl = 'http://'.$tenant->domains->first()->domain;
    $this->post($baseUrl.'/login', ['email' => $tenant->email, 'password' => 'password'])
        ->assertRedirect($baseUrl.'/dashboard');
    $this->post($baseUrl.'/logout')->assertRedirect(route('landing'));
    $logs = DB::connection('central')->table('tenant_activity_logs')->where('tenant_id', $tenant->id)->orderBy('id')->get();
    expect($logs->pluck('action')->all())->toBe(['Signed in', 'Signed out'])
        ->and($logs->pluck('actor_role')->unique()->all())->toBe(['shop_admin'])
        ->and(json_encode($logs))->not->toContain('password', 'session_id');
});
