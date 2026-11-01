<?php

declare(strict_types=1);

use App\Console\Commands\ImportHostedCessnetQa;
use App\Models\HistoricalImportBatch;
use App\Models\Product;
use App\Models\Sale;
use App\Models\User;
use App\Support\Tenancy\MySqlTenantIdentifier;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\Support\ArchiveRetirementFixture;

beforeEach(function (): void {
    $this->previousConfig = [];
    foreach (['app.env', 'app.central_domain', 'hosted_qa.enabled', 'hosted_qa.tenant_id',
        'hosted_qa.domain', 'hosted_qa.snapshot_sha256'] as $key) {
        $this->previousConfig[$key] = config($key);
    }
    $this->originalPaths = [
        'base' => app()->basePath(),
        'app' => app()->path(),
        'bootstrap' => app()->bootstrapPath(),
        'config' => app()->configPath(),
        'database' => app()->databasePath(),
        'public' => app()->publicPath(),
        'resources' => app()->resourcePath(),
        'storage' => app()->storagePath(),
        'lang' => app()->langPath(),
    ];
    $this->temporaryBase = sys_get_temp_dir().'/hosted-qa-import-test-'.bin2hex(random_bytes(8));
    if (! mkdir($this->temporaryBase, 0700)) {
        throw new RuntimeException('Could not create the hosted QA test directory.');
    }
    // resourcePath() follows basePath(), so keep the existing resources available there.
    if (! symlink($this->originalPaths['resources'], $this->temporaryBase.'/resources')) {
        throw new RuntimeException('Could not link the hosted QA test resources.');
    }
    app()->setBasePath($this->temporaryBase);
    app()->useAppPath($this->originalPaths['app']);
    app()->useBootstrapPath($this->originalPaths['bootstrap']);
    app()->useConfigPath($this->originalPaths['config']);
    app()->useDatabasePath($this->originalPaths['database']);
    app()->usePublicPath($this->originalPaths['public']);
    app()->useStoragePath($this->originalPaths['storage']);
    app()->useLangPath($this->originalPaths['lang']);
    app()->instance('path.resources', $this->originalPaths['resources']);
    $this->sourceDirectory = base_path('storage/app/private/hosted-qa-source');
    $this->backupDirectory = base_path('storage/app/private/hosted-qa-backups');
    $this->sourcePath = $this->sourceDirectory.'/cessnet-business-snapshot.json';
    $this->ownsSource = false;
    $this->backupFiles = [];
    foreach ([$this->sourceDirectory, $this->backupDirectory] as $directory) {
        mkdir($directory, 0700, true);
    }
    $this->snapshot = hostedQaSyntheticSnapshot();
    $bytes = json_encode($this->snapshot, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    file_put_contents($this->sourcePath, $bytes);
    chmod($this->sourcePath, 0600);
    $this->ownsSource = true;
    $this->snapshotSha = hash('sha256', $bytes);

    [$this->tenant, $this->admin] = provisionTestTenant('hosted-qa-synthetic', 'hosted-qa-synthetic.multitenantplatform.app');
    config()->set('hosted_qa.enabled', true);
    config()->set('hosted_qa.tenant_id', (string) $this->tenant->id);
    config()->set('hosted_qa.domain', 'hosted-qa-synthetic.multitenantplatform.app');
    config()->set('hosted_qa.snapshot_sha256', $this->snapshotSha);
    config()->set('app.central_domain', 'multitenantplatform.app');
    // The app environment remains testing for the destructive tenant guard and cleanup.
    config()->set('app.env', 'production');
});

afterEach(function (): void {
    foreach ($this->previousConfig ?? [] as $key => $value) {
        config()->set($key, $value);
    }
    if (isset($this->originalPaths)) {
        app()->setBasePath($this->originalPaths['base']);
        app()->useAppPath($this->originalPaths['app']);
        app()->useBootstrapPath($this->originalPaths['bootstrap']);
        app()->useConfigPath($this->originalPaths['config']);
        app()->useDatabasePath($this->originalPaths['database']);
        app()->usePublicPath($this->originalPaths['public']);
        app()->useStoragePath($this->originalPaths['storage']);
        app()->useLangPath($this->originalPaths['lang']);
        app()->instance('path.resources', $this->originalPaths['resources']);
    }
    foreach ($this->backupFiles ?? [] as $path) {
        if (is_file($path)) {
            unlink($path);
        }
    }
    if (($this->ownsSource ?? false) && is_file($this->sourcePath)) {
        unlink($this->sourcePath);
    }
    foreach ([$this->sourceDirectory ?? null, $this->backupDirectory ?? null] as $directory) {
        if ($directory !== null && is_dir($directory) && count(scandir($directory)) === 2) {
            rmdir($directory);
        }
    }
    foreach (['storage/app/private', 'storage/app', 'storage'] as $relativePath) {
        $directory = ($this->temporaryBase ?? '').'/'.$relativePath;
        if (isset($this->temporaryBase) && is_dir($directory) && count(scandir($directory)) === 2) {
            rmdir($directory);
        }
    }
    if (isset($this->temporaryBase)) {
        $resources = $this->temporaryBase.'/resources';
        if (is_link($resources)) {
            unlink($resources);
        }
        if (is_dir($this->temporaryBase) && count(scandir($this->temporaryBase)) === 2) {
            rmdir($this->temporaryBase);
        }
    }
});

test('preview reports the exact synthetic target and writes no business data', function (): void {
    $beforeUser = hostedQaUserFingerprint($this->tenant);
    initializeTestTenant($this->tenant);
    expect(Schema::connection('tenant')->hasTable('historical_sales'))->toBeFalse()
        ->and(Schema::connection('tenant')->hasTable('historical_sale_items'))->toBeFalse();
    tenancy()->end();
    $result = Artisan::call('hosted-qa:import-cessnet', ['tenant' => $this->tenant->id]);
    $output = Artisan::output();

    expect($result)->toBe(0)
        ->and($output)->toContain('"mode": "preview"')
        ->and($output)->toContain($this->snapshotSha)
        ->and($output)->toContain('"products": 1')
        ->and(hostedQaBusinessCounts($this->tenant))->toBe([0, 0, 0])
        ->and(hostedQaUserFingerprint($this->tenant))->toBe($beforeUser);
});

test('commit requires a matching readable fresh backup receipt and exact target', function (): void {
    $tenantId = (string) $this->tenant->id;
    expect(Artisan::call('hosted-qa:import-cessnet', ['tenant' => $tenantId, '--commit' => true]))->toBe(1);
    $receipt = hostedQaBackupReceipt($this, $this->tenant, $this->snapshotSha);

    expect(Artisan::call('hosted-qa:import-cessnet', ['tenant' => 'other', '--commit' => true, '--backup-receipt' => $receipt]))->toBe(1);
    config()->set('hosted_qa.snapshot_sha256', str_repeat('0', 64));
    expect(Artisan::call('hosted-qa:import-cessnet', ['tenant' => $tenantId, '--commit' => true, '--backup-receipt' => $receipt]))->toBe(1);
    config()->set('hosted_qa.snapshot_sha256', $this->snapshotSha);

    $stale = hostedQaBackupReceipt($this, $this->tenant, $this->snapshotSha, ['created_at' => gmdate('Y-m-d\TH:i:s+00:00', time() - 7200)]);
    expect(Artisan::call('hosted-qa:import-cessnet', ['tenant' => $tenantId, '--commit' => true, '--backup-receipt' => $stale]))->toBe(1);
    $wrong = hostedQaBackupReceipt($this, $this->tenant, $this->snapshotSha, ['backup_sha256' => str_repeat('0', 64)]);
    expect(Artisan::call('hosted-qa:import-cessnet', ['tenant' => $tenantId, '--commit' => true, '--backup-receipt' => $wrong]))->toBe(1);
    expect(hostedQaBusinessCounts($this->tenant))->toBe([0, 0, 0]);
});

test('commit preserves owner, source date and opening stock and rejects replay', function (): void {
    $beforeUser = hostedQaUserFingerprint($this->tenant);
    $receipt = hostedQaBackupReceipt($this, $this->tenant, $this->snapshotSha);
    $tenantId = (string) $this->tenant->id;
    expect(Artisan::call('hosted-qa:import-cessnet', ['tenant' => $tenantId, '--commit' => true, '--backup-receipt' => $receipt]))->toBe(0);
    $output = Artisan::output();
    expect($output)->toContain('"verified": true');

    initializeTestTenant($this->tenant);
    expect(Product::query()->sole()->stock)->toBe(7)
        ->and(Sale::query()->sole()->occurred_at->format('Y-m-d H:i:s'))->toBe('2026-10-04 15:30:00')
        ->and(HistoricalImportBatch::query()->count())->toBe(1)
        ->and(User::query()->count())->toBe(1);
    tenancy()->end();

    expect(hostedQaUserFingerprint($this->tenant))->toBe($beforeUser)
        ->and(hostedQaBusinessCounts($this->tenant))->toBe([1, 1, 1]);
    expect(Artisan::call('hosted-qa:import-cessnet', ['tenant' => $tenantId, '--commit' => true, '--backup-receipt' => $receipt]))->toBe(1)
        ->and(hostedQaBusinessCounts($this->tenant))->toBe([1, 1, 1]);
});

test('nonempty business target and disabled or wrong hosted scope fail before insertion', function (): void {
    $receipt = hostedQaBackupReceipt($this, $this->tenant, $this->snapshotSha);
    $tenantId = (string) $this->tenant->id;
    config()->set('hosted_qa.enabled', false);
    expect(Artisan::call('hosted-qa:import-cessnet', ['tenant' => $tenantId, '--commit' => true, '--backup-receipt' => $receipt]))->toBe(1);
    config()->set('hosted_qa.enabled', true);
    config()->set('app.central_domain', 'other.example');
    expect(Artisan::call('hosted-qa:import-cessnet', ['tenant' => $tenantId, '--commit' => true, '--backup-receipt' => $receipt]))->toBe(1);
    config()->set('app.central_domain', 'multitenantplatform.app');

    initializeTestTenant($this->tenant);
    Product::query()->create(['sku' => 'ALREADY', 'name' => 'Existing', 'price' => '1.00', 'stock' => 4]);
    tenancy()->end();
    expect(Artisan::call('hosted-qa:import-cessnet', ['tenant' => $tenantId, '--commit' => true, '--backup-receipt' => $receipt]))->toBe(1)
        ->and(hostedQaBusinessCounts($this->tenant))->toBe([1, 0, 0]);
});

test('hosted preview counts an old mapping table and commit refuses its rows', function (): void {
    $name = 'tenant_migration';
    $original = config("database.connections.{$name}");
    $connection = $original;
    unset($connection['url']);
    $connection['database'] = MySqlTenantIdentifier::databaseNameFor($this->tenant);
    try {
        DB::purge($name);
        config()->set("database.connections.{$name}", $connection);
        Schema::connection($name)->create('legacy_product_mappings', function ($table): void {
            $table->id();
        });
    } finally {
        DB::purge($name);
        config()->set("database.connections.{$name}", $original);
    }
    initializeTestTenant($this->tenant);
    DB::connection('tenant')->table('legacy_product_mappings')->insert(['id' => 1]);
    tenancy()->end();

    $tenantId = (string) $this->tenant->id;
    expect(Artisan::call('hosted-qa:import-cessnet', ['tenant' => $tenantId]))->toBe(0)
        ->and(Artisan::output())->toContain('"legacy_product_mappings": 1');
    $receipt = hostedQaBackupReceipt($this, $this->tenant, $this->snapshotSha);
    expect(Artisan::call('hosted-qa:import-cessnet', ['tenant' => $tenantId, '--commit' => true, '--backup-receipt' => $receipt]))->toBe(1)
        ->and(hostedQaBusinessCounts($this->tenant))->toBe([0, 0, 0]);
    initializeTestTenant($this->tenant);
    expect(DB::connection('tenant')->table('legacy_product_mappings')->count())->toBe(1);
    tenancy()->end();
});

test('hosted QA optional archive count distinguishes an empty old pair from retained rows', function (): void {
    ArchiveRetirementFixture::withConnection($this->tenant, fn () => ArchiveRetirementFixture::migration()->down());
    initializeTestTenant($this->tenant);
    $command = app(ImportHostedCessnetQa::class);
    $counts = Closure::bind(fn (): array => $this->businessCounts(), $command, ImportHostedCessnetQa::class);
    $assertEmpty = Closure::bind(function (array $values): void {
        $this->assertEmpty($values);
    }, $command, ImportHostedCessnetQa::class);
    expect($counts()['historical_sales'])->toBe(0)
        ->and($counts()['historical_sale_items'])->toBe(0);

    $db = DB::connection('tenant');
    $batch = (string) Str::uuid();
    $db->table('historical_import_batches')->insert([
        'id' => $batch, 'kind' => 'sales', 'format' => 'synthetic', 'source_system' => 'synthetic_archive',
        'timezone' => 'Asia/Manila', 'source_sha256' => hash('sha256', 'synthetic-archive'),
    ]);
    $db->table('historical_sales')->insert([
        'batch_id' => $batch, 'source_system' => 'synthetic_archive', 'source_sale_id' => 'synthetic-1',
        'payload_sha256' => hash('sha256', 'synthetic-row'), 'sold_at' => '2026-10-01 00:00:00',
        'source_timestamp' => '2026-10-01T08:00:00+08:00', 'currency' => 'PHP',
    ]);
    $after = $counts();
    expect($after['historical_sales'])->toBe(1)
        ->and($after['historical_sale_items'])->toBe(0);
    expect(fn () => $assertEmpty($after))->toThrow(RuntimeException::class, 'qa_target_not_empty');
    tenancy()->end();
});

function hostedQaSyntheticSnapshot(): array
{
    return [
        'format_version' => 1,
        'source_sha256' => '277758cf3f9b663c5f455d90eb829a6bf5c46ad8c7493dff85d7896d2fcf7b12',
        'source_cutoff' => '2026-10-05 08:00:00',
        'products' => [[
            'source_id' => 'P-1', 'sku' => 'SYNTH-001', 'name' => 'Synthetic part', 'category' => 'Parts',
            'uom' => null, 'price' => '10.00', 'cost' => '4.00', 'stock' => '7',
            'low_stock_threshold' => '2', 'alt_uom' => null, 'alt_factor' => '1.00', 'alt_price' => null,
        ]],
        'sales' => [[
            'source_id' => 'S-1', 'sold_at' => '2026-10-04 23:30:00',
            'source_created_at' => '2026-10-04 23:30:00', 'source_quotation_id' => null,
            'subtotal' => '10.00', 'discount' => '0.00', 'labor' => '0.00', 'tax' => '0.00',
            'total' => '10.00', 'paid' => '10.00', 'change' => '0.00', 'payment_method' => 'cash',
            'lines' => [[
                'source_id' => 'L-1', 'source_product_id' => 'P-1', 'name' => 'Synthetic part',
                'uom' => null, 'quantity' => '1', 'unit_price' => '10.00', 'line_total' => '10.00',
            ]],
        ]],
    ];
}

function hostedQaBackupReceipt(object $test, object $tenant, string $sourceSha, array $overrides = []): string
{
    $suffix = bin2hex(random_bytes(4));
    $backup = $test->backupDirectory.'/synthetic-'.$suffix.'.sql';
    file_put_contents($backup, '-- synthetic empty tenant backup '.$suffix);
    chmod($backup, 0600);
    $receipt = $test->backupDirectory.'/synthetic-'.$suffix.'.receipt.json';
    $data = array_replace([
        'tenant_id' => (string) $tenant->id,
        'database_name' => MySqlTenantIdentifier::databaseNameFor($tenant),
        'snapshot_sha256' => $sourceSha,
        'target_business_empty' => true,
        'backup_path' => $backup,
        'backup_bytes' => filesize($backup),
        'backup_sha256' => hash_file('sha256', $backup),
        'created_at' => gmdate('Y-m-d\TH:i:s+00:00'),
    ], $overrides);
    file_put_contents($receipt, json_encode($data, JSON_THROW_ON_ERROR));
    chmod($receipt, 0600);
    $test->backupFiles[] = $backup;
    $test->backupFiles[] = $receipt;

    return $receipt;
}

function hostedQaBusinessCounts(object $tenant): array
{
    initializeTestTenant($tenant);
    $counts = [
        DB::connection('tenant')->table('products')->count(),
        DB::connection('tenant')->table('sales')->count(),
        DB::connection('tenant')->table('sale_items')->count(),
    ];
    tenancy()->end();

    return $counts;
}

function hostedQaUserFingerprint(object $tenant): string
{
    initializeTestTenant($tenant);
    $fingerprint = hash('sha256', json_encode(DB::connection('tenant')->table('users')->orderBy('id')->get()->toArray(), JSON_THROW_ON_ERROR));
    tenancy()->end();

    return $fingerprint;
}
