<?php

use App\Actions\Sales\CreateQuotationAction;
use App\Models\Product;
use App\Models\RepairJob;
use App\Models\User;

function pilotRoleStaff(string $role, string $suffix): User
{
    return User::create(['name' => 'Synthetic '.$suffix, 'email' => $suffix.'@pilot-role.test', 'password' => 'password', 'role' => $role, 'is_active' => true]);
}

beforeEach(function (): void {
    [$this->roleTenant, $this->roleManager] = provisionTestTenant('pilot-role-workflow', 'pilot-role-workflow.test');
    initializeTestTenant($this->roleTenant);
    $this->roleCashier = pilotRoleStaff('cashier', 'cashier');
    $this->roleTechA = pilotRoleStaff('technician', 'technician-a');
    $this->roleTechB = pilotRoleStaff('technician', 'technician-b');
    $product = Product::create(['name' => 'Synthetic role item', 'price' => '10.00', 'stock' => 2, 'low_stock_threshold' => 0, 'is_active' => true]);
    app(CreateQuotationAction::class)->execute(['cart_items' => [['id' => $product->id, 'quantity' => 1]]], $this->roleManager);
    $this->roleJobA = RepairJob::create(['technician_id' => $this->roleTechA->id, 'device' => 'Synthetic device Alpha', 'issue_description' => 'Synthetic issue Alpha', 'status' => 'pending', 'estimated_cost' => '50.00']);
    $this->roleJobB = RepairJob::create(['technician_id' => $this->roleTechB->id, 'device' => 'Synthetic device Beta', 'issue_description' => 'Synthetic issue Beta', 'status' => 'pending', 'estimated_cost' => '75.00']);
    tenancy()->end();
});

test('manager sees both technician jobs while each technician sees only the assigned job', function (): void {
    $base = 'http://'.$this->roleTenant->domains->first()->domain;
    $this->actingAs($this->roleManager, 'web')->withSession(['tenant_context_id' => $this->roleTenant->id])->get($base.'/repair-jobs')->assertOk()->assertSeeText('Synthetic device Alpha')->assertSeeText('Synthetic device Beta');
    foreach ([[$this->roleTechA, $this->roleJobA, $this->roleJobB], [$this->roleTechB, $this->roleJobB, $this->roleJobA]] as [$tech, $own, $other]) {
        $this->actingAs($tech, 'web')->withSession(['tenant_context_id' => $this->roleTenant->id])->get($base.'/repair-jobs')->assertOk()->assertSeeText($own->device)->assertDontSeeText($other->device);
        $this->actingAs($tech, 'web')->withSession(['tenant_context_id' => $this->roleTenant->id])->get($base.'/repair-jobs/'.$own->id.'/edit')->assertOk()->assertSee('name="status"', false)->assertSee('name="technician_notes"', false)->assertDontSee('name="technician_id"', false)->assertDontSee('name="estimated_cost"', false);
        $this->actingAs($tech, 'web')->withSession(['tenant_context_id' => $this->roleTenant->id])->get($base.'/repair-jobs/'.$other->id.'/edit')->assertForbidden();
    }
});

test('technician updates assigned progress only and cannot reassign or change financial details', function (): void {
    $base = 'http://'.$this->roleTenant->domains->first()->domain;
    $this->actingAs($this->roleTechA, 'web')->withSession(['tenant_context_id' => $this->roleTenant->id])->put($base.'/repair-jobs/'.$this->roleJobA->id, [
        'status' => 'completed', 'technician_notes' => 'Synthetic repair completed', 'technician_id' => $this->roleTechB->id, 'estimated_cost' => '999.00', 'final_cost' => '999.00', 'device' => 'Unauthorized replacement',
    ])->assertRedirect()->assertSessionHasNoErrors();
    $this->actingAs($this->roleTechA, 'web')->withSession(['tenant_context_id' => $this->roleTenant->id])->put($base.'/repair-jobs/'.$this->roleJobB->id, ['status' => 'completed', 'technician_notes' => 'Unauthorized'])->assertForbidden();
    $this->actingAs($this->roleTechA, 'web')->withSession(['tenant_context_id' => $this->roleTenant->id])->delete($base.'/repair-jobs/'.$this->roleJobA->id)->assertForbidden();
    initializeTestTenant($this->roleTenant);
    $own = $this->roleJobA->fresh();
    expect($own->status)->toBe('completed')->and($own->technician_notes)->toBe('Synthetic repair completed')->and($own->completed_at)->not->toBeNull()
        ->and((int) $own->technician_id)->toBe($this->roleTechA->id)->and($own->device)->toBe('Synthetic device Alpha')->and($own->estimated_cost)->toBe('50.00')->and($own->final_cost)->toBeNull()
        ->and($this->roleJobB->fresh()->status)->toBe('pending');
});

test('two technicians cannot access checkout stock quotations forecasts or manager settings', function (): void {
    $base = 'http://'.$this->roleTenant->domains->first()->domain;
    foreach ([$this->roleTechA, $this->roleTechB] as $tech) {
        foreach (['/sales/create', '/sales/offline-catalog', '/products', '/quotations', '/quotations/create', '/analytics/forecast', '/staff', '/settings', '/repair-jobs/create'] as $path) {
            $this->actingAs($tech, 'web')->withSession(['tenant_context_id' => $this->roleTenant->id])->get($base.$path)->assertForbidden();
        }
        foreach (['/sales', '/sales/offline-sync', '/products/1/stock', '/quotations', '/quotations/1/convert', '/repair-jobs'] as $path) {
            $this->actingAs($tech, 'web')->withSession(['tenant_context_id' => $this->roleTenant->id])->postJson($base.$path, [])->assertForbidden();
        }
    }
});

test('cashier can open checkout and quotes but cannot access repair management or restock', function (): void {
    $base = 'http://'.$this->roleTenant->domains->first()->domain;
    foreach (['/sales/create', '/quotations'] as $path) {
        $this->actingAs($this->roleCashier, 'web')->withSession(['tenant_context_id' => $this->roleTenant->id])->get($base.$path)->assertOk();
    }
    foreach (['/products', '/repair-jobs', '/quotations/create', '/staff', '/analytics/forecast'] as $path) {
        $this->actingAs($this->roleCashier, 'web')->withSession(['tenant_context_id' => $this->roleTenant->id])->get($base.$path)->assertForbidden();
    }
    $this->actingAs($this->roleCashier, 'web')->withSession(['tenant_context_id' => $this->roleTenant->id])->postJson($base.'/products/1/stock', [])->assertForbidden();
});

test('technician session cannot read or modify jobs on a different shop host', function (): void {
    [$otherTenant] = provisionTestTenant('pilot-role-other', 'pilot-role-other.test');
    initializeTestTenant($otherTenant);
    $otherTech = pilotRoleStaff('technician', 'other-technician');
    $otherJob = RepairJob::create(['technician_id' => $otherTech->id, 'device' => 'Other synthetic device', 'status' => 'pending']);
    tenancy()->end();
    $url = 'http://'.$otherTenant->domains->first()->domain.'/repair-jobs/'.$otherJob->id;
    foreach ([$this->roleTechA, $this->roleTechB] as $tech) {
        $this->actingAs($tech, 'web')->withSession(['tenant_context_id' => $this->roleTenant->id])->getJson($url.'/edit')->assertForbidden();
        $this->actingAs($tech, 'web')->withSession(['tenant_context_id' => $this->roleTenant->id])->putJson($url, ['status' => 'completed'])->assertForbidden();
    }
    initializeTestTenant($otherTenant);
    expect($otherJob->fresh()->status)->toBe('pending');
});
