<?php

use App\Models\Product;
use App\Models\StockDelivery;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Carbon;

afterEach(fn () => Carbon::setTestNow());

test('shop review windows are owner controlled and missing dates have separate filters', function (): void {
    Carbon::setTestNow('2026-11-08 04:00:00 UTC');
    [$tenant, $owner] = provisionTestTenant('stock-review', 'stock-review.test');
    [$other, $otherOwner] = provisionTestTenant('stock-review-other', 'stock-review-other.test');
    $tenant->setAttribute('ui_theme', 'evergreen');
    $tenant->save();
    initializeTestTenant($tenant);
    $clerk = User::create(['name' => 'Clerk', 'username' => 'review_clerk', 'password' => 'password', 'role' => 'inventory_clerk', 'is_active' => true]);
    tenancy()->end();
    $base = 'http://stock-review.test';
    $this->actingAs($owner, 'web')->withSession(['tenant_context_id' => $tenant->id]);
    $this->get($base.'/settings')->assertOk()->assertSee('Stock age and expiry');
    $this->put($base.'/settings/stock-review', ['stock_age_days' => 10, 'expiry_warning_days' => 5])
        ->assertSessionHasNoErrors()->assertRedirect();
    $this->putJson($base.'/settings/stock-review', ['stock_age_days' => 0, 'expiry_warning_days' => -1])
        ->assertUnprocessable()->assertJsonValidationErrors(['stock_age_days', 'expiry_warning_days']);
    expect(Tenant::findOrFail($tenant->id)->ui_theme)->toBe('evergreen');
    $this->post($base.'/products', ['name' => 'Tracked ink', 'sku' => 'REVIEW-INK', 'price' => 10, 'stock' => 3,
        'low_stock_threshold' => 1, 'tracks_expiry' => true, 'received_on' => '2026-10-01'])->assertSessionHasNoErrors()->assertRedirect();
    $this->post($base.'/products', ['name' => 'Opening cable', 'sku' => 'REVIEW-CABLE', 'price' => 10, 'stock' => 8,
        'low_stock_threshold' => 1])->assertSessionHasNoErrors()->assertRedirect();
    $this->get($base.'/inventory/deliveries?filter=missing_received')->assertOk()
        ->assertSee('Opening cable')->assertDontSee('Tracked ink');
    $this->get($base.'/inventory/deliveries?filter=missing_expiry')->assertOk()
        ->assertSee('Tracked ink')->assertDontSee('Opening cable');
    $this->get($base.'/inventory/deliveries?filter=aged')->assertOk()->assertSee('Tracked ink')->assertDontSee('Opening cable');
    $this->get($base.'/inventory/deliveries')->assertOk()->assertSee('Expiry date missing')->assertSee('Received date unknown')->assertSee('Expiry not tracked');
    $this->actingAs($clerk, 'web')->withSession(['tenant_context_id' => $tenant->id])
        ->putJson($base.'/settings/stock-review', ['stock_age_days' => 1, 'expiry_warning_days' => 1])->assertForbidden();
    $this->get($base.'/inventory/deliveries')->assertOk();
    $this->actingAs($otherOwner, 'web')->withSession(['tenant_context_id' => $other->id])
        ->get('http://stock-review-other.test/settings')->assertOk()->assertViewHas('stockReview', fn ($rules) => $rules->ageDays === 90 && $rules->warningDays === 30);
});

test('an owner can verify some missing-date stock without changing totals or relabelling offline delivery ids', function (): void {
    Carbon::setTestNow('2026-11-08 04:00:00 UTC');
    [$tenant, $owner] = provisionTestTenant('stock-verify', 'stock-verify.test');
    $base = 'http://stock-verify.test';
    $this->actingAs($owner, 'web')->withSession(['tenant_context_id' => $tenant->id]);
    $this->post($base.'/products', ['name' => 'Opening ink', 'sku' => 'VERIFY-INK', 'price' => 10, 'stock' => 10,
        'low_stock_threshold' => 1, 'tracks_expiry' => true])->assertSessionHasNoErrors();
    initializeTestTenant($tenant);
    $product = Product::where('sku', 'VERIFY-INK')->sole();
    $row = $product->stockDeliveries()->sole();
    $originalId = $row->id;
    tenancy()->end();
    $path = $base.'/products/'.$product->id.'/deliveries/'.$row->id;
    $this->get($path)->assertOk()->assertSee('Received date unknown')->assertSee('Expiry date missing');
    $this->post($path.'/verify', ['quantity' => 3, 'expected_remaining' => 10, 'received_on' => '2026-07-01',
        'expires_on' => '2026-11-25', 'lot_code' => 'JULY-INK'])->assertSessionHasNoErrors()->assertRedirect();
    initializeTestTenant($tenant);
    $verified = StockDelivery::where('parent_delivery_id', $originalId)->sole();
    expect($row->fresh()->remaining_quantity)->toBe(7)->and($verified->remaining_quantity)->toBe(3)
        ->and($verified->verified_by)->toBe($owner->id)->and((int) $product->fresh()->stock)->toBe(10)
        ->and((int) $product->stockDeliveries()->sum('remaining_quantity'))->toBe(10);
    tenancy()->end();
    $this->postJson($path.'/verify', ['quantity' => 3, 'expected_remaining' => 10, 'received_on' => '2026-07-01'])
        ->assertUnprocessable()->assertJsonValidationErrors('quantity');
    $verifiedPath = $base.'/products/'.$product->id.'/deliveries/'.$verified->id;
    $this->put($verifiedPath.'/clearance', ['clearance_review' => true])->assertSessionHasNoErrors()->assertRedirect();
    $this->get($base.'/inventory/deliveries?filter=clearance')->assertOk()->assertSee('JULY-INK');
    $this->putJson($path.'/clearance', ['clearance_review' => true])->assertUnprocessable();
    $this->get($base.'/products/'.$product->id.'/edit')->assertOk()->assertSee('Review delivery #'.$verified->id);
    $this->putJson($base.'/products/'.$product->id, ['name' => $product->name, 'low_stock_threshold' => 1,
        'price' => 10, 'tracks_expiry' => false])->assertUnprocessable()->assertJsonValidationErrors('tracks_expiry');
});

test('clerk restocks capture actual receipt dates and allow a visible missing-expiry hold', function (): void {
    [$tenant, $owner] = provisionTestTenant('stock-receive', 'stock-receive.test');
    initializeTestTenant($tenant);
    $product = Product::create(['name' => 'Ink', 'price' => 10, 'stock' => 0, 'tracks_expiry' => true, 'is_active' => true]);
    $clerk = User::create(['name' => 'Clerk', 'username' => 'receiver', 'password' => 'password', 'role' => 'inventory_clerk', 'is_active' => true]);
    tenancy()->end();
    $base = 'http://stock-receive.test';
    $this->actingAs($clerk, 'web')->withSession(['tenant_context_id' => $tenant->id]);
    $payload = ['movement_type' => 'restock', 'expected_stock' => 0, 'quantity' => 2, 'reason' => 'Delivery reference 123'];
    $this->postJson($base.'/products/'.$product->id.'/stock', $payload)->assertUnprocessable()->assertJsonValidationErrors('received_on');
    $this->post($base.'/products/'.$product->id.'/stock', $payload + ['received_on' => now('Asia/Manila')->toDateString()])
        ->assertSessionHasNoErrors()->assertRedirect();
    $this->get($base.'/inventory/deliveries?filter=missing_expiry')->assertOk()->assertSee('Expiry date missing');
    initializeTestTenant($tenant);
    $delivery = $product->stockDeliveries()->sole();
    expect((int) $product->fresh()->stock)->toBe(2)->and($delivery->expires_on)->toBeNull();
    tenancy()->end();
    $this->postJson($base.'/products/'.$product->id.'/deliveries/'.$delivery->id.'/verify',
        ['quantity' => 2, 'expected_remaining' => 2, 'expires_on' => '2027-01-01'])->assertForbidden();
});
