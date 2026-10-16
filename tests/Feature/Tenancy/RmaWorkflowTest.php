<?php

use App\Actions\Sales\ProcessRmaClaimAction;
use App\Actions\Sales\RecordSaleAction;
use App\Models\HistoricalImportBatch;
use App\Models\HistoricalImportRecord;
use App\Models\Product;
use App\Models\RmaClaim;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\StockLog;
use App\Models\User;
use App\Support\Tenancy\DestructiveTenantTestGuard;
use App\Support\Tenancy\MySqlTenantIdentifier;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\Process\Process;

function rmaWorkflowProduct(array $overrides = []): Product
{
    return Product::create(array_merge([
        'sku' => 'RMA-SYNTHETIC', 'name' => 'Synthetic warranty item',
        'price' => '100.00', 'cost' => '60.00', 'stock' => 10,
        'low_stock_threshold' => 1, 'tracks_stock' => true,
        'is_active' => true, 'warranty_days' => 30,
    ], $overrides));
}

function rmaWorkflowSale(Product $product, User $actor, array $overrides = []): Sale
{
    return app(RecordSaleAction::class)->execute(array_merge([
        'payment_method' => 'cash', 'amount_paid' => '200.00',
        'discount' => '20.00', 'discount_type' => 'amount',
        'customer_name' => 'Synthetic Purchaser',
        'cart_items' => [['id' => $product->id, 'quantity' => 2]],
    ], $overrides), $actor);
}

function rmaWorkflowClaim(SaleItem $item, User $actor, int $quantity = 1): RmaClaim
{
    return app(ProcessRmaClaimAction::class)->create([
        'sale_item_id' => $item->id,
        'quantity' => $quantity,
        'reason' => 'Synthetic display failure',
        'warranty_verified' => true,
        'warranty_verification_notes' => 'Synthetic purchase and supplier warranty verified.',
        'submission_uuid' => (string) Str::uuid(),
    ], $actor);
}

function rmaWorkflowApplyStagedMigration($tenant, bool $revert = false): void
{
    $connectionName = 'tenant_migration';
    $originalConnection = config("database.connections.{$connectionName}");
    $originalDefault = DB::getDefaultConnection();
    $connection = $originalConnection;
    unset($connection['url']);
    $connection['database'] = MySqlTenantIdentifier::databaseNameFor($tenant);

    try {
        DB::setDefaultConnection('central');
        DestructiveTenantTestGuard::assertSafe();
        DB::purge($connectionName);
        config()->set("database.connections.{$connectionName}", $connection);
        DB::setDefaultConnection($connectionName);
        $hasIntake = Schema::hasColumn('rma_claims', 'submission_uuid');
        if (($revert && $hasIntake) || (! $revert && ! $hasIntake)) {
            $active = database_path('migrations/tenant/2026_10_10_235205_add_intake_and_release_to_rma_claims_table.php');
            $staged = base_path('storage/app/private/warranty-intake-staging/2026_10_10_235205_add_intake_and_release_to_rma_claims_table.php');
            $migration = require is_file($active) ? $active : $staged;
            if ($revert) {
                $migration->down();
            } else {
                $migration->up();
            }
        }
    } finally {
        DB::setDefaultConnection($originalDefault);
        DB::purge($connectionName);
        config()->set("database.connections.{$connectionName}", $originalConnection);
    }
}

beforeEach(function (): void {
    [$this->rmaTenant, $this->rmaAdmin] = provisionTestTenant('rma-workflow', 'rma-workflow.test');
    rmaWorkflowApplyStagedMigration($this->rmaTenant);
    initializeTestTenant($this->rmaTenant);
});

test('sale keeps purchaser and warranty snapshot and caps a cash refund at the discounted paid amount', function (): void {
    $product = rmaWorkflowProduct();
    $sale = rmaWorkflowSale($product, $this->rmaAdmin);
    $item = $sale->items()->firstOrFail();
    $product->update(['name' => 'Renamed catalog item', 'warranty_days' => 0]);

    expect($sale->purchaser_name)->toBe('Synthetic Purchaser')
        ->and((float) $sale->subtotal)->toBe(200.0)
        ->and((float) $sale->discount_amount)->toBe(20.0)
        ->and((float) $sale->total_amount)->toBe(180.0)
        ->and($item->name)->toBe('Synthetic warranty item')
        ->and($item->warranty_days)->toBe(30)
        ->and($item->warrantyStatus())->toBe('Under warranty');

    $claim = rmaWorkflowClaim($item, $this->rmaAdmin);
    $process = app(ProcessRmaClaimAction::class);
    expect($process->maximumRefundCents($item, 1))->toBe(9000);
    expect(fn () => $process->resolve($claim, [
        'decision' => 'refunded', 'refund_amount' => '90.01',
        'resolution_notes' => 'Synthetic cash handover',
    ], $this->rmaAdmin))->toThrow(ValidationException::class);
    expect($claim->fresh()->status)->toBe('pending');

    $process->resolve($claim, [
        'decision' => 'refunded', 'refund_amount' => '90.00',
        'resolution_notes' => 'Synthetic cash handover',
    ], $this->rmaAdmin);
    expect($claim->fresh()->status)->toBe('refunded')
        ->and((float) $claim->fresh()->refund_amount)->toBe(90.0)
        ->and($sale->fresh()->total_amount)->toBe('180.00')
        ->and($item->fresh()->line_total)->toBe('200.00');

    expect(fn () => $process->resolve($claim, [
        'decision' => 'refunded', 'refund_amount' => '90.00',
        'resolution_notes' => 'Repeat cash handover',
    ], $this->rmaAdmin))->toThrow(ValidationException::class);
    expect(RmaClaim::count())->toBe(1)
        ->and((float) $claim->fresh()->refund_amount)->toBe(90.0);
});

test('a negative legacy discount is treated as a recorded surcharge when capping a refund', function (): void {
    $sale = rmaWorkflowSale(rmaWorkflowProduct(), $this->rmaAdmin);
    $item = $sale->items()->firstOrFail();
    DB::connection('tenant')->table('sales')->where('id', $sale->id)->update([
        'discount_amount' => '-10.00',
        'labor_amount' => '20.00',
        'vat_amount' => '23.00',
        'total_amount' => '253.00',
        'amount_paid' => '253.00',
    ]);
    $sale = $sale->fresh();
    $item->setRelation('sale', $sale);
    $claim = rmaWorkflowClaim($item, $this->rmaAdmin);
    $process = app(ProcessRmaClaimAction::class);

    expect($process->maximumRefundCents($item, 1))->toBe(11550)
        ->and($sale->discount_amount)->toBe('-10.00');
    $base = 'http://'.$this->rmaTenant->domains->first()->domain;
    tenancy()->end();
    $this->actingAs($this->rmaAdmin, 'web')
        ->withSession(['tenant_context_id' => $this->rmaTenant->id])
        ->get($base.'/rma/'.$claim->id)
        ->assertOk()->assertSeeText('115.50');
    initializeTestTenant($this->rmaTenant);

    expect(fn () => $process->resolve($claim, [
        'decision' => 'refunded', 'refund_amount' => '115.51',
        'resolution_notes' => 'Above actual paid goods share',
    ], $this->rmaAdmin))->toThrow(ValidationException::class);
    $process->resolve($claim, [
        'decision' => 'refunded', 'refund_amount' => '115.50',
        'resolution_notes' => 'Actual paid goods share',
    ], $this->rmaAdmin);
    expect($claim->fresh()->refund_amount)->toBe('115.50')
        ->and($sale->fresh()->discount_amount)->toBe('-10.00');
});

test('replacement removes exactly the claimed units and records one attributed stock movement', function (): void {
    $sold = rmaWorkflowProduct();
    $replacement = rmaWorkflowProduct([
        'sku' => 'RMA-REPLACEMENT', 'name' => 'Synthetic replacement item', 'stock' => 5,
    ]);
    $item = rmaWorkflowSale($sold, $this->rmaAdmin)->items()->firstOrFail();
    $claim = rmaWorkflowClaim($item, $this->rmaAdmin, 2);

    app(ProcessRmaClaimAction::class)->resolve($claim, [
        'decision' => 'replaced', 'replacement_product_id' => $replacement->id,
        'resolution_notes' => 'Synthetic replacement issued',
    ], $this->rmaAdmin);

    $log = StockLog::where('product_id', $replacement->id)
        ->where('action_type', 'warranty_replacement')->sole();
    expect((int) $replacement->fresh()->stock)->toBe(3)
        ->and($log->old_stock)->toBe(5)
        ->and($log->new_stock)->toBe(3)
        ->and($log->qty_changed)->toBe(-2)
        ->and($log->action_by)->toBe($this->rmaAdmin->id)
        ->and($claim->fresh()->replacement_name)->toBe('Synthetic replacement item');

    expect(fn () => app(ProcessRmaClaimAction::class)->resolve($claim, [
        'decision' => 'replaced', 'replacement_product_id' => $replacement->id,
        'resolution_notes' => 'Repeat replacement',
    ], $this->rmaAdmin))->toThrow(ValidationException::class);
    expect((int) $replacement->fresh()->stock)->toBe(3)
        ->and(StockLog::where('action_type', 'warranty_replacement')->count())->toBe(1);
});

test('manufacturer review can finish after a customer replacement without changing stock again', function (): void {
    $sold = rmaWorkflowProduct();
    $replacement = rmaWorkflowProduct(['sku' => 'RMA-MANUFACTURER-REPLACEMENT', 'stock' => 5]);
    $claim = rmaWorkflowClaim(rmaWorkflowSale($sold, $this->rmaAdmin)->items()->firstOrFail(), $this->rmaAdmin);
    $process = app(ProcessRmaClaimAction::class);

    expect($claim->manufacturer_status)->toBe('not_sent');
    $process->recordManufacturerReview($claim, [
        'manufacturer_status' => 'awaiting_review',
        'manufacturer_name' => 'Synthetic supplier',
        'manufacturer_reference' => 'SUP-123',
        'manufacturer_notes' => 'Submitted for supplier review',
    ], $this->rmaAdmin);
    expect($claim->fresh()->status)->toBe('pending')
        ->and($claim->fresh()->manufacturer_status)->toBe('awaiting_review')
        ->and($claim->fresh()->manufacturer_sent_at)->not->toBeNull();

    $process->resolve($claim, [
        'decision' => 'replaced', 'replacement_product_id' => $replacement->id,
        'resolution_notes' => 'Customer received replacement before supplier decision',
    ], $this->rmaAdmin);
    $process->recordManufacturerReview($claim, [
        'manufacturer_status' => 'approved',
        'manufacturer_name' => 'Synthetic supplier',
        'manufacturer_reference' => 'SUP-123',
        'manufacturer_notes' => 'Supplier approved follow-up',
    ], $this->rmaAdmin);

    $recorded = $claim->fresh();
    expect($recorded->status)->toBe('replaced')
        ->and($recorded->manufacturer_status)->toBe('approved')
        ->and($recorded->manufacturer_decided_at)->not->toBeNull()
        ->and((int) $replacement->fresh()->stock)->toBe(4)
        ->and(StockLog::where('action_type', 'warranty_replacement')->count())->toBe(1);

    expect(fn () => $process->recordManufacturerReview($claim, [
        'manufacturer_status' => 'rejected', 'manufacturer_name' => 'Synthetic supplier',
    ], $this->rmaAdmin))->toThrow(ValidationException::class);
    expect((int) $replacement->fresh()->stock)->toBe(4);
});

test('only the shop manager can record a staged manufacturer review on its tenant claim', function (): void {
    $claim = rmaWorkflowClaim(rmaWorkflowSale(rmaWorkflowProduct(), $this->rmaAdmin)->items()->firstOrFail(), $this->rmaAdmin);
    $cashier = User::create([
        'name' => 'Synthetic review cashier', 'email' => 'rma-review-cashier@test.invalid',
        'password' => 'password', 'role' => 'cashier', 'is_active' => true,
    ]);
    $process = app(ProcessRmaClaimAction::class);
    $approved = ['manufacturer_status' => 'approved', 'manufacturer_name' => 'Synthetic supplier'];
    expect(fn () => $process->recordManufacturerReview($claim, $approved, $this->rmaAdmin))->toThrow(ValidationException::class)
        ->and(fn () => $process->recordManufacturerReview($claim, [
            'manufacturer_status' => 'awaiting_review', 'manufacturer_name' => 'Synthetic supplier',
        ], $cashier))->toThrow(AuthorizationException::class);

    tenancy()->end();
    [$otherTenant, $otherAdmin] = provisionTestTenant('rma-manufacturer-other', 'rma-manufacturer-other.test');
    initializeTestTenant($otherTenant);
    expect(fn () => $process->recordManufacturerReview($claim, [
        'manufacturer_status' => 'awaiting_review', 'manufacturer_name' => 'Synthetic supplier',
    ], $otherAdmin))->toThrow(AuthorizationException::class);
    initializeTestTenant($this->rmaTenant);
    expect($claim->fresh()->manufacturer_status)->toBe('not_sent');
});

test('manufacturer form validates the stage and displays review separately from customer outcome', function (): void {
    $claim = rmaWorkflowClaim(rmaWorkflowSale(rmaWorkflowProduct(), $this->rmaAdmin)->items()->firstOrFail(), $this->rmaAdmin);
    $base = 'http://'.$this->rmaTenant->domains->first()->domain;
    tenancy()->end();

    $this->actingAs($this->rmaAdmin, 'web')
        ->withSession(['tenant_context_id' => $this->rmaTenant->id])
        ->get($base.'/rma/'.$claim->id)
        ->assertOk()
        ->assertSeeText('Manufacturer review')
        ->assertSeeText('Customer outcome')
        ->assertSeeText('Not sent');
    $this->post($base.'/rma/'.$claim->id.'/manufacturer', [
        'manufacturer_status' => 'approved', 'manufacturer_name' => 'Synthetic supplier',
    ])->assertSessionHasErrors('manufacturer_status');
    initializeTestTenant($this->rmaTenant);
    expect($claim->fresh()->manufacturer_status)->toBe('not_sent');
    tenancy()->end();

    $this->post($base.'/rma/'.$claim->id.'/manufacturer', [
        'manufacturer_status' => 'awaiting_review', 'manufacturer_name' => 'Synthetic supplier',
        'manufacturer_reference' => 'SUP-123',
    ])->assertRedirect($base.'/rma/'.$claim->id);
    initializeTestTenant($this->rmaTenant);
    expect($claim->fresh()->manufacturer_status)->toBe('awaiting_review')
        ->and($claim->fresh()->manufacturer_reference)->toBe('SUP-123');
});

test('pending and resolved claims reserve units while rejection releases the reservation', function (): void {
    $item = rmaWorkflowSale(rmaWorkflowProduct(), $this->rmaAdmin)->items()->firstOrFail();
    $first = rmaWorkflowClaim($item, $this->rmaAdmin);
    expect(fn () => rmaWorkflowClaim($item, $this->rmaAdmin, 2))->toThrow(ValidationException::class);

    app(ProcessRmaClaimAction::class)->resolve($first, [
        'decision' => 'rejected', 'resolution_notes' => 'Synthetic inspection found no defect',
    ], $this->rmaAdmin);
    $second = rmaWorkflowClaim($item, $this->rmaAdmin, 2);
    expect($second->quantity)->toBe(2);
    app(ProcessRmaClaimAction::class)->resolve($second, [
        'decision' => 'refunded', 'refund_amount' => '180.00',
        'resolution_notes' => 'Synthetic full refund',
    ], $this->rmaAdmin);
    expect(fn () => rmaWorkflowClaim($item, $this->rmaAdmin))->toThrow(ValidationException::class);
});

test('shop verification permits old and unknown warranty snapshots without inferring eligibility', function (): void {
    $item = rmaWorkflowSale(rmaWorkflowProduct(), $this->rmaAdmin)->items()->firstOrFail();
    expect(fn () => app(ProcessRmaClaimAction::class)->create([
        'sale_item_id' => $item->id, 'quantity' => 1, 'reason' => 'Unverified request',
    ], $this->rmaAdmin))->toThrow(ValidationException::class);
    foreach ([0, null, 1] as $warrantyDays) {
        DB::connection('tenant')->table('sale_items')->where('id', $item->id)
            ->update(['warranty_days' => $warrantyDays]);
        $claim = rmaWorkflowClaim($item, $this->rmaAdmin);
        expect($claim->status)->toBe('pending');
        app(ProcessRmaClaimAction::class)->resolve($claim, [
            'decision' => 'rejected', 'resolution_notes' => 'Synthetic capacity release',
        ], $this->rmaAdmin);
    }
    DB::connection('tenant')->table('sales')->where('id', $item->sale_id)
        ->update(['occurred_at' => now()->subDays(5)]);
    expect(rmaWorkflowClaim($item, $this->rmaAdmin)->status)->toBe('pending');
});

test('archived or deleted catalog product does not erase the sale warranty snapshot', function (): void {
    $product = rmaWorkflowProduct();
    $sale = rmaWorkflowSale($product, $this->rmaAdmin);
    $item = $sale->items()->firstOrFail();
    $product->update(['is_active' => false]);
    expect($item->fresh()->warrantyStatus())->toBe('Under warranty');

    DB::connection('tenant')->table('products')->where('id', $product->id)->delete();
    $item = $item->fresh();
    expect($item->product_id)->toBeNull()
        ->and($item->name)->toBe('Synthetic warranty item')
        ->and($item->warranty_days)->toBe(30)
        ->and($item->warrantyStatus())->toBe('Under warranty')
        ->and($sale->fresh())->not->toBeNull();
    expect(rmaWorkflowClaim($item, $this->rmaAdmin)->status)->toBe('pending');
});

test('only the shop manager can file or resolve claims and a loaded claim cannot cross tenants', function (): void {
    $item = rmaWorkflowSale(rmaWorkflowProduct(), $this->rmaAdmin)->items()->firstOrFail();
    $cashier = User::create([
        'name' => 'Synthetic RMA cashier', 'email' => 'rma-cashier@test.invalid',
        'password' => 'password', 'role' => 'cashier', 'is_active' => true,
    ]);
    expect(fn () => rmaWorkflowClaim($item, $cashier))->toThrow(AuthorizationException::class);
    $claim = rmaWorkflowClaim($item, $this->rmaAdmin);
    expect(fn () => app(ProcessRmaClaimAction::class)->resolve($claim, [
        'decision' => 'rejected', 'resolution_notes' => 'Unauthorized',
    ], $cashier))->toThrow(AuthorizationException::class);

    tenancy()->end();
    [$otherTenant, $otherAdmin] = provisionTestTenant('rma-other', 'rma-other.test');
    initializeTestTenant($otherTenant);
    expect(fn () => app(ProcessRmaClaimAction::class)->resolve($claim, [
        'decision' => 'rejected', 'resolution_notes' => 'Cross-tenant attempt',
    ], $otherAdmin))->toThrow(AuthorizationException::class);
    initializeTestTenant($this->rmaTenant);
    expect($claim->fresh()->status)->toBe('pending');
});

test('manager sees claims queue without a receipt feed and can look up exact order or legacy number', function (): void {
    $sale = rmaWorkflowSale(rmaWorkflowProduct(), $this->rmaAdmin);
    $orderReference = $sale->order_reference;
    $claim = rmaWorkflowClaim($sale->items()->firstOrFail(), $this->rmaAdmin);
    $base = 'http://'.$this->rmaTenant->domains->first()->domain;
    $cashier = User::create([
        'name' => 'Synthetic cashier', 'email' => 'rma-http-cashier@test.invalid',
        'password' => 'password', 'role' => 'cashier', 'is_active' => true,
    ]);
    tenancy()->end();

    $this->actingAs($this->rmaAdmin, 'web')
        ->withSession(['tenant_context_id' => $this->rmaTenant->id])
        ->get($base.'/rma')
        ->assertOk()->assertSeeText('Claim #'.$claim->id)
        ->assertDontSeeText('Receipt #'.$sale->id);
    foreach ([(string) $sale->id, $orderReference] as $term) {
        $this->actingAs($this->rmaAdmin, 'web')
            ->withSession(['tenant_context_id' => $this->rmaTenant->id])
            ->get($base.'/rma?q='.rawurlencode($term))
            ->assertOk()->assertSeeText('Receipt #'.$sale->id);
    }
    $this->get($base.'/rma?q=Synthetic%20Purchaser')
        ->assertOk()->assertDontSeeText('Receipt #'.$sale->id);
    $this->get($base.'/rma?claim_q='.rawurlencode($orderReference))
        ->assertOk()->assertSeeText('Claim #'.$claim->id);
    $this->actingAs($cashier, 'web')
        ->withSession(['tenant_context_id' => $this->rmaTenant->id])
        ->get($base.'/rma')->assertForbidden();
});

test('claim form requires an explicit shop warranty check', function (): void {
    $item = rmaWorkflowSale(rmaWorkflowProduct(['warranty_days' => 0]), $this->rmaAdmin)->items()->firstOrFail();
    $base = 'http://'.$this->rmaTenant->domains->first()->domain;
    tenancy()->end();
    $this->actingAs($this->rmaAdmin, 'web')
        ->withSession(['tenant_context_id' => $this->rmaTenant->id])
        ->post($base.'/rma', [
            'sale_item_id' => $item->id, 'quantity' => 1, 'reason' => 'Synthetic manual verification',
        ])->assertSessionHasErrors('warranty_verified');
    initializeTestTenant($this->rmaTenant);
    expect(RmaClaim::count())->toBe(0);
    tenancy()->end();

    $this->post($base.'/rma', [
        'sale_item_id' => $item->id, 'quantity' => 1, 'reason' => 'Synthetic manual verification',
        'warranty_verified' => '1',
        'warranty_verification_notes' => 'Synthetic receipt and supplier policy checked.',
        'submission_uuid' => (string) Str::uuid(),
    ])->assertRedirect();
    initializeTestTenant($this->rmaTenant);
    expect(RmaClaim::count())->toBe(1);
});

test('sales refund summary is scoped to the receipts the cashier can see', function (): void {
    $product = rmaWorkflowProduct();
    $cashier = User::create(['name' => 'Refund cashier', 'email' => 'refund-cashier@test.invalid', 'password' => 'password', 'role' => 'cashier', 'is_active' => true]);
    $adminSale = rmaWorkflowSale($product, $this->rmaAdmin);
    $cashierSale = rmaWorkflowSale($product, $cashier);
    $process = app(ProcessRmaClaimAction::class);
    foreach ([[$adminSale, '50.00'], [$cashierSale, '90.00']] as [$sale, $amount]) {
        $claim = rmaWorkflowClaim($sale->items()->firstOrFail(), $this->rmaAdmin);
        $process->resolve($claim, ['decision' => 'refunded', 'refund_amount' => $amount, 'resolution_notes' => 'Synthetic refund'], $this->rmaAdmin);
    }
    $base = 'http://'.$this->rmaTenant->domains->first()->domain;
    tenancy()->end();
    $this->actingAs($this->rmaAdmin, 'web')->withSession(['tenant_context_id' => $this->rmaTenant->id])
        ->get($base.'/sales')->assertOk()
        ->assertViewHas('salesRefundAmount', fn ($amount) => (float) $amount === 140.0)
        ->assertSeeText('Sales less refunds:');
    $this->actingAs($cashier, 'web')->withSession(['tenant_context_id' => $this->rmaTenant->id])
        ->get($base.'/sales')->assertOk()
        ->assertViewHas('salesRefundAmount', fn ($amount) => (float) $amount === 90.0)
        ->assertViewHas('salesTotalAmount', fn ($amount) => (float) $amount === 180.0);
});

test('claim intake keeps verification evidence and optional claimant details immutable', function (): void {
    $item = rmaWorkflowSale(rmaWorkflowProduct(), $this->rmaAdmin)->items()->firstOrFail();
    $claim = app(ProcessRmaClaimAction::class)->create([
        'sale_item_id' => $item->id, 'quantity' => 1,
        'reason' => '  Screen flickers  ', 'warranty_verified' => true,
        'warranty_verification_notes' => '  Original purchase and supplier terms checked  ',
        'claimant_name' => '  Synthetic Claimant  ', 'claimant_contact' => '  09170000000  ',
        'serial_number' => '  SN-001  ', 'intake_notes' => '  Unit received for inspection  ',
        'submission_uuid' => (string) Str::uuid(),
    ], $this->rmaAdmin);

    expect($claim->status)->toBe('pending')
        ->and($claim->reason)->toBe('Screen flickers')
        ->and($claim->claimant_name)->toBe('Synthetic Claimant')
        ->and($claim->claimant_contact)->toBe('09170000000')
        ->and($claim->serial_number)->toBe('SN-001')
        ->and($claim->intake_notes)->toBe('Unit received for inspection')
        ->and($claim->warranty_verification_notes)->toBe('Original purchase and supplier terms checked')
        ->and($claim->warranty_verified_at)->not->toBeNull()
        ->and($claim->creator->id)->toBe($this->rmaAdmin->id)
        ->and($claim->toArray())->not->toHaveKey('submission_payload_hash');
    expect(fn () => $claim->update(['claimant_contact' => 'changed']))->toThrow(LogicException::class);
    expect(fn () => $claim->fresh()->update(['warranty_verification_notes' => 'changed']))->toThrow(LogicException::class);

    $legacy = RmaClaim::create([
        'sale_item_id' => $item->id, 'created_by' => $this->rmaAdmin->id,
        'quantity' => 1, 'reason' => 'Synthetic legacy claim', 'status' => 'pending',
    ]);
    expect($legacy->fresh()->warranty_verification_notes)->toBeNull()
        ->and($legacy->fresh()->warranty_verified_at)->toBeNull()
        ->and($legacy->fresh()->submission_uuid)->toBeNull();
    expect(fn () => rmaWorkflowApplyStagedMigration($this->rmaTenant, true))->toThrow(RuntimeException::class);
    expect($claim->fresh()->warranty_verification_notes)->toBe('Original purchase and supplier terms checked');
});

test('claim submission replays the same normalized intake and rejects changed details or actor', function (): void {
    $item = rmaWorkflowSale(rmaWorkflowProduct(), $this->rmaAdmin)->items()->firstOrFail();
    $process = app(ProcessRmaClaimAction::class);
    $payload = [
        'sale_item_id' => $item->id, 'quantity' => 2, 'reason' => '  Synthetic failure  ',
        'warranty_verified' => true, 'warranty_verification_notes' => '  Receipt and supplier terms checked  ',
        'claimant_name' => '  Synthetic Customer  ', 'submission_uuid' => (string) Str::uuid(),
    ];
    $first = $process->create($payload, $this->rmaAdmin);
    $replayed = $process->create(array_replace($payload, [
        'reason' => 'Synthetic failure', 'warranty_verification_notes' => 'Receipt and supplier terms checked',
        'claimant_name' => 'Synthetic Customer',
    ]), $this->rmaAdmin);
    expect($replayed->id)->toBe($first->id)->and(RmaClaim::count())->toBe(1);

    expect(fn () => $process->create(array_replace($payload, ['reason' => 'Different failure']), $this->rmaAdmin))
        ->toThrow(ConflictHttpException::class);
    $otherManager = User::create([
        'name' => 'Other manager', 'email' => 'other-rma-manager@test.invalid',
        'password' => 'password', 'role' => 'shop_admin', 'is_active' => true,
    ]);
    expect(fn () => $process->create($payload, $otherManager))->toThrow(ConflictHttpException::class);
    expect(RmaClaim::count())->toBe(1);

    $base = 'http://'.$this->rmaTenant->domains->first()->domain;
    tenancy()->end();
    $this->actingAs($this->rmaAdmin, 'web')->withSession(['tenant_context_id' => $this->rmaTenant->id])
        ->post($base.'/rma', array_replace($payload, ['warranty_verified' => '1']))
        ->assertRedirect($base.'/rma/'.$first->id);
    $this->post($base.'/rma', array_replace($payload, [
        'reason' => 'Different failure', 'warranty_verified' => '1',
    ]))->assertConflict();
    initializeTestTenant($this->rmaTenant);
    expect(RmaClaim::count())->toBe(1);
});

test('claim form requires verification notes and a serial number represents one unit', function (): void {
    $item = rmaWorkflowSale(rmaWorkflowProduct(), $this->rmaAdmin)->items()->firstOrFail();
    $base = 'http://'.$this->rmaTenant->domains->first()->domain;
    tenancy()->end();
    $payload = [
        'sale_item_id' => $item->id, 'quantity' => 1, 'reason' => 'Synthetic issue',
        'warranty_verified' => '1', 'submission_uuid' => (string) Str::uuid(),
    ];
    $this->actingAs($this->rmaAdmin, 'web')->withSession(['tenant_context_id' => $this->rmaTenant->id])
        ->post($base.'/rma', $payload)->assertSessionHasErrors('warranty_verification_notes');
    $this->post($base.'/rma', array_replace($payload, [
        'warranty_verification_notes' => '   ',
    ]))->assertSessionHasErrors('warranty_verification_notes');
    $withoutUuid = $payload;
    unset($withoutUuid['submission_uuid']);
    $this->post($base.'/rma', array_replace($withoutUuid, [
        'warranty_verification_notes' => 'Synthetic purchase and supplier check',
    ]))->assertSessionHasErrors('submission_uuid');
    $this->post($base.'/rma', array_replace($payload, [
        'quantity' => 2, 'serial_number' => 'SN-001',
        'warranty_verification_notes' => 'Synthetic purchase and supplier check',
    ]))->assertSessionHasErrors('quantity');
    initializeTestTenant($this->rmaTenant);
    expect(RmaClaim::count())->toBe(0);
});

test('imported receipt search uses exact source identity even when a native receipt ID collides', function (): void {
    $product = rmaWorkflowProduct();
    $native = rmaWorkflowSale($product, $this->rmaAdmin);
    $imported = rmaWorkflowSale($product, $this->rmaAdmin);
    $batch = HistoricalImportBatch::create([
        'actor_id' => $this->rmaAdmin->id, 'kind' => 'sales', 'format' => 'csv',
        'source_system' => 'synthetic-pos', 'timezone' => 'Asia/Manila',
        'status' => 'completed', 'source_sha256' => str_repeat('a', 64),
    ]);
    HistoricalImportRecord::create([
        'batch_id' => $batch->id, 'kind' => 'sales', 'source_system' => 'synthetic-pos',
        'source_id' => (string) $native->id, 'payload_sha256' => str_repeat('b', 64),
        'target_id' => $imported->id,
    ]);
    $base = 'http://'.$this->rmaTenant->domains->first()->domain;
    tenancy()->end();

    $this->actingAs($this->rmaAdmin, 'web')->withSession(['tenant_context_id' => $this->rmaTenant->id])
        ->get($base.'/rma?q='.$native->id)
        ->assertOk()->assertSeeText('Receipt #'.$native->id)->assertDontSeeText('Receipt #'.$imported->id);
    $this->get($base.'/rma?receipt_scope=imported&source_system=synthetic-pos&q='.$native->id)
        ->assertOk()->assertSeeText('Receipt #'.$imported->id)->assertDontSeeText('Receipt #'.$native->id)
        ->assertViewHas('importedSalesSources', fn ($sources) => $sources->contains('synthetic-pos'));
    $this->get($base.'/rma?receipt_scope=imported&q='.$native->id)
        ->assertSessionHasErrors('source_system');
});

test('replacement handover is manager-only and idempotent without new stock or refund effects', function (): void {
    $sold = rmaWorkflowProduct();
    $replacement = rmaWorkflowProduct(['sku' => 'RMA-HANDOVER', 'stock' => 5]);
    $item = rmaWorkflowSale($sold, $this->rmaAdmin)->items()->firstOrFail();
    $claim = rmaWorkflowClaim($item, $this->rmaAdmin);
    $process = app(ProcessRmaClaimAction::class);
    expect(fn () => $process->release($claim, $this->rmaAdmin))->toThrow(ValidationException::class);
    $process->resolve($claim, [
        'decision' => 'replaced', 'replacement_product_id' => $replacement->id,
        'resolution_notes' => 'Replacement held for collection',
    ], $this->rmaAdmin);
    $stockAfterResolution = $replacement->fresh()->stock;
    $first = $process->release($claim, $this->rmaAdmin);
    $second = $process->release($claim, $this->rmaAdmin);
    expect($first->released_at)->not->toBeNull()
        ->and($second->released_at->equalTo($first->released_at))->toBeTrue()
        ->and($second->released_by)->toBe($this->rmaAdmin->id)
        ->and($second->releaser->id)->toBe($this->rmaAdmin->id)
        ->and($replacement->fresh()->stock)->toBe($stockAfterResolution)
        ->and(StockLog::where('action_type', 'warranty_replacement')->count())->toBe(1)
        ->and((float) $claim->fresh()->refund_amount)->toBe(0.0);
    expect(fn () => $claim->fresh()->update(['released_at' => now()->addDay(), 'released_by' => $this->rmaAdmin->id]))
        ->toThrow(LogicException::class);

    $refunded = rmaWorkflowClaim($item, $this->rmaAdmin);
    $process->resolve($refunded, [
        'decision' => 'refunded', 'refund_amount' => '90.00',
        'resolution_notes' => 'Synthetic cash refund',
    ], $this->rmaAdmin);
    expect(fn () => $process->release($refunded, $this->rmaAdmin))->toThrow(ValidationException::class)
        ->and($refunded->fresh()->refund_amount)->toBe('90.00');

    $cashier = User::create([
        'name' => 'Handover cashier', 'email' => 'handover-cashier@test.invalid',
        'password' => 'password', 'role' => 'cashier', 'is_active' => true,
    ]);
    expect(fn () => $process->release($claim, $cashier))->toThrow(AuthorizationException::class);
    $base = 'http://'.$this->rmaTenant->domains->first()->domain;
    tenancy()->end();
    $this->actingAs($this->rmaAdmin, 'web')->withSession(['tenant_context_id' => $this->rmaTenant->id])
        ->post($base.'/rma/'.$claim->id.'/release')->assertRedirect($base.'/rma/'.$claim->id);
    $this->actingAs($cashier, 'web')->withSession(['tenant_context_id' => $this->rmaTenant->id])
        ->post($base.'/rma/'.$claim->id.'/release')->assertForbidden();
    initializeTestTenant($this->rmaTenant);
    expect($replacement->fresh()->stock)->toBe($stockAfterResolution)
        ->and(StockLog::where('action_type', 'warranty_replacement')->count())->toBe(1);
    tenancy()->end();
    [$otherTenant, $otherManager] = provisionTestTenant('rma-release-other', 'rma-release-other.test');
    initializeTestTenant($otherTenant);
    expect(fn () => $process->release($claim, $otherManager))->toThrow(AuthorizationException::class);
    initializeTestTenant($this->rmaTenant);
});

test('old tenant schema still files linked claims and refuses collection until intake rollout', function (): void {
    tenancy()->end();
    $suffix = Str::lower(Str::random(8));
    [$legacyTenant, $legacyManager] = provisionTestTenant('rma-legacy-'.$suffix, 'rma-legacy-'.$suffix.'.test');
    initializeTestTenant($legacyTenant);
    rmaWorkflowApplyStagedMigration($legacyTenant);
    rmaWorkflowApplyStagedMigration($legacyTenant, true);
    expect(RmaClaim::intakeReady())->toBeFalse();
    $item = rmaWorkflowSale(rmaWorkflowProduct(), $legacyManager)->items()->firstOrFail();
    $process = app(ProcessRmaClaimAction::class);
    $claim = $process->create([
        'sale_item_id' => $item->id, 'quantity' => 1,
        'reason' => 'Legacy form issue', 'warranty_verified' => true,
    ], $legacyManager);
    expect($claim->status)->toBe('pending');
    expect(fn () => $process->release($claim, $legacyManager))->toThrow(ConflictHttpException::class);

    $base = 'http://'.$legacyTenant->domains->first()->domain;
    tenancy()->end();
    $this->actingAs($legacyManager, 'web')->withSession(['tenant_context_id' => $legacyTenant->id])
        ->get($base.'/rma')->assertOk()->assertViewHas('intakeEnabled', false);
    $this->post($base.'/rma', [
        'sale_item_id' => $item->id, 'quantity' => 1,
        'reason' => 'Legacy second issue', 'warranty_verified' => '1',
    ])->assertRedirect();
    $this->post($base.'/rma', [
        'sale_item_id' => $item->id, 'quantity' => 1,
        'reason' => 'Stale new form', 'warranty_verified' => '1',
        'warranty_verification_notes' => 'Would be lost', 'submission_uuid' => (string) Str::uuid(),
    ])->assertConflict();
    initializeTestTenant($legacyTenant);
    expect(RmaClaim::count())->toBe(2);
});

test('two independent mysql processes replay one claim for the same submission UUID', function (): void {
    $centralDatabase = (string) config('database.connections.central.database');
    $tenantDatabase = MySqlTenantIdentifier::databaseNameFor($this->rmaTenant);
    expect(config('database.connections.tenant_template.driver'))->toBe('mysql')
        ->and(app()->environment('testing'))->toBeTrue()
        ->and($centralDatabase)->not->toBe('')
        ->and($tenantDatabase)->not->toBe($centralDatabase);

    // Independent workers cannot see an enclosing central test transaction.
    if (DB::connection('central')->getPdo()->inTransaction()) {
        DB::connection('central')->commit();
    }
    $item = rmaWorkflowSale(rmaWorkflowProduct(), $this->rmaAdmin)->items()->firstOrFail();
    tenancy()->end();

    $directory = storage_path('framework/testing/rma-race-'.Str::random(12));
    mkdir($directory, 0777, true);
    $gate = $directory.'/go';
    $submissionUuid = (string) Str::uuid();
    $worker = base_path('tests/Support/ConcurrentRmaSubmissionWorker.php');
    $processes = [];

    try {
        foreach ([1, 2] as $index) {
            $ready = $directory."/ready-{$index}";
            $result = $directory."/result-{$index}.json";
            $process = new Process([
                PHP_BINARY, $worker, $this->rmaTenant->id,
                (string) $this->rmaAdmin->id, (string) $item->id,
                $submissionUuid, $ready, $gate, $result,
            ], base_path(), [
                'APP_ENV' => 'testing',
                'APP_KEY' => (string) config('app.key'),
                'DB_DATABASE' => 'testing',
                'DB_URL' => '',
                'CENTRAL_DB_DATABASE' => 'testing',
                'CENTRAL_DB_URL' => '',
                'TENANCY_DATABASE_PREFIX' => 'testing_',
                'DESTRUCTIVE_TENANCY_TESTS_ALLOWED' => 'true',
                'TENANT_RUNTIME_ACCOUNT_HOST' => '%',
            ], null, 30);
            $process->start();
            $processes[] = compact('process', 'ready', 'result');
        }

        $deadline = microtime(true) + 15;
        while (! collect($processes)->every(fn (array $entry): bool => is_file($entry['ready']))) {
            foreach ($processes as $entry) {
                if (! is_file($entry['ready']) && ! $entry['process']->isRunning()) {
                    $diagnostic = is_file($entry['result'])
                        ? file_get_contents($entry['result'])
                        : $entry['process']->getErrorOutput();
                    $this->fail('Concurrent RMA worker exited before start gate: '.$diagnostic);
                }
            }
            if (microtime(true) >= $deadline) {
                $this->fail('Concurrent RMA workers did not reach the start gate.');
            }

            usleep(10_000);
        }

        touch($gate);
        foreach ($processes as $entry) {
            $entry['process']->wait();
        }
        $results = collect($processes)->map(function (array $entry): array {
            if (! is_file($entry['result'])) {
                $this->fail('Concurrent RMA worker produced no result: '.$entry['process']->getErrorOutput());
            }

            return json_decode(file_get_contents($entry['result']), true, flags: JSON_THROW_ON_ERROR);
        });

        expect($results->where('status', 'success'))->toHaveCount(2)
            ->and($results->where('status', 'error'))->toHaveCount(0)
            ->and($results->pluck('claim_id')->unique())->toHaveCount(1);
        initializeTestTenant($this->rmaTenant);
        expect(RmaClaim::where('submission_uuid', $submissionUuid)->count())->toBe(1)
            ->and(RmaClaim::sole()->quantity)->toBe(2);
    } finally {
        foreach ($processes as $entry) {
            if ($entry['process']->isRunning()) {
                $entry['process']->stop();
            }
        }
        foreach (glob($directory.'/*') ?: [] as $file) {
            unlink($file);
        }
        if (is_dir($directory)) {
            rmdir($directory);
        }
    }
});
