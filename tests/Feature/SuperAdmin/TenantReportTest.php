<?php

use App\Models\CentralUser;
use App\Models\Tenant;
use App\Models\TenantProvisioningAttempt;
use App\Models\TenantSchemaDeployment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

function reportAdmin(): CentralUser
{
    return CentralUser::create([
        'name' => 'Report Operator', 'email' => 'report-operator@example.test',
        'password' => 'password', 'role' => 'super_admin', 'is_active' => true,
    ]);
}

function reportTenant(string $id, string $name = 'Report Shop', string $status = 'inactive'): Tenant
{
    return Tenant::create([
        'id' => $id, 'shop_name' => $name, 'owner_name' => 'Report Owner',
        'email' => $id.'@example.test', 'phone_number' => '09171234567',
        'status' => $status, 'requested_status' => 'inactive',
        'created_at' => '2026-10-01 00:00:00', 'updated_at' => '2026-10-01 00:00:00',
    ]);
}

function reportCsvRows(string $csv): array
{
    $stream = fopen('php://temp', 'w+');
    fwrite($stream, substr($csv, 3));
    rewind($stream);
    $rows = [];
    while (($row = fgetcsv($stream, 0, ',', '"', '')) !== false) {
        $rows[] = $row;
    }
    fclose($stream);

    return $rows;
}

test('reports use recorded milestones and share Manila date filters with export', function (): void {
    $admin = reportAdmin();
    $tenant = reportTenant('report-failed', 'Report Failure Shop', 'failed');
    $tenant->forceFill(['provisioning_error' => 'SECRET INTERNAL ERROR'])->save();
    $tenant->domains()->create(['domain' => 'report-failed.test']);
    reportTenant('report-other', 'Other Report Shop');
    $attempt = TenantProvisioningAttempt::startForTenant($tenant, 1, 'inactive', Hash::make('SECRET PASSWORD'));
    $attempt->forceFill([
        'state' => 'failed', 'stage' => 'database_created', 'error_code' => 'migration_failed',
        'created_at' => '2026-10-01 15:00:00', 'claimed_at' => '2026-10-01 15:01:00',
        'failed_at' => '2026-10-01 16:30:00',
    ])->save();
    $filters = [
        'tenant_id' => $tenant->id, 'status' => 'failed', 'event_type' => 'provisioning',
        'date_from' => '2026-10-02', 'date_to' => '2026-10-02',
    ];
    $this->actingAs($admin, 'central')->get(route('admin.reports.index', $filters))
        ->assertOk()
        ->assertViewHas('activityLogs', fn ($logs) => $logs->total() === 1
            && $logs->first()['action'] === 'Provisioning failed')
        ->assertSee('Tenant database migrations failed.')
        ->assertSee('report-failed.test')
        ->assertDontSee('SECRET INTERNAL ERROR')
        ->assertDontSee('SECRET PASSWORD')
        ->assertDontSee('Tenant profile updated');

    $response = $this->get(route('admin.reports.export', $filters))->assertOk()
        ->assertDownload()->assertHeader('Content-Type', 'text/csv; charset=UTF-8');
    $rows = reportCsvRows($response->streamedContent());
    expect($rows)->toHaveCount(2)
        ->and($rows[1][0])->toBe('2026-10-02 00:30:00')
        ->and($rows[1][1])->toBe($tenant->id)
        ->and($rows[1][10])->toBe('Provisioning failed')
        ->and($rows[1][18])->toBe('migration_failed');
});

test('exports contain all filtered pages and neutralize spreadsheet formulas', function (): void {
    $admin = reportAdmin();
    foreach (range(1, 21) as $number) {
        reportTenant('report-page-'.$number, $number === 1 ? '=HYPERLINK("example.test")' : 'Page Shop '.$number);
    }
    $filters = ['q' => 'report-page-', 'per_page' => 10, 'sort' => 'oldest', 'event_type' => 'account'];
    $this->actingAs($admin, 'central')->get(route('admin.reports.index', $filters))
        ->assertOk()->assertViewHas('activityLogs', fn ($page) => $page->total() === 21 && $page->count() === 10);
    $response = $this->get(route('admin.reports.export', [...$filters, 'page' => 2]))->assertOk()->assertDownload();
    $rows = reportCsvRows($response->streamedContent());
    expect($rows)->toHaveCount(22);
    $formula = collect(array_slice($rows, 1))->first(fn ($row) => $row[1] === 'report-page-1');
    expect($formula[2])->toBe("'=HYPERLINK(\"example.test\")");

    $response = $this->get(route('admin.reports.export', ['tenant_id' => 'report-page-1']))->assertOk();
    expect(reportCsvRows($response->streamedContent()))->toHaveCount(2);
});

test('reports expose latest schema verification with the correct run reference', function (): void {
    $tenant = reportTenant('report-schema');
    $attempt = TenantProvisioningAttempt::startForTenant($tenant, 1, 'inactive', Hash::make('password'));
    (new TenantSchemaDeployment)->forceFill([
        'tenant_id' => $tenant->id, 'provisioning_attempt_id' => $attempt->id,
        'run_generation' => 3, 'migration_content_digest' => str_repeat('a', 64),
        'schema_fingerprint' => str_repeat('b', 64), 'verified_at' => now(),
    ])->save();
    $this->actingAs(reportAdmin(), 'central')->get(route('admin.reports.index', ['event_type' => 'schema']))
        ->assertOk()->assertViewHas('activityLogs', fn ($page) => $page->total() === 1
            && $page->first()['attempt_id'] === $attempt->id
            && (int) $page->first()['run_generation'] === 3
            && $page->first()['attempt_number'] === null);
});

test('report downloads require a super admin and validate all filters', function (): void {
    $this->get(route('admin.reports.export'))->assertRedirect(route('admin.login'));
    $staff = CentralUser::create([
        'name' => 'Non Admin', 'email' => 'non-admin@example.test', 'password' => 'password',
        'role' => 'cashier', 'is_active' => true,
    ]);
    $this->actingAs($staff, 'central')->get(route('admin.reports.export'))->assertForbidden();
    $admin = reportAdmin();
    $this->actingAs($admin, 'central')->withSession(['password_hash_central' => $admin->password])->getJson(route('admin.reports.export', [
        'status' => 'unknown', 'event_type' => 'private', 'per_page' => 999,
        'date_from' => '2026-10-03', 'date_to' => '2026-10-01',
    ]))->assertUnprocessable()->assertJsonValidationErrors(['status', 'event_type', 'per_page', 'date_to']);
});

test('tenant web actions can be filtered by staff and exported with their actual changes', function (): void {
    $tenant = reportTenant('report-activity');
    DB::connection('central')->table('tenant_activity_logs')->insert([
        'tenant_id' => $tenant->id, 'actor_id' => 42, 'actor_name' => 'Alex Cashier',
        'actor_role' => 'cashier', 'category' => 'sales', 'action' => 'Recorded sale',
        'route_name' => 'app.sales.store', 'outcome' => 'completed', 'occurred_at' => '2026-10-17 10:00:00',
        'details' => json_encode(['record_count' => 1, 'records' => [[
            'type' => 'Sale', 'id' => '123', 'operation' => 'created',
            'fields' => ['total_amount' => ['before' => null, 'after' => '150.00']],
        ]]]),
    ]);
    $filters = ['q' => 'Alex', 'actor_role' => 'cashier', 'event_type' => 'sales', 'outcome' => 'completed'];
    $this->actingAs(reportAdmin(), 'central')->get(route('admin.reports.index', $filters))->assertOk()
        ->assertViewHas('activityLogs', fn ($logs) => $logs->total() === 1)
        ->assertSee('Alex Cashier')->assertSee('Sale #123')->assertSee('150.00');
    $response = $this->get(route('admin.reports.export', $filters))->assertOk();
    $rows = reportCsvRows($response->streamedContent());
    expect($rows)->toHaveCount(2)
        ->and($rows[1][20])->toBe('Alex Cashier')
        ->and($rows[1][23])->toContain('Sale #123', '150.00');
    $this->get(route('admin.reports.index', [...$filters, 'actor_role' => 'technician']))
        ->assertOk()->assertViewHas('activityLogs', fn ($logs) => $logs->total() === 0);
});
