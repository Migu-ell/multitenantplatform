<?php

use App\Actions\Tenancy\AssessTenantRuntimeReadiness;
use App\Tenancy\TenantMigrationRunner;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

test('canonical tenant schema retains imported sales compatibility and remains ready', function (): void {
    $runner = app(TenantMigrationRunner::class);
    expect($runner->expectedEvidence()['files'])->toHaveKey('2026_10_17_000000_link_imported_sales_summaries');

    $suffix = Str::lower(Str::random(8));
    [$tenant] = provisionTestTenant('import_compat_'.$suffix, 'import-compat-'.$suffix.'.test');
    initializeTestTenant($tenant);
    expect(Schema::connection('tenant')->hasColumn('sales', 'historical_sale_id'))->toBeTrue();
    $columns = collect(Schema::connection('tenant')->getColumns('sales'))->keyBy('name');
    expect($columns->get('historical_sale_id')['nullable'])->toBeTrue()
        ->and($columns->get('payment_method')['nullable'])->toBeTrue();
    tenancy()->end();

    expect($runner->verify($tenant)['checksum'])->toBe($runner->expectedEvidence()['checksum'])
        ->and(app(AssessTenantRuntimeReadiness::class)->assess($tenant->fresh()))->toBeTrue();
});
