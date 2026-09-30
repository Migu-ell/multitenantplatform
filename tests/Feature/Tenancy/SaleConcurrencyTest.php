<?php

use App\Actions\Sales\RecordSaleAction;
use App\Models\Product;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\StockLog;
use App\Models\Tenant;
use App\Support\Tenancy\MySqlTenantIdentifier;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\Process\Process;

test('sale request rejects malformed nested input and unsupported payment methods', function (): void {
    [$tenant, $admin] = provisionTestTenant(saleTenantId('validation'), saleDomain('validation'));

    initializeTestTenant($tenant);
    $product = Product::query()->create(saleProductAttributes('Validation product'));
    tenancy()->end();

    $url = 'http://'.$tenant->domains->first()->domain.'/sales';

    $this->actingAs($admin, 'web')
        ->withSession(['tenant_context_id' => $tenant->id])
        ->post($url, [
            'payment_method' => 'crypto',
            'amount_paid' => '10.000',
            'discount' => '-1.00',
            'cart_items' => [
                ['id' => $product->id],
                ['id' => 'not-an-id', 'quantity' => 0, 'price' => '0.01'],
            ],
        ])
        ->assertSessionHasErrors([
            'payment_method',
            'amount_paid',
            'discount',
            'cart_items.0.quantity',
            'cart_items.1',
            'cart_items.1.id',
            'cart_items.1.quantity',
        ]);

    $this->actingAs($admin, 'web')
        ->withSession(['tenant_context_id' => $tenant->id])
        ->post($url, [
            'payment_method' => 'cash',
            'amount_paid' => '10.00',
            'cart_items' => '{invalid-json',
        ])
        ->assertSessionHasErrors('cart_items');
});

test('sale action normalizes duplicates uses database prices and records exact ledger cents', function (): void {
    [$tenant, $admin] = provisionTestTenant(saleTenantId('money'), saleDomain('money'));
    initializeTestTenant($tenant);

    $product = Product::query()->create(saleProductAttributes('Server-priced product', [
        'price' => '19.99',
        'stock' => 10,
    ]));

    $sale = app(RecordSaleAction::class)->execute([
        'payment_method' => 'cash',
        'amount_paid' => '100.00',
        'discount' => '0.01',
        'cart_items' => [
            ['id' => $product->id, 'quantity' => 1, 'price' => '0.01'],
            ['id' => $product->id, 'quantity' => 2, 'price' => '999999.99'],
        ],
    ], $admin);

    $item = SaleItem::query()->where('sale_id', $sale->id)->sole();
    $log = StockLog::query()->where('note', 'Sale #'.$sale->id)->sole();

    expect($sale->subtotal)->toBe('59.97')
        ->and($sale->discount_amount)->toBe('0.01')
        ->and($sale->vat_amount)->toBe('7.20')
        ->and($sale->total_amount)->toBe('67.16')
        ->and($sale->amount_paid)->toBe('100.00')
        ->and($sale->change_amount)->toBe('32.84')
        ->and($item->quantity)->toBe(3)
        ->and($item->unit_price)->toBe('19.99')
        ->and($item->line_total)->toBe('59.97')
        ->and($product->fresh()->stock)->toBe(7)
        ->and($log->old_stock)->toBe(10)
        ->and($log->new_stock)->toBe(7)
        ->and($log->qty_changed)->toBe(-3)
        ->and($log->action_type)->toBe('sale');
});

test('a tenant with zero sales tax records no VAT and exact cash change', function (): void {
    [$tenant, $admin] = provisionTestTenant(saleTenantId('no-vat'), saleDomain('no-vat'));
    $tenant->sales_tax_basis_points = 0;
    $tenant->save();
    initializeTestTenant($tenant);

    $product = Product::query()->create(saleProductAttributes('No VAT product', [
        'price' => '19.99',
        'stock' => 2,
    ]));

    $sale = app(RecordSaleAction::class)->execute([
        'payment_method' => 'cash',
        'amount_paid' => '20.00',
        'discount' => '0.01',
        'cart_items' => [['id' => $product->id, 'quantity' => 1]],
    ], $admin);

    expect($sale->subtotal)->toBe('19.99')
        ->and($sale->discount_amount)->toBe('0.01')
        ->and($sale->vat_amount)->toBe('0.00')
        ->and($sale->total_amount)->toBe('19.98')
        ->and($sale->change_amount)->toBe('0.02')
        ->and($product->fresh()->stock)->toBe(1);
});

test('percentage discounts round to cents before tax and reject rates above one hundred', function (): void {
    [$tenant, $admin] = provisionTestTenant(saleTenantId('percent'), saleDomain('percent'));
    initializeTestTenant($tenant);
    $product = Product::query()->create(saleProductAttributes('Percentage product', ['price' => '19.99', 'stock' => 5]));
    $payload = [
        'payment_method' => 'cash', 'amount_paid' => '50.00',
        'discount_type' => 'percent', 'discount' => '10.00',
        'cart_items' => [['id' => $product->id, 'quantity' => 2]],
    ];
    $action = app(RecordSaleAction::class);
    try {
        $action->execute(array_replace($payload, ['discount' => '100.01']), $admin);
        $this->fail('A percentage greater than one hundred was accepted.');
    } catch (ValidationException $exception) {
        expect($exception->errors())->toHaveKey('discount');
    }
    expect(Sale::query()->count())->toBe(0)->and($product->fresh()->stock)->toBe(5);
    $sale = $action->execute($payload, $admin);
    expect($sale->subtotal)->toBe('39.98')
        ->and($sale->discount_amount)->toBe('4.00')
        ->and($sale->vat_amount)->toBe('4.32')
        ->and($sale->total_amount)->toBe('40.30')
        ->and($sale->change_amount)->toBe('9.70');
});

test('discount and insufficient cash failures roll back without partial ledger writes', function (): void {
    [$tenant, $admin] = provisionTestTenant(saleTenantId('rollback'), saleDomain('rollback'));
    initializeTestTenant($tenant);

    $product = Product::query()->create(saleProductAttributes('Rollback product', [
        'price' => '10.00',
        'stock' => 2,
    ]));
    $action = app(RecordSaleAction::class);

    try {
        $action->execute([
            'payment_method' => 'cash',
            'amount_paid' => '100.00',
            'discount' => '10.01',
            'cart_items' => [['id' => $product->id, 'quantity' => 1]],
        ], $admin);
        $this->fail('A discount greater than the subtotal was accepted.');
    } catch (ValidationException $exception) {
        expect($exception->errors())->toHaveKey('discount');
    }

    try {
        $action->execute([
            'payment_method' => 'cash',
            'amount_paid' => '11.19',
            'discount' => '0.00',
            'cart_items' => [['id' => $product->id, 'quantity' => 1]],
        ], $admin);
        $this->fail('An insufficient cash payment was accepted.');
    } catch (ValidationException $exception) {
        expect($exception->errors())->toHaveKey('amount_paid');
    }

    expect(Sale::query()->count())->toBe(0)
        ->and(SaleItem::query()->count())->toBe(0)
        ->and(StockLog::query()->count())->toBe(0)
        ->and($product->fresh()->stock)->toBe(2);
});

test('sale monetary values are parsed exactly and decimal overflow is rejected before writes', function (): void {
    [$tenant, $admin] = provisionTestTenant(saleTenantId('money-limit'), saleDomain('money-limit'));
    initializeTestTenant($tenant);

    $product = Product::query()->create(saleProductAttributes('Maximum price product', [
        'price' => '99999999.99',
        'stock' => 2,
    ]));
    $action = app(RecordSaleAction::class);

    foreach ([
        ['amount_paid' => '100000000.00', 'discount' => '0.00'],
        ['amount_paid' => '99999999.99', 'discount' => '0.001'],
        ['amount_paid' => '99999999.99', 'discount' => '0.00'],
    ] as $payload) {
        try {
            $action->execute($payload + [
                'payment_method' => 'cash',
                'cart_items' => [['id' => $product->id, 'quantity' => 1]],
            ], $admin);
            $this->fail('An overflowing or imprecise monetary value was accepted.');
        } catch (ValidationException) {
            // Expected: request money, precision, or VAT-adjusted total is out of range.
        }
    }

    expect(Sale::query()->count())->toBe(0)
        ->and(SaleItem::query()->count())->toBe(0)
        ->and(StockLog::query()->count())->toBe(0)
        ->and($product->fresh()->stock)->toBe(2);

    $sale = $action->execute([
        'payment_method' => 'cash',
        'amount_paid' => '99999999.99',
        'discount' => '10714285.71',
        'cart_items' => [['id' => $product->id, 'quantity' => 1]],
    ], $admin);

    expect($sale->subtotal)->toBe('99999999.99')
        ->and($sale->discount_amount)->toBe('10714285.71')
        ->and($sale->vat_amount)->toBe('10714285.71')
        ->and($sale->total_amount)->toBe('99999999.99')
        ->and($sale->amount_paid)->toBe('99999999.99')
        ->and($sale->change_amount)->toBe('0.00')
        ->and(SaleItem::query()->sole()->unit_price)->toBe('99999999.99')
        ->and(SaleItem::query()->sole()->line_total)->toBe('99999999.99');
});

test('two independent mysql processes cannot oversell the last unit', function (): void {
    $tenantId = saleTenantId('race');
    $centralDatabase = (string) config('database.connections.central.database');
    $tenantDatabase = MySqlTenantIdentifier::databaseNameFor(new Tenant(['id' => $tenantId]));

    expect(config('database.connections.tenant_template.driver'))->toBe('mysql')
        ->and(app()->environment('testing'))->toBeTrue()
        ->and($centralDatabase)->not->toBe('')
        ->and(config('tenancy.database.prefix'))->not->toBe('')
        ->and($tenantDatabase)->not->toBe($centralDatabase);

    [$tenant, $admin] = provisionTestTenant($tenantId, saleDomain('race'));

    // Independent worker processes cannot observe the enclosing test
    // transaction. Global tenant cleanup removes these committed fixtures.
    if (DB::connection('central')->getPdo()->inTransaction()) {
        DB::connection('central')->commit();
    }

    initializeTestTenant($tenant);

    $product = Product::query()->create(saleProductAttributes('Last unit', [
        'price' => '10.00',
        'stock' => 1,
    ]));
    $cashierId = $admin->id;
    tenancy()->end();

    $directory = storage_path('framework/testing/sale-race-'.Str::random(12));
    mkdir($directory, 0777, true);
    $gate = $directory.'/go';
    $worker = base_path('tests/Support/ConcurrentSaleWorker.php');
    $processes = [];

    try {
        foreach ([1, 2] as $index) {
            $ready = $directory."/ready-{$index}";
            $result = $directory."/result-{$index}.json";
            $process = new Process([
                PHP_BINARY,
                $worker,
                $tenant->id,
                (string) $cashierId,
                (string) $product->id,
                $ready,
                $gate,
                $result,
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
        while (! collect($processes)->every(fn (array $worker): bool => is_file($worker['ready']))) {
            foreach ($processes as $workerProcess) {
                if (! is_file($workerProcess['ready']) && ! $workerProcess['process']->isRunning()) {
                    $diagnostic = is_file($workerProcess['result'])
                        ? file_get_contents($workerProcess['result'])
                        : $workerProcess['process']->getErrorOutput();
                    $this->fail('Concurrent sale worker exited before start gate: '.$diagnostic);
                }
            }

            if (microtime(true) >= $deadline) {
                $this->fail('Concurrent sale workers did not reach the start gate.');
            }

            usleep(10_000);
        }

        touch($gate);

        foreach ($processes as $workerProcess) {
            $workerProcess['process']->wait();
        }

        $results = collect($processes)->map(function (array $workerProcess): array {
            if (! is_file($workerProcess['result'])) {
                $this->fail('Worker produced no result: '.$workerProcess['process']->getErrorOutput());
            }

            return json_decode(file_get_contents($workerProcess['result']), true, flags: JSON_THROW_ON_ERROR);
        });

        expect($results->where('status', 'success'))->toHaveCount(1)
            ->and($results->where('status', 'validation_error'))->toHaveCount(1)
            ->and($results->where('status', 'error'))->toHaveCount(0);

        initializeTestTenant($tenant);

        expect(Product::query()->findOrFail($product->id)->stock)->toBe(0)
            ->and(Product::query()->where('stock', '<', 0)->count())->toBe(0)
            ->and(Sale::query()->count())->toBe(1)
            ->and(SaleItem::query()->count())->toBe(1)
            ->and(StockLog::query()->where('action_type', 'sale')->count())->toBe(1)
            ->and(SaleItem::query()->sole()->quantity)->toBe(1)
            ->and(StockLog::query()->sole()->old_stock)->toBe(1)
            ->and(StockLog::query()->sole()->new_stock)->toBe(0);
    } finally {
        foreach ($processes as $workerProcess) {
            if ($workerProcess['process']->isRunning()) {
                $workerProcess['process']->stop();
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

function saleTenantId(string $purpose): string
{
    return 'sale_'.$purpose.'_'.Str::lower(Str::random(8));
}

function saleDomain(string $purpose): string
{
    return 'sale-'.$purpose.'-'.Str::lower(Str::random(8)).'.test';
}

function saleProductAttributes(string $name, array $overrides = []): array
{
    return array_replace([
        'category_id' => null,
        'sku' => Str::slug($name).'-'.Str::lower(Str::random(6)),
        'name' => $name,
        'price' => '10.00',
        'cost' => '5.00',
        'stock' => 3,
        'low_stock_threshold' => 1,
        'uom' => 'piece',
        'alt_uom' => null,
        'alt_factor' => 1,
        'alt_price' => null,
        'is_active' => true,
    ], $overrides);
}
