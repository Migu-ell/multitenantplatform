<?php

use App\Models\Product;
use App\Models\RepairJob;
use App\Models\Tenant;
use App\Support\Tenancy\MySqlTenantIdentifier;
use App\Tenancy\TenantMigrationRunner;
use Illuminate\Contracts\Foundation\MaintenanceMode;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

afterEach(function (): void {
    app(MaintenanceMode::class)->deactivate();
});

test('repair item upgrade preserves repair details stock and readiness against a fresh tenant', function (): void {
    [$fresh] = repairRetirementTenant();
    $freshFingerprint = app(TenantMigrationRunner::class)->verify($fresh)['schema_fingerprint'];
    [$tenant, $admin] = repairRetirementTenant();
    initializeTestTenant($tenant);
    expect(Schema::hasTable('repair_items'))->toBeFalse()
        ->and(method_exists(RepairJob::class, 'items'))->toBeFalse();
    $product = Product::create(['sku' => 'REPAIR-KEEP', 'name' => 'Synthetic stock', 'price' => '50.00', 'stock' => 7]);
    $repair = RepairJob::create([
        'technician_id' => $admin->id, 'device' => 'Synthetic laptop',
        'issue_description' => 'Synthetic fault', 'status' => 'completed',
        'estimated_cost' => '150.00', 'final_cost' => '125.00',
        'technician_notes' => 'Preserve completed work', 'completed_at' => now(),
    ]);
    $before = $repair->fresh()->getRawOriginal();
    tenancy()->end();

    repairRetirementConnection($tenant, function (): void {
        $old = require database_path('migrations/tenant/2026_05_01_123134_create_repair_items_table.php');
        $old->up();
        DB::table('migrations')->where('migration', '2026_10_23_083055_retire_unused_repair_items_table')->delete();
    });
    DB::connection('central')->table('tenant_schema_deployments')->where('tenant_id', $tenant->id)
        ->update(['migration_content_digest' => str_repeat('0', 64)]);
    expect($tenant->fresh()->isReadyForActivation())->toBeFalse();
    app(MaintenanceMode::class)->activate([]);
    $this->artisan('tenancy:deploy-schema', ['--tenant' => [(string) $tenant->id]])->assertSuccessful();
    expect(app(TenantMigrationRunner::class)->verify($tenant)['schema_fingerprint'])->toBe($freshFingerprint)
        ->and($tenant->fresh()->isReadyForActivation())->toBeTrue()
        ->and(Schema::connection('central')->hasTable('password_reset_tokens'))->toBeTrue();
    initializeTestTenant($tenant);
    expect(Schema::hasTable('repair_items'))->toBeFalse()
        ->and(Schema::hasTable('repair_jobs'))->toBeTrue()
        ->and(RepairJob::findOrFail($repair->id)->getRawOriginal())->toBe($before)
        ->and(Product::findOrFail($product->id)->stock)->toBe(7);
    tenancy()->end();
});

test('repair item retirement preserves populated tables and refuses unexpected foreign keys', function (): void {
    [$tenant] = repairRetirementTenant();
    repairRetirementConnection($tenant, function (): void {
        $migration = repairRetirementMigration();
        $migration->down();
        $jobId = DB::table('repair_jobs')->insertGetId(['device' => 'Synthetic guarded repair', 'status' => 'pending']);
        $lineId = DB::table('repair_items')->insertGetId([
            'repair_job_id' => $jobId, 'custom_item_name' => 'Preserve original part',
            'quantity' => 2, 'unit_price' => '25.00', 'line_total' => '50.00',
        ]);
        $before = (array) DB::table('repair_items')->where('id', $lineId)->first();
        expect(fn () => $migration->up())->toThrow(RuntimeException::class, 'Cannot retire repair items while records exist.')
            ->and((array) DB::table('repair_items')->where('id', $lineId)->first())->toBe($before)
            ->and(DB::table('repair_jobs')->where('id', $jobId)->exists())->toBeTrue();
        DB::table('repair_items')->where('id', $lineId)->delete();
        Schema::create('synthetic_repair_dependents', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('repair_item_id')->constrained('repair_items');
        });
        expect(fn () => $migration->up())->toThrow(RuntimeException::class, 'Cannot retire repair items with external foreign key dependencies.')
            ->and(Schema::hasTable('repair_items'))->toBeTrue();
    });
});

test('repair item rollback restores empty schema and refuses overwrite while forward retry is safe', function (): void {
    [$tenant] = repairRetirementTenant();
    repairRetirementConnection($tenant, function (): void {
        $migration = repairRetirementMigration();
        $original = require database_path('migrations/tenant/2026_05_01_123134_create_repair_items_table.php');
        $original->up();
        $expectedColumns = Schema::getColumns('repair_items');
        $expectedKeys = Schema::getForeignKeys('repair_items');
        $migration->up();
        $migration->down();
        expect(Schema::getColumns('repair_items'))->toBe($expectedColumns)
            ->and(Schema::getForeignKeys('repair_items'))->toBe($expectedKeys)
            ->and(DB::table('repair_items')->count())->toBe(0);
        expect(fn () => $migration->down())->toThrow(RuntimeException::class, 'Cannot restore repair items over an existing table.');
        $migration->up();
        $migration->up();
        expect(Schema::hasTable('repair_items'))->toBeFalse()
            ->and(Schema::hasTable('repair_jobs'))->toBeTrue();
    });
});

function repairRetirementTenant(): array
{
    $suffix = Str::lower(Str::random(8));

    return provisionTestTenant('repair_retirement_'.$suffix, 'repair-retirement-'.$suffix.'.test');
}

function repairRetirementMigration(): object
{
    return require database_path('migrations/tenant/2026_10_23_083055_retire_unused_repair_items_table.php');
}

function repairRetirementConnection(Tenant $tenant, callable $callback): mixed
{
    $name = 'tenant_migration';
    $original = config("database.connections.{$name}");
    $default = DB::getDefaultConnection();
    $connection = $original;
    unset($connection['url']);
    $connection['database'] = MySqlTenantIdentifier::databaseNameFor($tenant);
    try {
        DB::purge($name);
        config()->set("database.connections.{$name}", $connection);
        DB::setDefaultConnection($name);

        return $callback();
    } finally {
        DB::setDefaultConnection($default);
        DB::purge($name);
        config()->set("database.connections.{$name}", $original);
    }
}
