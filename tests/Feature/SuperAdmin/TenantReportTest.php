<?php

use App\Models\CentralUser;
use App\Models\Tenant;
use App\Models\TenantProvisioningAttempt;
use App\Models\TenantSchemaDeployment;
use App\Services\Tenancy\TenantCopyManifest;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;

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
        ->assertOk()->assertViewHas('tenants', fn ($page) => $page->total() === 21 && $page->count() === 10);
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
    $this->actingAs(reportAdmin(), 'central')->get(route('admin.reports.index', ['tenant_id' => $tenant->id, 'event_type' => 'schema']))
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
    $filters = ['tenant_id' => $tenant->id, 'q' => 'Alex', 'actor_role' => 'cashier', 'event_type' => 'sales', 'outcome' => 'completed'];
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

test('activity table belongs to the central schema and restricts tenant deletion', function (): void {
    $schema = Schema::connection('central');
    $manifest = app(TenantCopyManifest::class);
    expect($schema->hasTable('tenant_activity_logs'))->toBeTrue()
        ->and(config('database.connections.central.timezone'))->toBe('+00:00')
        ->and(DB::connection('central')->selectOne('SELECT @@session.time_zone AS zone')->zone)->toBe('+00:00')
        ->and($manifest->classifications()['tenant_activity_logs'])->toBe(TenantCopyManifest::CLASS_CENTRAL_ONLY)
        ->and($manifest->tables())->not->toContain('tenant_activity_logs');
    foreach (['tenant_id', 'actor_id', 'actor_name', 'actor_role', 'category', 'action', 'route_name', 'outcome', 'details', 'occurred_at'] as $column) {
        expect($schema->hasColumn('tenant_activity_logs', $column))->toBeTrue();
    }

    $tenant = reportTenant('report-fk');
    DB::connection('central')->table('tenant_activity_logs')->insert([
        'tenant_id' => $tenant->id, 'actor_id' => 4, 'actor_name' => 'Staff snapshot',
        'actor_role' => 'cashier', 'category' => 'sales', 'action' => 'Recorded sale',
        'route_name' => 'app.sales.store', 'outcome' => 'completed',
        'occurred_at' => '2026-10-17 10:00:00',
    ]);
    $tenant->delete();
    expect($tenant->trashed())->toBeTrue();
    expect(fn () => $tenant->forceDelete())->toThrow(QueryException::class);
});

test('report scope and summary counters follow tenant and activity filters', function (): void {
    $first = reportTenant('report-scope-first', 'First Shop', 'active');
    $second = reportTenant('report-scope-second', 'Second Shop', 'inactive');
    DB::connection('central')->table('tenant_activity_logs')->insert([
        [
            'tenant_id' => $first->id, 'actor_id' => 7, 'actor_name' => 'First Cashier',
            'actor_role' => 'cashier', 'category' => 'sales', 'action' => 'Recorded sale',
            'route_name' => 'app.sales.store', 'outcome' => 'completed',
            'occurred_at' => '2026-10-17 10:00:00',
        ],
        [
            'tenant_id' => $second->id, 'actor_id' => 7, 'actor_name' => 'Second Cashier',
            'actor_role' => 'cashier', 'category' => 'sales', 'action' => 'Recorded sale',
            'route_name' => 'app.sales.store', 'outcome' => 'failed',
            'occurred_at' => '2026-10-17 11:00:00',
        ],
    ]);
    $filters = ['tenant_id' => $first->id, 'status' => 'active', 'event_type' => 'sales', 'actor_role' => 'cashier', 'outcome' => 'completed'];
    $this->actingAs(reportAdmin(), 'central')->get(route('admin.reports.index', $filters))
        ->assertOk()->assertViewHas('activityLogs', fn ($page) => $page->total() === 1
            && $page->first()['tenant_id'] === $first->id)
        ->assertViewHas('totalTenants', 1)
        ->assertViewHas('activeTenants', 1)
        ->assertViewHas('inactiveTenants', 0)
        ->assertSee('First Cashier')->assertDontSee('Second Cashier');

    $this->get(route('admin.reports.index', [...$filters, 'actor_role' => 'technician']))
        ->assertOk()->assertViewHas('activityLogs', fn ($page) => $page->total() === 0)
        ->assertViewHas('totalTenants', 0);
    $response = $this->get(route('admin.reports.export', [...$filters, 'tenant_id' => $second->id]))->assertOk();
    expect(reportCsvRows($response->streamedContent()))->toHaveCount(1);
});

test('queued activity remains visible in All and can be selected by a backend filter', function (): void {
    $tenant = reportTenant('report-queued');
    DB::connection('central')->table('tenant_activity_logs')->insert([
        'tenant_id' => $tenant->id, 'actor_id' => 12, 'actor_name' => 'Import Operator',
        'actor_role' => 'shop_admin', 'category' => 'imports', 'action' => 'Requested import',
        'route_name' => 'products.import.commit', 'outcome' => 'queued',
        'details' => json_encode(['record_count' => 0, 'references' => ['Import batch' => '71']]),
        'occurred_at' => '2026-10-17 10:00:00',
    ]);
    $this->actingAs(reportAdmin(), 'central')->get(route('admin.reports.index', ['tenant_id' => $tenant->id, 'event_type' => 'imports']))
        ->assertOk()->assertViewHas('activityLogs', fn ($page) => $page->total() === 1
            && $page->first()['outcome'] === 'queued'
            && $page->first()['activity_references']['Import batch'] === '71');
    $this->get(route('admin.reports.index', ['tenant_id' => $tenant->id, 'event_type' => 'imports', 'outcome' => 'queued']))
        ->assertOk()->assertViewHas('activityLogs', fn ($page) => $page->total() === 1);
    $this->get(route('admin.reports.index', ['tenant_id' => $tenant->id, 'event_type' => 'imports', 'outcome' => 'completed']))
        ->assertOk()->assertViewHas('activityLogs', fn ($page) => $page->total() === 0);
});

test('equal timestamps paginate in a stable order without losing activities', function (): void {
    $tenant = reportTenant('report-ties');
    foreach (range(1, 12) as $number) {
        DB::connection('central')->table('tenant_activity_logs')->insert([
            'tenant_id' => $tenant->id, 'actor_id' => 99, 'actor_name' => 'Tie Operator',
            'actor_role' => 'shop_admin', 'category' => 'settings', 'action' => 'Changed setting '.$number,
            'route_name' => 'app.settings.update', 'outcome' => 'completed',
            'occurred_at' => '2026-10-17 10:00:00',
        ]);
    }
    $this->actingAs(reportAdmin(), 'central');
    $first = $this->get(route('admin.reports.index', ['tenant_id' => $tenant->id, 'event_type' => 'settings', 'per_page' => 10]))
        ->assertOk()->viewData('activityLogs');
    $second = $this->get(route('admin.reports.index', ['tenant_id' => $tenant->id, 'event_type' => 'settings', 'per_page' => 10, 'page' => 2]))
        ->assertOk()->viewData('activityLogs');
    expect($first->total())->toBe(12)
        ->and($first->count())->toBe(10)
        ->and($second->count())->toBe(2)
        ->and(collect($first->items())->pluck('event_key')->intersect(collect($second->items())->pluck('event_key'))->isEmpty())->toBeTrue();
});

test('csv neutralizes formula prefixes after control characters and never exports raw error text', function (): void {
    $tenant = reportTenant('report-csv-controls', "\t=HYPERLINK(\"example.test\")", 'failed');
    $tenant->forceFill(['provisioning_error' => 'PRIVATE DATABASE PASSWORD'])->save();
    $this->actingAs(reportAdmin(), 'central');
    $response = $this->get(route('admin.reports.export', ['tenant_id' => $tenant->id, 'event_type' => 'account']))
        ->assertOk()->assertHeader('Cache-Control')
        ->assertHeader('X-Content-Type-Options', 'nosniff');
    expect($response->headers->hasCacheControlDirective('private'))->toBeTrue()
        ->and($response->headers->hasCacheControlDirective('no-store'))->toBeTrue();
    $csv = $response->streamedContent();
    $rows = reportCsvRows($csv);
    expect(count($rows))->toBeGreaterThanOrEqual(2)
        ->and(collect(array_slice($rows, 1))->pluck(2)->unique()->all())->toBe(["'\t=HYPERLINK(\"example.test\")"])
        ->and($csv)->not->toContain('PRIVATE DATABASE PASSWORD');
});

test('monitoring begins with searchable tenant links rather than a combined activity feed', function (): void {
    $first = reportTenant('monitoring-first', 'First Monitoring Shop');
    reportTenant('monitoring-second', 'Second Monitoring Shop');
    $this->actingAs(reportAdmin(), 'central')->get(route('admin.reports.index'))->assertOk()
        ->assertViewIs('super-admin.reports.tenants')
        ->assertViewHas('tenants', fn ($page) => $page->total() === 2)
        ->assertSee(route('admin.reports.index', ['tenant_id' => $first->id]), false)
        ->assertSee('View activities for First Monitoring Shop')
        ->assertDontSee('id="tenant-activity-heading"', false);
    $this->get(route('admin.reports.index', ['q' => 'Second Monitoring']))->assertOk()
        ->assertViewHas('tenants', fn ($page) => $page->total() === 1 && $page->first()->shop_name === 'Second Monitoring Shop');
});

test('major monitoring excludes page views and routine authentication without deleting audit records', function (): void {
    $first = reportTenant('monitoring-major', 'Major Activity Shop');
    $other = reportTenant('monitoring-other', 'Other Tenant Shop');
    DB::connection('central')->table('tenants')->whereIn('id', [$first->id, $other->id])
        ->update(['created_at' => '2026-10-01 00:00:00', 'updated_at' => '2026-10-01 00:00:00']);
    foreach ([
        [$first->id, 'imports', 'Uploaded inventory import', 'app.products.import', 'queued'],
        [$first->id, 'inventory', 'Adjusted product stock', 'app.products.stock', 'completed'],
        [$first->id, 'navigation', 'Viewed inventory', 'app.products.index', 'completed'],
        [$first->id, 'authentication', 'Signed in', 'tenant.login', 'completed'],
        [$first->id, 'authentication', 'Signed out', 'logout', 'completed'],
        [$other->id, 'sales', 'Other tenant sale', 'app.sales.store', 'completed'],
    ] as [$id, $category, $action, $route, $outcome]) {
        DB::connection('central')->table('tenant_activity_logs')->insert([
            'tenant_id' => $id, 'actor_id' => 1, 'actor_name' => 'Monitoring Operator', 'actor_role' => 'shop_admin',
            'category' => $category, 'action' => $action, 'route_name' => $route, 'outcome' => $outcome,
            'occurred_at' => '2026-10-17 10:00:00',
        ]);
    }
    $filters = ['tenant_id' => $first->id];
    $this->actingAs(reportAdmin(), 'central')->get(route('admin.reports.index'))->assertOk()
        ->assertViewHas('tenants', fn ($page) => (int) $page->firstWhere('id', $first->id)->activity_count === 3);
    $response = $this->get(route('admin.reports.index', $filters))->assertOk()
        ->assertViewIs('super-admin.reports.index')
        ->assertViewHas('selectedTenant', fn ($tenant) => $tenant->id === $first->id)
        ->assertViewHas('activityLogs', fn ($page) => $page->total() === 3)
        ->assertSee('Uploaded inventory import')->assertSee('Adjusted product stock')
        ->assertDontSee('Viewed inventory')->assertDontSee('Signed in')->assertDontSee('Signed out')
        ->assertDontSee('Other tenant sale')->assertDontSee('Other Tenant Shop')
        ->assertDontSee('Page visits');
    $document = new DOMDocument;
    @$document->loadHTML($response->getContent());
    $xpath = new DOMXPath($document);
    expect($xpath->query('//input[@type="hidden" and @name="tenant_id" and @value="'.$first->id.'"]')->length)->toBe(1);
    $rows = reportCsvRows($this->get(route('admin.reports.export', $filters))->assertOk()->streamedContent());
    expect($rows)->toHaveCount(4)
        ->and(collect(array_slice($rows, 1))->pluck(1)->unique()->all())->toBe([$first->id]);
    $this->get(route('admin.reports.index', [...$filters, 'event_type' => 'imports']))
        ->assertViewHas('activityLogs', fn ($page) => $page->total() === 1 && $page->first()['outcome'] === 'queued');
    $this->getJson(route('admin.reports.index', [...$filters, 'event_type' => 'navigation']))
        ->assertUnprocessable()->assertJsonValidationErrors('event_type');
    expect(DB::connection('central')->table('tenant_activity_logs')->count())->toBe(6);
});

test('activity pagination retains selected tenant and monitoring rejects nonadmins', function (): void {
    $tenant = reportTenant('monitoring-pages');
    $this->get(route('admin.reports.index'))->assertRedirect(route('admin.login'));
    foreach (range(1, 12) as $number) {
        DB::connection('central')->table('tenant_activity_logs')->insert([
            'tenant_id' => $tenant->id, 'actor_id' => 1, 'actor_name' => 'Pagination Operator',
            'actor_role' => 'shop_admin', 'category' => 'imports', 'action' => 'Import request '.$number,
            'route_name' => 'app.products.import', 'outcome' => 'queued', 'occurred_at' => '2026-10-17 10:00:00',
        ]);
    }
    $this->actingAs(reportAdmin(), 'central');
    $page = $this->get(route('admin.reports.index', ['tenant_id' => $tenant->id, 'event_type' => 'imports', 'per_page' => 10]))
        ->assertOk()->viewData('activityLogs');
    expect($page->total())->toBe(12)
        ->and($page->nextPageUrl())->toContain('tenant_id='.$tenant->id, 'event_type=imports');
    $this->get($page->nextPageUrl())->assertOk()
        ->assertViewHas('activityLogs', fn ($logs) => $logs->count() === 2);
    $staff = CentralUser::create(['name' => 'Not an admin', 'email' => 'monitoring-staff@example.test', 'password' => 'password', 'role' => 'cashier', 'is_active' => true]);
    $this->actingAs($staff, 'central')->withSession(['password_hash_central' => $staff->password])
        ->get(route('admin.reports.index'))->assertForbidden();
});

test('report-specific mobile controls stay scoped while workspace navigation is shared', function (): void {
    $tenant = reportTenant('monitoring-mobile');
    $this->actingAs(reportAdmin(), 'central');

    $this->get(route('admin.reports.index'))->assertOk()
        ->assertSee('data-mobile-reports', false)
        ->assertSee('reports-search', false)
        ->assertSee('reports-tenant-row', false)
        ->assertSee('aria-label="Close navigation"', false);
    $this->get(route('admin.reports.index', ['tenant_id' => $tenant->id]))->assertOk()
        ->assertSee('data-mobile-reports', false)
        ->assertSee('reports-metrics', false)
        ->assertSee('reports-filter-form', false)
        ->assertSee('reports-feed', false);
    $this->get(route('admin.dashboard'))->assertOk()
        ->assertDontSee('data-mobile-reports', false)
        ->assertSee('data-mobile-workspace', false)
        ->assertSee('aria-label="Close navigation"', false);
    $this->get(route('admin.tenants.index'))->assertOk()
        ->assertDontSee('data-mobile-reports', false);
});
