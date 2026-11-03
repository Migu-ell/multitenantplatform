<?php

use App\Actions\Sales\ConvertQuotationAction;
use App\Actions\Sales\CreateQuotationAction;
use App\Http\Controllers\Tenant\RepairCustomerContactController;
use App\Http\Requests\Tenant\UpdateRepairCustomerContactRequest;
use App\Models\Customer;
use App\Models\Product;
use App\Models\RepairJob;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Str;

beforeEach(function (): void {
    $suffix = Str::lower(Str::random(8));
    [$this->tenant, $this->admin] = provisionTestTenant('repair_contact_'.$suffix, 'repair-contact-'.$suffix.'.test');
    $this->base = 'http://'.$this->tenant->domains->first()->domain;

    initializeTestTenant($this->tenant);
    $this->customer = Customer::query()->create([
        'name' => 'Original buyer', 'contact_number' => '09171234567',
        'email' => 'original@example.test', 'address' => 'Old pickup area',
    ]);
    $this->otherCustomer = Customer::query()->create(['name' => 'Other buyer']);
    $this->job = RepairJob::query()->create([
        'customer_id' => $this->customer->id, 'device' => 'Synthetic laptop', 'status' => 'pending',
    ]);
    tenancy()->end();
});

test('shop administrator edits the linked customer contact from a repair job', function (): void {
    $this->actingAs($this->admin, 'web')->withSession(['tenant_context_id' => $this->tenant->id]);

    $this->get($this->base.'/repair-jobs/'.$this->job->id.'/edit')
        ->assertOk()->assertSee('Edit customer contact');
    $url = $this->base.'/repair-jobs/'.$this->job->id.'/customer-contact/'.$this->customer->id;
    $this->get($url.'/edit')->assertOk()->assertSee('Previous quotation and sale names stay as recorded.');
    $this->put($url, [
        'name' => 'Updated buyer', 'contact_number' => '+63 998 765 4321',
        'email' => 'updated@example.test', 'address' => 'New pickup area',
        'customer_id' => $this->otherCustomer->id,
    ])->assertRedirect($this->base.'/repair-jobs/'.$this->job->id.'/edit')->assertSessionHasNoErrors();

    initializeTestTenant($this->tenant);
    expect($this->customer->fresh()->name)->toBe('Updated buyer')
        ->and($this->customer->fresh()->contact_number)->toBe('09987654321')
        ->and($this->customer->fresh()->email)->toBe('updated@example.test')
        ->and($this->customer->fresh()->address)->toBe('New pickup area')
        ->and($this->otherCustomer->fresh()->name)->toBe('Other buyer')
        ->and($this->job->fresh()->customer_id)->toBe($this->customer->id);
});

test('contact edit rejects invalid input and unrelated customer without changing either record', function (): void {
    $this->actingAs($this->admin, 'web')->withSession(['tenant_context_id' => $this->tenant->id]);
    $url = $this->base.'/repair-jobs/'.$this->job->id.'/customer-contact/'.$this->customer->id;

    $this->put($url, [
        'name' => '', 'contact_number' => '123', 'email' => 'not-an-email', 'address' => str_repeat('x', 256),
    ])->assertSessionHasErrors(['name', 'contact_number', 'email', 'address']);
    $this->get($this->base.'/repair-jobs/'.$this->job->id.'/customer-contact/'.$this->otherCustomer->id.'/edit')->assertNotFound();
    $this->put($this->base.'/repair-jobs/'.$this->job->id.'/customer-contact/'.$this->otherCustomer->id, [
        'name' => 'Tampered',
    ])->assertForbidden();

    initializeTestTenant($this->tenant);
    expect($this->customer->fresh()->name)->toBe('Original buyer')
        ->and($this->otherCustomer->fresh()->name)->toBe('Other buyer');
});

test('a repair without a linked customer offers no contact editor', function (): void {
    initializeTestTenant($this->tenant);
    $unlinkedJob = RepairJob::query()->create(['device' => 'Legacy device', 'status' => 'pending']);
    tenancy()->end();

    $this->actingAs($this->admin, 'web')->withSession(['tenant_context_id' => $this->tenant->id]);
    $this->get($this->base.'/repair-jobs/'.$unlinkedJob->id.'/edit')
        ->assertOk()->assertDontSee('Edit customer contact');
    $this->get($this->base.'/repair-jobs/'.$unlinkedJob->id.'/customer-contact/'.$this->customer->id.'/edit')
        ->assertNotFound();
    $this->put($this->base.'/repair-jobs/'.$unlinkedJob->id.'/customer-contact/'.$this->customer->id, [
        'name' => 'Unauthorized change',
    ])->assertForbidden();

    initializeTestTenant($this->tenant);
    expect($this->customer->fresh()->name)->toBe('Original buyer');
});

test('matching customer IDs in different shops remain isolated', function (): void {
    $suffix = Str::lower(Str::random(8));
    [$otherTenant] = provisionTestTenant('repair_contact_other_'.$suffix, 'repair-contact-other-'.$suffix.'.test');
    initializeTestTenant($otherTenant);
    $otherShopCustomer = Customer::query()->create(['name' => 'Other shop original']);
    tenancy()->end();

    expect($otherShopCustomer->id)->toBe($this->customer->id);
    $this->actingAs($this->admin, 'web')->withSession(['tenant_context_id' => $this->tenant->id])
        ->put($this->base.'/repair-jobs/'.$this->job->id.'/customer-contact/'.$this->customer->id, [
            'name' => 'Updated buyer',
        ])->assertRedirect($this->base.'/repair-jobs/'.$this->job->id.'/edit')->assertSessionHasNoErrors();

    initializeTestTenant($this->tenant);
    expect($this->customer->fresh()->name)->toBe('Updated buyer');
    tenancy()->end();
    initializeTestTenant($otherTenant);
    expect($otherShopCustomer->fresh()->name)->toBe('Other shop original');
});

test('technicians and cashiers cannot edit customer contacts through repairs', function (): void {
    initializeTestTenant($this->tenant);
    $technician = User::query()->create([
        'name' => 'Assigned technician', 'username' => 'assigned.tech', 'password' => 'synthetic-password-123',
        'role' => 'technician', 'is_active' => true,
    ]);
    $cashier = User::query()->create([
        'name' => 'Counter cashier', 'username' => 'counter.cashier', 'password' => 'synthetic-password-123',
        'role' => 'cashier', 'is_active' => true,
    ]);
    $this->job->update(['technician_id' => $technician->id]);
    tenancy()->end();

    $url = $this->base.'/repair-jobs/'.$this->job->id.'/customer-contact/'.$this->customer->id;
    foreach ([$technician, $cashier] as $staff) {
        $this->actingAs($staff, 'web')->withSession(['tenant_context_id' => $this->tenant->id]);
        $this->get($url.'/edit')->assertForbidden();
        $this->put($url, ['name' => 'Unauthorized change'])->assertForbidden();
    }

    initializeTestTenant($this->tenant);
    expect($this->customer->fresh()->name)->toBe('Original buyer');
});

test('editing a shared contact leaves saved quotation and sale names unchanged', function (): void {
    initializeTestTenant($this->tenant);
    $product = Product::query()->create([
        'name' => 'Synthetic SSD', 'sku' => 'contact-ssd', 'price' => '100.00', 'stock' => 2,
        'tracks_stock' => true, 'is_active' => true,
    ]);
    $quotation = app(CreateQuotationAction::class)->execute([
        'customer_id' => $this->customer->id, 'cart_items' => [['id' => $product->id, 'quantity' => 1]],
    ], $this->admin);
    $sale = app(ConvertQuotationAction::class)->execute($quotation, ['amount_paid' => '200.00'], $this->admin);
    tenancy()->end();

    $this->actingAs($this->admin, 'web')->withSession(['tenant_context_id' => $this->tenant->id])
        ->put($this->base.'/repair-jobs/'.$this->job->id.'/customer-contact/'.$this->customer->id, [
            'name' => 'Updated buyer', 'contact_number' => '09171234567',
        ])->assertRedirect()->assertSessionHasNoErrors();

    initializeTestTenant($this->tenant);
    expect($this->customer->fresh()->name)->toBe('Updated buyer')
        ->and($quotation->fresh()->customer_id)->toBe($this->customer->id)
        ->and($quotation->fresh()->customer_name)->toBe('Original buyer')
        ->and($sale->fresh()->customer_id)->toBe($this->customer->id)
        ->and($sale->fresh()->purchaser_name)->toBe('Original buyer');
});

test('completed repairs reject linked contact editing and stale bound contact requests', function (): void {
    initializeTestTenant($this->tenant);
    $staleJob = $this->job->fresh();
    $this->job->update(['status' => 'completed']);
    tenancy()->end();
    $this->actingAs($this->admin, 'web')->withSession(['tenant_context_id' => $this->tenant->id]);
    $url = $this->base.'/repair-jobs/'.$this->job->id.'/customer-contact/'.$this->customer->id;
    $this->get($url.'/edit')->assertForbidden();
    $this->putJson($url, ['name' => 'Changed'])->assertForbidden();

    initializeTestTenant($this->tenant);
    $request = Mockery::mock(UpdateRepairCustomerContactRequest::class);
    $request->shouldNotReceive('validated');
    expect(fn () => app(RepairCustomerContactController::class)->update($request, $staleJob, $this->customer))
        ->toThrow(AuthorizationException::class);
    expect($this->customer->fresh()->name)->toBe('Original buyer');
});
