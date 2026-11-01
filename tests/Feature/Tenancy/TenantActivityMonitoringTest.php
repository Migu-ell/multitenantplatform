<?php

use App\Actions\Imports\PrepareInventoryImportAction;
use App\Actions\Sales\ProcessRmaClaimAction;
use App\Actions\Sales\RecordSaleAction;
use App\Enums\InventoryImportBatchStatus;
use App\Models\InventoryImportBatch;
use App\Models\Product;
use App\Models\User;
use App\Support\Legal\PolicyDocument;
use App\ValueObjects\Imports\InventoryImportSource;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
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
    expect(DB::connection('central')->table('tenant_activity_logs')
        ->where('route_name', 'app.staff.activate')->where('outcome', 'failed')->count())->toBe(1);
});

test('tenant sign-ins and sign-outs are recorded without passwords or session identifiers', function (): void {
    $suffix = Str::lower(Str::random(6));
    [$tenant] = provisionTestTenant('activity_auth_'.$suffix, 'activity-auth-'.$suffix.'.test');
    $baseUrl = 'http://'.$tenant->domains->first()->domain;
    $this->post($baseUrl.'/login', ['email' => $tenant->email, 'password' => 'password'])
        ->assertRedirect($baseUrl.'/dashboard');
    $this->post($baseUrl.'/logout')->assertRedirect($baseUrl.'/login');
    $logs = DB::connection('central')->table('tenant_activity_logs')->where('tenant_id', $tenant->id)->orderBy('id')->get();
    expect($logs->pluck('action')->all())->toBe(['Signed in', 'Signed out'])
        ->and($logs->pluck('actor_role')->unique()->all())->toBe(['shop_admin'])
        ->and(json_encode($logs))->not->toContain('password', 'session_id');
});

test('handled import errors and claim notes report their actual outcomes without submitted data', function (): void {
    $suffix = Str::lower(Str::random(6));
    [$tenant, $admin] = provisionTestTenant('activity_error_'.$suffix, 'activity-error-'.$suffix.'.test');
    $baseUrl = 'http://'.$tenant->domains->first()->domain;
    initializeTestTenant($tenant);
    $batch = InventoryImportBatch::create([
        'actor_id' => $admin->id, 'adapter' => 'csv', 'adapter_version' => '1',
        'source_sha256' => str_repeat('a', 64), 'idempotency_fingerprint' => str_repeat('b', 64),
        'source_disk' => 'local', 'source_path' => 'private/DO-NOT-STORE',
        'original_filename' => 'DO-NOT-STORE.csv',
    ]);
    $product = Product::create([
        'sku' => 'ACTIVITY-RMA', 'name' => 'Activity warranty item',
        'price' => '100.00', 'cost' => '60.00', 'stock' => 10,
        'low_stock_threshold' => 1, 'tracks_stock' => true, 'is_active' => true,
        'warranty_days' => 30,
    ]);
    $sale = app(RecordSaleAction::class)->execute([
        'payment_method' => 'cash', 'amount_paid' => '100.00',
        'discount' => '0.00', 'discount_type' => 'amount',
        'customer_name' => 'Synthetic Purchaser',
        'cart_items' => [['id' => $product->id, 'quantity' => 1]],
    ], $admin);
    $claim = app(ProcessRmaClaimAction::class)->create([
        'sale_item_id' => $sale->items()->firstOrFail()->id,
        'quantity' => 1, 'reason' => 'Synthetic defect', 'warranty_verified' => true,
        'submission_uuid' => (string) Str::uuid(),
    ], $admin);
    tenancy()->end();

    $this->actingAs($admin, 'web')->withSession(['tenant_context_id' => $tenant->id]);
    $this->post($baseUrl.'/import/'.$batch->id.'/confirm', [
        'batch_version' => 0, 'confirmation_token' => (string) Str::uuid(),
        'duplicate_strategy' => 'fail', 'confirm_import' => '1',
    ])->assertRedirect($baseUrl.'/import/'.$batch->id);
    $this->post($baseUrl.'/rma/'.$claim->id.'/note', ['note' => 'PRIVATE NOTE'])
        ->assertRedirect($baseUrl.'/rma/'.$claim->id);

    $logs = DB::connection('central')->table('tenant_activity_logs')
        ->where('tenant_id', $tenant->id)->orderBy('id')->get();
    expect($logs->pluck('route_name')->all())->toBe(['app.products.import.confirm', 'app.rma.note'])
        ->and($logs->pluck('outcome')->all())->toBe(['failed', 'completed'])
        ->and(json_encode($logs))->not->toContain('DO-NOT-STORE', 'PRIVATE NOTE');
});

test('rolled back tenant model changes do not appear in captured records', function (): void {
    $suffix = Str::lower(Str::random(6));
    [$tenant, $admin] = provisionTestTenant('activity_tx_'.$suffix, 'activity-tx-'.$suffix.'.test');
    initializeTestTenant($tenant);
    $request = request();
    $request->attributes->set('capture_tenant_activity', true);
    $request->attributes->set('tenant_activity_records', []);
    $request->attributes->set('tenant_activity_record_count', 0);

    DB::connection('tenant')->beginTransaction();
    try {
        User::query()->findOrFail($admin->id)->update(['is_active' => false]);
    } finally {
        DB::connection('tenant')->rollBack();
    }
    expect($request->attributes->get('tenant_activity_record_count'))->toBe(0)
        ->and($request->attributes->get('tenant_activity_records'))->toBe([]);

    DB::connection('tenant')->transaction(function () use ($admin): void {
        User::query()->findOrFail($admin->id)->update(['is_active' => false]);
    });
    expect($request->attributes->get('tenant_activity_record_count'))->toBe(1)
        ->and((int) $request->attributes->get('tenant_activity_records')[0]['fields']['is_active']['after'])->toBe(0);
    $request->attributes->set('capture_tenant_activity', false);
    tenancy()->end();
});

test('real inventory confirmation stays queued in activity if worker state changes before response', function (): void {
    $suffix = Str::lower(Str::random(6));
    [$tenant, $admin] = provisionTestTenant('activity_queued_'.$suffix, 'activity-queued-'.$suffix.'.test');
    $baseUrl = 'http://'.$tenant->domains->first()->domain;
    initializeTestTenant($tenant);
    config()->set('imports.inventory.queue.threshold_rows', 1);
    $incoming = 'incoming/'.Str::uuid().'/activity.csv';
    Storage::disk('local')->put($incoming, "sku,name,price,category,cost,opening_stock\nACT-QUEUE-1,Queued one,10.00,Queue,5.00,1\nACT-QUEUE-2,Queued two,11.00,Queue,6.00,1\n");
    $source = new InventoryImportSource(Storage::disk('local')->path($incoming), 'activity.csv', Storage::disk('local')->path(''));
    $batch = app(PrepareInventoryImportAction::class)->execute($source, 'activity.csv', $admin);
    $version = (int) $batch->version;
    tenancy()->end();

    $queueConnection = Mockery::mock(Illuminate\Contracts\Queue\Queue::class);
    $markWorkerFailed = static function () use ($batch): string {
        InventoryImportBatch::query()->whereKey($batch->id)->update(['status' => 'failed']);

        return 'synthetic-job';
    };
    $queueConnection->shouldReceive('pushOn')->zeroOrMoreTimes()->andReturnUsing($markWorkerFailed);
    $queueConnection->shouldReceive('push')->zeroOrMoreTimes()->andReturnUsing($markWorkerFailed);
    Queue::partialMock()->shouldReceive('connection')->once()->andReturn($queueConnection);

    $this->actingAs($admin, 'web')->withSession(['tenant_context_id' => $tenant->id]);
    $this->post($baseUrl.'/import/'.$batch->id.'/confirm', [
        'batch_version' => $version, 'confirmation_token' => (string) Str::uuid(),
        'duplicate_strategy' => 'fail', 'confirm_import' => '1',
    ])->assertRedirect($baseUrl.'/import/'.$batch->id);
    $log = DB::connection('central')->table('tenant_activity_logs')
        ->where('tenant_id', $tenant->id)->where('route_name', 'app.products.import.confirm')->sole();
    expect($log->outcome)->toBe('queued');
    initializeTestTenant($tenant);
    expect(InventoryImportBatch::query()->findOrFail($batch->id)->status)->toBe(InventoryImportBatchStatus::Failed);
    tenancy()->end();
});

test('revoked tenant session does not record completed navigation or writes', function (): void {
    $suffix = Str::lower(Str::random(6));
    [$tenant, $admin] = provisionTestTenant('activity_revoked_'.$suffix, 'activity-revoked-'.$suffix.'.test');
    $baseUrl = 'http://'.$tenant->domains->first()->domain;
    initializeTestTenant($tenant);
    $admin->fresh()->update(['password' => 'Revoked synthetic password 123!']);
    tenancy()->end();

    $this->actingAs($admin, 'web')->withSession(['tenant_context_id' => $tenant->id])
        ->get($baseUrl.'/dashboard')->assertRedirect($baseUrl.'/login');
    $this->actingAs($admin, 'web')->withSession(['tenant_context_id' => $tenant->id])
        ->post($baseUrl.'/products', ['name' => 'MUST-NOT-CREATE'])
        ->assertRedirect($baseUrl.'/login');

    $logs = DB::connection('central')->table('tenant_activity_logs')->where('tenant_id', $tenant->id)
        ->whereIn('route_name', ['app.dashboard', 'app.products.store'])->get();
    expect($logs->where('outcome', 'completed'))->toHaveCount(0);
    initializeTestTenant($tenant);
    expect(Product::query()->count())->toBe(0);
    tenancy()->end();
});

test('terms gate redirects monitored tenant pages and writes without completed activity', function (): void {
    $suffix = Str::lower(Str::random(6));
    [$tenant, $admin] = provisionTestTenant('activity_terms_'.$suffix, 'activity-terms-'.$suffix.'.test');
    $baseUrl = 'http://'.$tenant->domains->first()->domain;
    $directory = sys_get_temp_dir().'/activity-terms-'.bin2hex(random_bytes(8));
    mkdir($directory, 0700);
    try {
        foreach (['terms-of-service.md' => 'Terms and Conditions', 'privacy-policy.md' => 'Privacy Policy'] as $file => $title) {
            file_put_contents($directory.'/'.$file, "# {$title}\n\n**Multi Tenant Platform (MTP)**\n**Effective date:** 2020-01-01\n**Last updated:** 2020-01-01\n**Version:** 1.0\n\nSynthetic evaluation policy.\n");
        }
        app()->instance(PolicyDocument::class, new PolicyDocument($directory));
        config()->set('legal.require_terms_acceptance', true);
        $this->actingAs($admin, 'web')->withSession(['tenant_context_id' => $tenant->id]);

        $this->get($baseUrl.'/dashboard')->assertRedirect($baseUrl.'/legal/accept');
        $this->post($baseUrl.'/products', ['name' => 'MUST-NOT-CREATE'])
            ->assertRedirect($baseUrl.'/legal/accept');
        $logs = DB::connection('central')->table('tenant_activity_logs')->where('tenant_id', $tenant->id)
            ->whereIn('route_name', ['app.dashboard', 'app.products.store'])->get();
        expect($logs->where('outcome', 'completed'))->toHaveCount(0);
        initializeTestTenant($tenant);
        expect(Product::query()->count())->toBe(0);
        tenancy()->end();
    } finally {
        foreach (glob($directory.'/*.md') ?: [] as $file) {
            unlink($file);
        }
        rmdir($directory);
    }
});
