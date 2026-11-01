<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

test('fresh central schema and an old populated schema converge without changing retained records', function (): void {
    $freshSchema = withDisposableSqlCacheCentral(function (): array {
        migrateSqlCacheCentral();
        expect(Schema::connection('central')->hasTable('cache'))->toBeFalse()
            ->and(Schema::connection('central')->hasTable('cache_locks'))->toBeFalse()
            ->and(Schema::connection('central')->hasTable('jobs'))->toBeTrue()
            ->and(Schema::connection('central')->hasTable('failed_jobs'))->toBeTrue()
            ->and(Schema::connection('central')->hasTable('password_reset_tokens'))->toBeTrue()
            ->and(Schema::connection('central')->hasTable('sessions'))->toBeTrue();

        return sqlCacheCentralSchema();
    });

    withDisposableSqlCacheCentral(function () use ($freshSchema): void {
        migrateSqlCacheCentral(includeRetirement: false);
        $schema = Schema::connection('central');
        $oldTables = [];
        foreach (['cache', 'cache_locks'] as $name) {
            expect($schema->hasTable($name))->toBeTrue();
            $oldTables[$name] = ['columns' => $schema->getColumns($name), 'indexes' => $schema->getIndexes($name)];
        }

        $connection = DB::connection('central');
        $now = time();
        $connection->table('jobs')->insert([
            'queue' => 'synthetic-retained', 'payload' => '{"synthetic":true}', 'attempts' => 0,
            'available_at' => $now, 'created_at' => $now,
        ]);
        $connection->table('failed_jobs')->insert([
            'uuid' => (string) Str::uuid(), 'connection' => 'central_database',
            'queue' => 'synthetic-retained', 'payload' => '{"synthetic":true}',
            'exception' => 'Synthetic retained failure',
        ]);
        $connection->table('password_reset_tokens')->insert([
            'email' => 'synthetic-cache@example.test', 'token' => 'synthetic-retained-token',
        ]);
        $connection->table('sessions')->insert([
            'id' => 'synthetic-retained-session', 'payload' => 'synthetic-retained-payload',
            'last_activity' => $now,
        ]);
        $retained = sqlCacheRetainedRows();

        expect(Artisan::call('migrate', [
            '--database' => 'central',
            '--path' => 'database/migrations/2026_10_28_125403_retire_unused_sql_cache_tables.php',
            '--force' => true,
        ]))->toBe(0);
        expect($schema->hasTable('cache'))->toBeFalse()
            ->and($schema->hasTable('cache_locks'))->toBeFalse()
            ->and(sqlCacheRetainedRows())->toBe($retained)
            ->and(sqlCacheCentralSchema())->toBe($freshSchema);

        $migration = sqlCacheRetirementMigration();
        $migration->down();
        foreach ($oldTables as $name => $definition) {
            expect($schema->getColumns($name))->toBe($definition['columns'])
                ->and($schema->getIndexes($name))->toBe($definition['indexes']);
        }
        expect(array_column($oldTables['cache']['columns'], 'name'))->toBe(['key', 'value', 'expiration'])
            ->and(array_column($oldTables['cache_locks']['columns'], 'name'))->toBe(['key', 'owner', 'expiration']);
        expect(fn () => $migration->down())->toThrow(RuntimeException::class, 'Cannot restore SQL cache tables over existing tables.');
        $migration->up();
        $migration->up();
        expect($schema->hasTable('cache'))->toBeFalse()
            ->and($schema->hasTable('cache_locks'))->toBeFalse()
            ->and(sqlCacheRetainedRows())->toBe($retained);
    });
});

test('retirement refuses records in either table before dropping either table, including expired records', function (): void {
    withDisposableSqlCacheCentral(function (): void {
        migrateSqlCacheCentral(includeRetirement: false);
        $schema = Schema::connection('central');
        $connection = DB::connection('central');
        $migration = sqlCacheRetirementMigration();

        foreach (['cache', 'cache_locks'] as $name) {
            $row = $name === 'cache'
                ? ['key' => 'synthetic-expired-cache', 'value' => 'synthetic', 'expiration' => 1]
                : ['key' => 'synthetic-expired-lock', 'owner' => 'synthetic-owner', 'expiration' => 1];
            $connection->table($name)->insert($row);
            expect(fn () => $migration->up())->toThrow(RuntimeException::class, 'Cannot retire SQL cache tables while records exist.')
                ->and($schema->hasTable('cache'))->toBeTrue()
                ->and($schema->hasTable('cache_locks'))->toBeTrue()
                ->and($connection->table($name)->where('key', $row['key'])->exists())->toBeTrue();
            $connection->table($name)->delete();
        }
    });
});

test('retirement refuses inbound foreign keys to either table before dropping either table', function (): void {
    withDisposableSqlCacheCentral(function (): void {
        migrateSqlCacheCentral(includeRetirement: false);
        $schema = Schema::connection('central');
        $migration = sqlCacheRetirementMigration();

        foreach (['cache', 'cache_locks'] as $name) {
            $dependent = 'synthetic_'.$name.'_dependents';
            $schema->create($dependent, function (Blueprint $table) use ($name): void {
                $table->id();
                $table->string('cache_key');
                $table->foreign('cache_key')->references('key')->on($name);
            });
            expect(fn () => $migration->up())->toThrow(RuntimeException::class, 'Cannot retire SQL cache tables with external foreign key dependencies.')
                ->and($schema->hasTable('cache'))->toBeTrue()
                ->and($schema->hasTable('cache_locks'))->toBeTrue();
            $schema->drop($dependent);
        }

        withDisposableSqlCacheShadow(function (string $shadow) use ($migration, $schema): void {
            Schema::connection($shadow)->create('synthetic_cross_cache_dependents', function (Blueprint $table): void {
                $table->id();
                $table->string('cache_key');
                $table->foreign('cache_key')->references('key')
                    ->on(DB::connection('central')->getDatabaseName().'.cache_locks');
            });
            expect(fn () => $migration->up())->toThrow(RuntimeException::class, 'Cannot retire SQL cache tables with external foreign key dependencies.')
                ->and($schema->hasTable('cache'))->toBeTrue()
                ->and($schema->hasTable('cache_locks'))->toBeTrue();
        });
    });
});

test('partial retirement can retry and rollback refuses an occupied name before creating the other table', function (): void {
    withDisposableSqlCacheCentral(function (): void {
        migrateSqlCacheCentral(includeRetirement: false);
        $schema = Schema::connection('central');
        $migration = sqlCacheRetirementMigration();
        foreach (['cache', 'cache_locks'] as $missing) {
            $schema->drop($missing);
            $migration->up();
            expect($schema->hasTable('cache'))->toBeFalse()
                ->and($schema->hasTable('cache_locks'))->toBeFalse();
            $migration->down();
            expect($schema->hasTable('cache'))->toBeTrue()
                ->and($schema->hasTable('cache_locks'))->toBeTrue();
        }

        $migration->up();
        foreach (['cache', 'cache_locks'] as $occupied) {
            $schema->create($occupied, function (Blueprint $table): void {
                $table->string('key')->primary();
            });
            expect(fn () => $migration->down())->toThrow(RuntimeException::class, 'Cannot restore SQL cache tables over existing tables.');
            expect($schema->hasTable($occupied))->toBeTrue()
                ->and($schema->hasTable($occupied === 'cache' ? 'cache_locks' : 'cache'))->toBeFalse();
            $schema->drop($occupied);
        }
        $migration->down();
    });
});

test('retirement targets central even when another database is the default', function (): void {
    withDisposableSqlCacheCentral(function (): void {
        migrateSqlCacheCentral(includeRetirement: false);
        $migration = sqlCacheRetirementMigration();
        withDisposableSqlCacheShadow(function (string $shadow) use ($migration): void {
            foreach (['cache', 'cache_locks'] as $name) {
                Schema::connection($shadow)->create($name, function (Blueprint $table): void {
                    $table->string('key')->primary();
                    $table->string('value');
                });
                DB::connection($shadow)->table($name)->insert(['key' => 'sentinel', 'value' => 'synthetic-shadow']);
            }
            $originalDefault = DB::getDefaultConnection();
            try {
                DB::setDefaultConnection($shadow);
                $migration->up();
                $migration->down();
                $migration->up();
            } finally {
                DB::setDefaultConnection($originalDefault);
            }

            expect(Schema::connection('central')->hasTable('cache'))->toBeFalse()
                ->and(Schema::connection('central')->hasTable('cache_locks'))->toBeFalse();
            foreach (['cache', 'cache_locks'] as $name) {
                expect(DB::connection($shadow)->table($name)->pluck('value')->all())->toBe(['synthetic-shadow']);
            }
        });
    });
});

function withDisposableSqlCacheCentral(callable $callback): mixed
{
    assertDestructiveTestEnvironment();
    $database = 'testing_sql_cache_retirement_'.Str::lower(Str::random(12));
    $quoted = '`'.$database.'`';
    $administrator = DB::connection('tenant_provisioner');
    $original = config('database.connections.central');
    try {
        $administrator->statement("CREATE DATABASE {$quoted}");
        $connection = $original;
        unset($connection['url']);
        $connection['database'] = $database;
        DB::purge('central');
        config()->set('database.connections.central', $connection);

        return $callback();
    } finally {
        DB::setDefaultConnection('central');
        DB::purge('central');
        config()->set('database.connections.central', $original);
        $administrator->statement("DROP DATABASE IF EXISTS {$quoted}");
        DB::purge('central');
    }
}

function migrateSqlCacheCentral(bool $includeRetirement = true): void
{
    $paths = glob(database_path('migrations/*_*.php'));
    if ($paths === false) {
        throw new RuntimeException('Central migration files are unavailable.');
    }
    if (! $includeRetirement) {
        $paths = array_values(array_filter($paths, fn (string $path): bool => basename($path) !== '2026_10_28_125403_retire_unused_sql_cache_tables.php'));
    }
    expect(Artisan::call('migrate', [
        '--database' => 'central', '--path' => $paths, '--realpath' => true, '--force' => true,
    ]))->toBe(0);
}

function sqlCacheRetainedRows(): array
{
    $connection = DB::connection('central');

    return [
        'jobs' => $connection->table('jobs')->orderBy('id')->get()->map(fn ($row): array => (array) $row)->all(),
        'failed_jobs' => $connection->table('failed_jobs')->orderBy('id')->get()->map(fn ($row): array => (array) $row)->all(),
        'password_reset_tokens' => $connection->table('password_reset_tokens')->orderBy('email')->get()->map(fn ($row): array => (array) $row)->all(),
        'sessions' => $connection->table('sessions')->orderBy('id')->get()->map(fn ($row): array => (array) $row)->all(),
    ];
}

function sqlCacheCentralSchema(): array
{
    $schema = Schema::connection('central');
    $tables = array_column($schema->getTables(), 'name');
    sort($tables);
    $result = [];
    foreach ($tables as $table) {
        if ($table === 'migrations') {
            continue;
        }
        $result[$table] = [
            'columns' => $schema->getColumns($table),
            'indexes' => $schema->getIndexes($table),
        ];
    }

    return $result;
}

function withDisposableSqlCacheShadow(callable $callback): mixed
{
    $database = 'testing_sql_cache_shadow_'.Str::lower(Str::random(12));
    $quoted = '`'.$database.'`';
    $name = 'sql_cache_retirement_shadow';
    $administrator = DB::connection('tenant_provisioner');
    $original = config("database.connections.{$name}");
    $connection = config('database.connections.central');
    unset($connection['url']);
    $connection['database'] = $database;
    try {
        $administrator->statement("CREATE DATABASE {$quoted}");
        config()->set("database.connections.{$name}", $connection);
        DB::purge($name);

        return $callback($name);
    } finally {
        DB::setDefaultConnection('central');
        DB::purge($name);
        config()->set("database.connections.{$name}", $original);
        $administrator->statement("DROP DATABASE IF EXISTS {$quoted}");
    }
}

function sqlCacheRetirementMigration(): object
{
    return require database_path('migrations/2026_10_28_125403_retire_unused_sql_cache_tables.php');
}
