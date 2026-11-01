<?php

declare(strict_types=1);

use App\Actions\HistoricalImports\InspectArchiveReconciliation;
use App\Models\Sale;
use App\Tenancy\TenantMigrationRunner;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\Support\ArchiveRetirementFixture;

test('archive inspector reports aggregate blockers and provenance candidates without publishing source values or writing rows', function (): void {
    $suffix = Str::lower(Str::random(8));
    [$tenant, $admin] = provisionTestTenant('archive_inspect_'.$suffix, 'archive-inspect-'.$suffix.'.test');
    ArchiveRetirementFixture::restore($tenant);
    initializeTestTenant($tenant);
    $db = DB::connection('tenant');
    $native = Sale::query()->create([
        'cashier_id' => $admin->id, 'subtotal' => '20.00', 'discount_amount' => '0.00',
        'vat_amount' => '0.00', 'total_amount' => '20.00', 'amount_paid' => '20.00',
        'change_amount' => '0.00', 'payment_method' => 'cash',
    ]);
    $batch = (string) Str::uuid();
    $sourceId = 'synthetic-private-source-'.$suffix;
    $sourceName = 'Synthetic Private Line '.$suffix;
    $digest = hash('sha256', 'synthetic-private-'.$suffix);
    $db->table('historical_import_batches')->insert([
        'id' => $batch, 'actor_id' => $admin->id, 'kind' => 'sales', 'format' => 'synthetic',
        'source_system' => 'synthetic_archive', 'timezone' => 'Asia/Manila',
        'status' => 'completed', 'source_sha256' => $digest,
    ]);
    $first = $db->table('historical_sales')->insertGetId([
        'batch_id' => $batch, 'source_system' => 'synthetic_archive',
        'source_sale_id' => $sourceId, 'payload_sha256' => $digest,
        'sold_at' => '2026-09-01 10:00:00', 'source_timestamp' => '2026-09-01T18:00:00+08:00',
        'currency' => 'USD', 'total' => '20.0000',
    ]);
    $second = $db->table('historical_sales')->insertGetId([
        'batch_id' => $batch, 'source_system' => 'synthetic_archive',
        'source_sale_id' => 'second-'.$sourceId, 'payload_sha256' => $digest,
        'sold_at' => '2026-09-01 10:00:00', 'source_timestamp' => '2026-09-01T18:00:00+08:00',
        'currency' => 'PHP', 'total' => '20.0000',
    ]);
    $db->table('historical_sale_items')->insert([
        [
            'historical_sale_id' => $first, 'source_system' => 'synthetic_archive',
            'source_line_id' => 'first-line-'.$suffix, 'source_product_id' => null,
            'name' => $sourceName, 'quantity' => '1.5000', 'uom' => null,
            'unit_price' => '12.3456', 'line_total' => '18.5184',
            'mapping_status' => 'unmatched',
        ],
        [
            'historical_sale_id' => $second, 'source_system' => 'synthetic_archive',
            'source_line_id' => 'second-line-'.$suffix, 'source_product_id' => 'old-product',
            'name' => $sourceName, 'quantity' => '1.0000', 'uom' => 'piece',
            'unit_price' => '20.0000', 'line_total' => '20.0000',
            'mapping_status' => 'matched',
        ],
    ]);
    $db->table('historical_import_records')->insert([
        [
            'batch_id' => $batch, 'kind' => 'repairs', 'source_system' => 'synthetic_archive',
            'source_id' => $sourceId, 'payload_sha256' => $digest, 'target_id' => $native->id,
        ],
        [
            'batch_id' => $batch, 'kind' => 'sales', 'source_system' => 'synthetic_archive',
            'source_id' => 'second-'.$sourceId, 'payload_sha256' => $digest, 'target_id' => $native->id,
        ],
    ]);
    $before = archiveInspectionRows($db);
    tenancy()->end();

    expect(Artisan::call('history-imports:inspect-archives', ['--tenant' => [$tenant->id]]))->toBe(0);
    $output = trim(Artisan::output());
    $report = json_decode($output, true, 512, JSON_THROW_ON_ERROR)['tenants'][$tenant->id];
    expect($report['counts']['headers'])->toBe(2)
        ->and($report['archive_storage'])->toBe('present')
        ->and($report['counts']['lines'])->toBe(2)
        ->and($report['provenance_candidates']['source_identity_without_sales_record'])->toBe(1)
        ->and($report['provenance_candidates']['source_identity_with_non_sales_record'])->toBe(1)
        ->and($report['provenance_candidates']['source_identity_linked_to_native_sale'])->toBe(1)
        ->and($report['header_blockers']['non_php_currency'])->toBe(1)
        ->and($report['header_blockers']['line_sum_mismatch'])->toBe(1)
        ->and($report['line_blockers']['fractional_or_out_of_range_quantity'])->toBe(1)
        ->and($report['line_blockers']['missing_product_link'])->toBe(2)
        ->and($report['line_blockers']['mapping_status_not_matched'])->toBe(1)
        ->and($report['line_blockers']['missing_source_product_identity'])->toBe(1)
        ->and($report['line_blockers']['non_native_money_precision_or_range'])->toBe(1)
        ->and($report['retirement_eligible'])->toBeFalse()
        ->and($output)->not->toContain($sourceId, $sourceName, $digest, '20.0000', '2026-09-01');
    initializeTestTenant($tenant);
    expect(archiveInspectionRows(DB::connection('tenant')))->toBe($before);
});

test('empty archives never authorize retirement and command refuses implicit or unknown tenant scope', function (): void {
    $suffix = Str::lower(Str::random(8));
    [$tenant] = provisionTestTenant('archive_empty_'.$suffix, 'archive-empty-'.$suffix.'.test');
    initializeTestTenant($tenant);
    $db = DB::connection('tenant');
    expect(Schema::connection('tenant')->hasTable('historical_sales'))->toBeFalse();
    $report = app(InspectArchiveReconciliation::class)->execute($db);
    expect($report['counts']['headers'])->toBe(0)
        ->and($report['archive_storage'])->toBe('absent')
        ->and($report['counts']['lines'])->toBe(0)
        ->and($report['retirement_eligible'])->toBeFalse()
        ->and($report['unverified_gates'])->not->toBeEmpty();
    tenancy()->end();

    expect(Artisan::call('history-imports:inspect-archives'))->toBe(1);
    expect(Artisan::call('history-imports:inspect-archives', ['--tenant' => ['unknown-'.$suffix]]))->toBe(1);
    expect(Artisan::call('history-imports:inspect-archives', ['--tenant' => [$tenant->id]]))->toBe(0);
    $safe = json_decode(trim(Artisan::output()), true, 512, JSON_THROW_ON_ERROR)['tenants'][$tenant->id];
    expect($safe['retirement_eligible'])->toBeFalse();
    expect(app(TenantMigrationRunner::class)->verify($tenant)['schema_fingerprint'])->toMatch('/\A[a-f0-9]{64}\z/D');
});

function archiveInspectionRows($db): array
{
    $rows = [];
    foreach (['historical_sales', 'historical_sale_items', 'historical_import_batches',
        'historical_import_records', 'sales', 'sale_items', 'products'] as $table) {
        $rows[$table] = $db->table($table)->orderBy('id')->get()->map(fn ($row): array => (array) $row)->all();
    }

    return $rows;
}
