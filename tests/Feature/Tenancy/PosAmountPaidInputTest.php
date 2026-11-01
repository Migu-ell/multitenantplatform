<?php

use App\Models\User;
use Illuminate\Support\Str;

test('POS amount paid discount and quantity block wheel changes without removing validation or quantity buttons', function (): void {
    $suffix = Str::lower(Str::random(8));
    [$tenant, $admin] = provisionTestTenant('payment_wheel_'.$suffix, 'payment-wheel-'.$suffix.'.test');
    $base = 'http://'.$tenant->domains->first()->domain;
    initializeTestTenant($tenant);
    $cashier = User::create([
        'name' => 'Payment Cashier', 'email' => 'cashier@payment-wheel-'.$suffix.'.test',
        'password' => 'password', 'role' => 'cashier', 'is_active' => true,
    ]);
    tenancy()->end();

    foreach ([$admin, $cashier] as $user) {
        $response = $this->actingAs($user, 'web')->withSession(['tenant_context_id' => $tenant->id])
            ->get($base.'/sales/create')->assertOk();
        $document = new DOMDocument;
        @$document->loadHTML($response->getContent());
        $xpath = new DOMXPath($document);
        $input = $xpath->query('//input[@id="amount-paid"]')->item(0);
        expect($input->hasAttribute('x-on:wheel.prevent'))->toBeTrue()
            ->and($input->getAttribute('type'))->toBe('number')
            ->and($input->getAttribute('inputmode'))->toBe('decimal')
            ->and($input->getAttribute('min'))->toBe('0')
            ->and($input->getAttribute('max'))->toBe('99999999.99')
            ->and($input->getAttribute('step'))->toBe('0.01')
            ->and($input->getAttribute('x-model'))->toBe('amountPaid')
            ->and($input->getAttribute('aria-describedby'))->toBe('amount-paid-guidance amount-paid-error')
            ->and(substr_count($response->getContent(), 'x-on:wheel.prevent'))->toBe(3);

        $discount = $xpath->query('//input[@id="discount"]')->item(0);
        expect($discount->hasAttribute('x-on:wheel.prevent'))->toBeTrue()
            ->and($discount->getAttribute('type'))->toBe('number')
            ->and($discount->getAttribute('inputmode'))->toBe('decimal')
            ->and($discount->getAttribute('min'))->toBe('0')
            ->and($discount->getAttribute('step'))->toBe('0.01')
            ->and($discount->getAttribute('x-model'))->toBe('discount');

        $quantity = $xpath->query('//template//input[@type="number" and @inputmode="numeric"]')->item(0);
        expect($quantity->hasAttribute('x-on:wheel.prevent'))->toBeTrue()
            ->and($quantity->getAttribute('min'))->toBe('1')
            ->and($response->getContent())->toContain('setQuantity(item.id, $event.target.value)', 'incrementQuantity(item.id)', 'decrementQuantity(item.id)', 'availableStock(item)');
    }
});
