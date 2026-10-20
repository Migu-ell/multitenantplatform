<?php

use App\Services\Tenancy\TenantCopyManifest;
use App\Services\Tenancy\TenantCopyOwnershipGate;
use App\Services\Tenancy\TenantCopyPreflight;
use App\Services\Tenancy\TenantCopyVerifier;
use Illuminate\Support\Facades\DB;

/** @return array<string, mixed> */
function themeCopyColumn(string $name, string $type, bool $nullable = false): array
{
    return [
        'name' => $name,
        'type_name' => explode('(', $type, 2)[0],
        'type' => $type,
        'nullable' => $nullable,
        'default' => null,
        'auto_increment' => false,
        'generation' => null,
    ];
}

/**
 * Keep the test focused on users; other legacy copy tables have pre-existing
 * schema differences unrelated to the central admin appearance setting.
 *
 * @param  list<array<string, mixed>>  $sourceColumns
 * @param  list<array<string, mixed>>  $targetColumns
 */
function themeCopyPreflight(array $sourceColumns, array $targetColumns): TenantCopyPreflight
{
    $manifest = Mockery::mock(TenantCopyManifest::class)->makePartial();
    $manifest->shouldReceive('tables')->andReturn(['users']);
    $manifest->shouldReceive('targetOnlyTables')->andReturn([]);

    $sourceSchema = Mockery::mock();
    $sourceSchema->shouldReceive('getColumns')->with('users')->andReturn($sourceColumns);
    $targetSchema = Mockery::mock();
    $targetSchema->shouldReceive('hasTable')->with('users')->andReturn(true);
    $targetSchema->shouldReceive('getColumns')->with('users')->andReturn($targetColumns);

    $source = Mockery::mock();
    $source->shouldReceive('getSchemaBuilder')->andReturn($sourceSchema);
    $target = Mockery::mock();
    $target->shouldReceive('getSchemaBuilder')->andReturn($targetSchema);
    DB::shouldReceive('connection')->with('central')->andReturn($source);
    DB::shouldReceive('connection')->with('tenant')->andReturn($target);

    return new TenantCopyPreflight(
        $manifest,
        new TenantCopyVerifier($manifest),
        new TenantCopyOwnershipGate($manifest),
    );
}

/** @return list<array<string, mixed>> */
function themeCopySourceColumns(): array
{
    return [
        themeCopyColumn('id', 'bigint unsigned'),
        themeCopyColumn('tenant_id', 'varchar(255)', true),
        themeCopyColumn('name', 'varchar(255)'),
        themeCopyColumn('ui_theme', 'varchar(32)', true),
    ];
}

/** @return list<array<string, mixed>> */
function themeCopyTargetColumns(): array
{
    return [
        themeCopyColumn('id', 'bigint unsigned'),
        themeCopyColumn('name', 'varchar(255)'),
    ];
}

test('preflight accepts a nullable central admin theme absent from tenant users', function (): void {
    themeCopyPreflight(themeCopySourceColumns(), themeCopyTargetColumns())->inspectTarget();
    expect(true)->toBeTrue();
});

test('preflight accepts frozen source users that predate admin themes', function (): void {
    themeCopyPreflight(array_slice(themeCopySourceColumns(), 0, 3), themeCopyTargetColumns())->inspectTarget();
    expect(true)->toBeTrue();
});

test('preflight rejects incompatible central admin theme metadata', function (array $changes): void {
    $source = themeCopySourceColumns();
    $source[3] = array_replace($source[3], $changes);

    expect(fn () => themeCopyPreflight($source, themeCopyTargetColumns())->inspectTarget())
        ->toThrow(RuntimeException::class, 'Central source metadata [users.ui_theme] is incompatible.');
})->with([
    'wrong type' => [['type' => 'varchar(64)']],
    'not nullable' => [['nullable' => false]],
    'non-null default' => [['default' => 'midnight']],
    'generated' => [['generation' => 'ALWAYS']],
]);

test('preflight rejects unexpected source user columns', function (): void {
    $source = [...themeCopySourceColumns(), themeCopyColumn('unexpected', 'varchar(32)', true)];

    expect(fn () => themeCopyPreflight($source, themeCopyTargetColumns())->inspectTarget())
        ->toThrow(RuntimeException::class, 'Source and destination schemas differ for [users].');
});

test('preflight rejects an admin theme column in tenant users', function (): void {
    $target = [...themeCopyTargetColumns(), themeCopyColumn('ui_theme', 'varchar(32)', true)];

    expect(fn () => themeCopyPreflight(themeCopySourceColumns(), $target)->inspectTarget())
        ->toThrow(RuntimeException::class, 'Source and destination schemas differ for [users].');
});
