<?php

use App\Actions\Dashboard\BuildTenantPageSummary;
use App\Actions\Sales\CreateQuotationAction;
use App\Http\Controllers\Tenant\RepairJobController;
use App\Http\Requests\Tenant\UpdateRepairJobRequest;
use App\Models\Product;
use App\Models\RepairJob;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Routing\Route;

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
        'status' => 'in_progress', 'technician_notes' => 'Synthetic repair started', 'technician_id' => $this->roleTechB->id, 'estimated_cost' => '999.00', 'final_cost' => '999.00', 'device' => 'Unauthorized replacement',
    ])->assertRedirect()->assertSessionHasNoErrors();
    $this->actingAs($this->roleTechA, 'web')->withSession(['tenant_context_id' => $this->roleTenant->id])->put($base.'/repair-jobs/'.$this->roleJobB->id, ['status' => 'completed', 'technician_notes' => 'Unauthorized'])->assertForbidden();
    $this->actingAs($this->roleTechA, 'web')->withSession(['tenant_context_id' => $this->roleTenant->id])->delete($base.'/repair-jobs/'.$this->roleJobA->id)->assertForbidden();
    initializeTestTenant($this->roleTenant);
    $own = $this->roleJobA->fresh();
    expect($own->status)->toBe('in_progress')->and($own->technician_notes)->toBe('Synthetic repair started')->and($own->completed_at)->toBeNull()
        ->and((int) $own->technician_id)->toBe($this->roleTechA->id)->and($own->device)->toBe('Synthetic device Alpha')->and($own->estimated_cost)->toBe('50.00')->and($own->final_cost)->toBeNull()
        ->and($this->roleJobB->fresh()->status)->toBe('pending');
});

test('two technicians cannot access checkout stock quotations forecasts or manager operations', function (): void {
    $base = 'http://'.$this->roleTenant->domains->first()->domain;
    foreach ([$this->roleTechA, $this->roleTechB] as $tech) {
        $this->actingAs($tech, 'web')->withSession(['tenant_context_id' => $this->roleTenant->id])->get($base.'/settings')->assertOk();
        $this->actingAs($tech, 'web')->withSession(['tenant_context_id' => $this->roleTenant->id])->put($base.'/settings/appearance', ['theme' => 'graphite'])->assertForbidden();
        foreach (['/sales/create', '/sales/offline-catalog', '/products', '/quotations', '/quotations/create', '/analytics/forecast', '/staff', '/repair-jobs/create'] as $path) {
            $this->actingAs($tech, 'web')->withSession(['tenant_context_id' => $this->roleTenant->id])->get($base.$path)->assertForbidden();
        }
        foreach (['/sales', '/sales/offline-sync', '/products/1/stock', '/quotations', '/quotations/1/convert', '/repair-jobs'] as $path) {
            $this->actingAs($tech, 'web')->withSession(['tenant_context_id' => $this->roleTenant->id])->postJson($base.$path, [])->assertForbidden();
        }
    }
});

test('cashier can open checkout and quotes but cannot access repair management or restock', function (): void {
    $base = 'http://'.$this->roleTenant->domains->first()->domain;
    foreach (['/sales/create', '/quotations', '/quotations/create', '/settings'] as $path) {
        $this->actingAs($this->roleCashier, 'web')->withSession(['tenant_context_id' => $this->roleTenant->id])->get($base.$path)->assertOk();
    }
    foreach (['/products', '/repair-jobs', '/staff', '/analytics/forecast'] as $path) {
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

test('repair workflow requires ordered progress and shop administrator handover then becomes read only', function (): void {
    $url = 'http://'.$this->roleTenant->domains->first()->domain.'/repair-jobs/'.$this->roleJobA->id;
    $tech = fn () => $this->actingAs($this->roleTechA, 'web')->withSession(['tenant_context_id' => $this->roleTenant->id]);
    $admin = fn () => $this->actingAs($this->roleManager, 'web')->withSession(['tenant_context_id' => $this->roleTenant->id]);

    foreach (['released', 'completed'] as $status) {
        $tech()->putJson($url, ['status' => $status])->assertUnprocessable()->assertJsonValidationErrors('status');
    }
    $tech()->put($url, ['status' => 'in_progress'])->assertRedirect()->assertSessionHasNoErrors();
    $tech()->putJson($url, ['status' => 'pending'])->assertUnprocessable();
    $tech()->put($url, ['status' => 'released', 'technician_notes' => 'Ready for collection'])->assertRedirect()->assertSessionHasNoErrors();
    initializeTestTenant($this->roleTenant);
    expect($this->roleJobA->fresh()->completed_at)->toBeNull();
    tenancy()->end();
    $tech()->putJson($url, ['status' => 'completed'])->assertUnprocessable();
    $tech()->put($url, ['status' => 'released', 'technician_notes' => 'Waiting for customer'])->assertRedirect()->assertSessionHasNoErrors();
    $admin()->put($url, ['status' => 'completed', 'device' => $this->roleJobA->device])->assertRedirect()->assertSessionHasNoErrors();

    foreach ([$this->roleTechA, $this->roleManager] as $user) {
        $this->actingAs($user, 'web')->withSession(['tenant_context_id' => $this->roleTenant->id])->get($url)->assertOk();
        $this->get($url.'/edit')->assertForbidden();
        $this->putJson($url, ['status' => 'released', 'device' => 'Changed', 'technician_notes' => 'Changed'])->assertForbidden();
        $this->deleteJson($url)->assertForbidden();
    }
    $this->actingAs($this->roleTechB, 'web')->withSession(['tenant_context_id' => $this->roleTenant->id])->getJson($url)->assertForbidden();
    $this->actingAs($this->roleCashier, 'web')->withSession(['tenant_context_id' => $this->roleTenant->id])->getJson($url)->assertForbidden();
    initializeTestTenant($this->roleTenant);
    $job = $this->roleJobA->fresh();
    expect($job->status)->toBe('completed')->and($job->completed_at)->not->toBeNull()->and($job->technician_notes)->toBe('Waiting for customer')->and($job->device)->toBe($this->roleJobA->device);
});

test('administrator cannot skip repair progress or create an already completed repair', function (): void {
    $base = 'http://'.$this->roleTenant->domains->first()->domain.'/repair-jobs';
    $this->actingAs($this->roleManager, 'web')->withSession(['tenant_context_id' => $this->roleTenant->id]);
    foreach (['released', 'completed'] as $status) {
        $this->putJson($base.'/'.$this->roleJobA->id, ['status' => $status, 'device' => $this->roleJobA->device])->assertUnprocessable()->assertJsonValidationErrors('status');
        $this->postJson($base, ['status' => $status, 'device' => 'Synthetic intake', 'new_customer_name' => 'Synthetic customer', 'new_customer_email' => 'synthetic@example.test'])->assertUnprocessable()->assertJsonValidationErrors('status');
    }
});

test('handover timestamp replaces a legacy ready timestamp only on explicit administrator completion', function (): void {
    initializeTestTenant($this->roleTenant);
    $this->roleJobA->update(['status' => 'released', 'completed_at' => '2020-01-01 00:00:00']);
    tenancy()->end();
    $this->actingAs($this->roleManager, 'web')->withSession(['tenant_context_id' => $this->roleTenant->id])
        ->put('http://'.$this->roleTenant->domains->first()->domain.'/repair-jobs/'.$this->roleJobA->id, ['status' => 'completed', 'device' => $this->roleJobA->device])->assertRedirect()->assertSessionHasNoErrors();
    initializeTestTenant($this->roleTenant);
    expect($this->roleJobA->fresh()->completed_at->year)->not->toBe(2020);
});

test('repair update reauthorizes after completion even when request authorization already passed', function (): void {
    initializeTestTenant($this->roleTenant);
    $this->actingAs($this->roleTechA, 'web');
    $request = UpdateRepairJobRequest::create('/repair-jobs/'.$this->roleJobA->id, 'PUT', ['status' => 'released']);
    $request->setUserResolver(fn () => $this->roleTechA);
    $request->setRouteResolver(fn () => (new Route('PUT', '/repair-jobs/{repair_job}', []))->bind($request));
    expect($request->authorize())->toBeTrue();
    $this->roleJobA->update(['status' => 'completed']);

    expect(fn () => app(RepairJobController::class)->update($request, (string) $this->roleJobA->id))
        ->toThrow(AuthorizationException::class);
    expect($this->roleJobA->fresh()->status)->toBe('completed');
});

test('status updates preserve current notes and pickup count ends only after customer collection', function (): void {
    $url = 'http://'.$this->roleTenant->domains->first()->domain.'/repair-jobs/'.$this->roleJobA->id;
    $this->actingAs($this->roleTechA, 'web')->withSession(['tenant_context_id' => $this->roleTenant->id]);
    $this->put($url, ['status' => 'in_progress', 'technician_notes' => 'Started working on the device.'])->assertSessionHasNoErrors();
    $this->put($url, ['status' => 'released'])->assertSessionHasNoErrors();
    initializeTestTenant($this->roleTenant);
    $summary = app(BuildTenantPageSummary::class)->forPage('repairs', $this->roleTechA);
    expect($summary[2]['value'])->toBe('1')
        ->and($this->roleJobA->fresh()->technician_notes)->toBe('Started working on the device.');
    tenancy()->end();
    $this->actingAs($this->roleManager, 'web')->withSession(['tenant_context_id' => $this->roleTenant->id]);
    $this->put($url, ['status' => 'completed', 'device' => $this->roleJobA->device])->assertSessionHasNoErrors();
    initializeTestTenant($this->roleTenant);
    $summary = app(BuildTenantPageSummary::class)->forPage('repairs', $this->roleTechA);
    expect($summary[2]['value'])->toBe('0')
        ->and($this->roleJobA->fresh()->technician_notes)->toBe('Started working on the device.');
});
