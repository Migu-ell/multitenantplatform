<?php

use App\Models\User;
use App\Notifications\TenantPasswordCodeNotification;
use App\Support\Tenancy\MySqlTenantIdentifier;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;

test('shop admin can manage an inventory clerk who must replace their assigned password', function (): void {
    [$tenant, $admin, $password] = provisionTestTenant('clerk-staff', 'clerk-staff.test');
    $base = 'http://clerk-staff.test';
    $assigned = 'Assigned clerk password 123!';
    $chosen = 'Chosen clerk password 456!';

    $this->post($base.'/login', ['email' => $admin->email, 'password' => $password])->assertRedirect('/dashboard');
    $this->post($base.'/staff', [
        'name' => 'Synthetic Inventory Clerk',
        'username' => 'stock_clerk',
        'role' => 'inventory_clerk',
        'password' => $assigned,
        'password_confirmation' => $assigned,
    ])->assertRedirect($base.'/staff');
    $this->get($base.'/staff')->assertOk()->assertSee('Synthetic Inventory Clerk');

    initializeTestTenant($tenant);
    $clerk = User::where('username', 'stock_clerk')->firstOrFail();
    expect($clerk->role)->toBe('inventory_clerk')->and($clerk->password_change_required)->toBeTrue();
    tenancy()->end();

    $this->get($base.'/staff/'.$clerk->id.'/edit')->assertOk();
    $this->get($base.'/staff/'.$clerk->id.'/password')->assertOk();
    $this->post($base.'/logout')->assertRedirect();
    $this->post($base.'/login', ['email' => 'stock_clerk', 'password' => $assigned])
        ->assertRedirect($base.'/staff-password/change');
    $this->get($base.'/staff-password/change')->assertOk();
    $this->put($base.'/staff-password', [
        'current_password' => $assigned,
        'password' => $chosen,
        'password_confirmation' => $chosen,
    ])->assertRedirect($base.'/login');
    $this->post($base.'/login', ['email' => 'stock_clerk', 'password' => $chosen])->assertRedirect();
    $this->get($base.'/staff')->assertForbidden();
    $this->post($base.'/logout')->assertRedirect();

    $this->post($base.'/login', ['email' => $admin->email, 'password' => $password])->assertRedirect('/dashboard');
    Notification::fake();
    $resetPath = $base.'/staff/'.$clerk->id.'/password';
    $this->post($resetPath.'/code')->assertRedirect($resetPath);
    $notification = Notification::sent($admin, TenantPasswordCodeNotification::class)->sole();
    preg_match('/six-digit code is: ([0-9]{6})/', implode(' ', $notification->toMail($admin)->introLines), $matches);
    $resetPassword = 'Reset clerk password 789!';
    $this->post($resetPath, [
        'challenge_id' => session('staff_password_challenge_'.$clerk->id),
        'code' => $matches[1],
        'password' => $resetPassword,
        'password_confirmation' => $resetPassword,
    ])->assertRedirect($base.'/staff');
    initializeTestTenant($tenant);
    $resetClerk = $clerk->fresh();
    expect($resetClerk->password_change_required)->toBeTrue()
        ->and(Hash::check($resetPassword, $resetClerk->password))->toBeTrue();
    tenancy()->end();

    $this->delete($base.'/staff/'.$clerk->id)->assertRedirect($base.'/staff');
    $this->post($base.'/logout')->assertRedirect();
    $this->post($base.'/login', ['email' => 'stock_clerk', 'password' => $resetPassword])->assertSessionHasErrors('email');
    $this->assertGuest('web');
});

test('an existing clerk session loses inventory access after role change and deactivation', function (): void {
    [$tenant] = provisionTestTenant('clerk-session', 'clerk-session.test');
    $base = 'http://clerk-session.test';
    initializeTestTenant($tenant);
    $clerk = User::create([
        'name' => 'Synthetic Clerk', 'username' => 'session_clerk',
        'password' => 'Synthetic clerk password', 'role' => 'inventory_clerk', 'is_active' => true,
    ]);
    tenancy()->end();

    $this->post($base.'/login', ['email' => $clerk->username, 'password' => 'Synthetic clerk password'])->assertRedirect();
    $this->get($base.'/products')->assertOk();
    initializeTestTenant($tenant);
    $clerk->update(['role' => 'cashier']);
    tenancy()->end();
    $this->get($base.'/products')->assertForbidden();
    $this->get($base.'/sales/create')->assertOk();

    initializeTestTenant($tenant);
    $clerk->update(['is_active' => false]);
    tenancy()->end();
    $this->get($base.'/sales/create')->assertForbidden();
    $this->assertGuest('web');
});

test('role migration preserves old users and refuses to remove the role while an inactive clerk exists', function (): void {
    [$tenant] = provisionTestTenant('clerk-role-schema', 'clerk-role-schema.test');
    $name = 'tenant_migration';
    $key = "database.connections.{$name}";
    $original = config($key);
    $previousDefault = DB::getDefaultConnection();
    $connection = $original;
    unset($connection['url']);
    $connection['database'] = MySqlTenantIdentifier::databaseNameFor($tenant);

    try {
        DB::purge($name);
        config()->set($key, $connection);
        DB::setDefaultConnection($name);
        $migration = require database_path('migrations/tenant/2026_11_06_092036_add_inventory_clerk_role_to_tenant_users.php');
        $migration->down();
        $users = fn () => DB::table('users')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all();
        DB::table('users')->insert([
            ['name' => 'Synthetic Cashier', 'role' => 'cashier', 'password' => 'synthetic'],
            ['name' => 'Synthetic Technician', 'role' => 'technician', 'password' => 'synthetic'],
        ]);
        $before = $users();
        $migration->up();
        expect($users())->toBe($before);
        DB::table('users')->insert(['name' => 'Synthetic Clerk', 'role' => 'inventory_clerk', 'password' => 'synthetic', 'is_active' => false]);
        $withClerk = $users();
        expect(fn () => $migration->down())->toThrow(RuntimeException::class, 'Cannot remove the inventory clerk role while clerk accounts exist.');
        expect($users())->toBe($withClerk);
    } finally {
        DB::setDefaultConnection($previousDefault);
        DB::purge($name);
        config()->set($key, $original);
    }
});
