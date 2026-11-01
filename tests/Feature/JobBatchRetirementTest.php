<?php

declare(strict_types=1);

use Illuminate\Bus\BatchRepository;
use Illuminate\Bus\DatabaseBatchRepository;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\Support\JobBatchRetirementProbe;

test('fresh central migration retires only Laravel batch storage and an old empty schema upgrades', function (): void {
    $freshSchema = withDisposableJobBatchCentral(function (): array {
        migrateJobBatchCentral();
        expect(Schema::connection('central')->hasTable('job_batches'))->toBeFalse()
            ->and(Schema::connection('central')->hasTable('jobs'))->toBeTrue()
            ->and(Schema::connection('central')->hasTable('failed_jobs'))->toBeTrue()
            ->and(Schema::connection('central')->hasTable('password_reset_tokens'))->toBeTrue();

        return jobBatchCentralSchema();
    });

    withDisposableJobBatchCentral(function () use ($freshSchema): void {
        migrateJobBatchCentral(includeRetirement: false);
        expect(Schema::connection('central')->hasTable('job_batches'))->toBeTrue()
            ->and(Schema::connection('central')->hasTable('jobs'))->toBeTrue()
            ->and(Schema::connection('central')->hasTable('failed_jobs'))->toBeTrue()
            ->and(Schema::connection('central')->hasTable('password_reset_tokens'))->toBeTrue();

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
            'email' => 'synthetic-retained@example.test', 'token' => 'synthetic-retained-token',
        ]);
        $retained = jobBatchRetainedRows();
        $oldColumns = Schema::connection('central')->getColumns('job_batches');
        $oldIndexes = Schema::connection('central')->getIndexes('job_batches');

        expect(Artisan::call('migrate', [
            '--database' => 'central',
            '--path' => 'database/migrations/2026_10_28_102948_retire_unused_job_batches_table.php',
            '--force' => true,
        ]))->toBe(0);
        expect(Schema::connection('central')->hasTable('job_batches'))->toBeFalse()
            ->and(jobBatchRetainedRows())->toBe($retained)
            ->and(jobBatchCentralSchema())->toBe($freshSchema);

        $migration = jobBatchRetirementMigration();
        $migration->down();
        expect(Schema::connection('central')->getColumns('job_batches'))->toBe($oldColumns)
            ->and(Schema::connection('central')->getIndexes('job_batches'))->toBe($oldIndexes);
        expect(array_column($oldColumns, 'name'))->toBe([
            'id', 'name', 'total_jobs', 'pending_jobs', 'failed_jobs', 'failed_job_ids',
            'options', 'cancelled_at', 'created_at', 'finished_at',
        ]);
        expect(fn () => $migration->down())->toThrow(RuntimeException::class, 'Cannot restore job batches over an existing table.');
        $migration->up();
        $migration->down();
        expect(Schema::connection('central')->getColumns('job_batches'))->toBe($oldColumns)
            ->and(Schema::connection('central')->getIndexes('job_batches'))->toBe($oldIndexes);
        $migration->up();
        $migration->up();
        expect(Schema::connection('central')->hasTable('job_batches'))->toBeFalse()
            ->and(jobBatchRetainedRows())->toBe($retained);
    });
});

test('retirement preserves old batch rows and refuses inbound foreign keys', function (): void {
    withDisposableJobBatchCentral(function (): void {
        migrateJobBatchCentral();
        $migration = jobBatchRetirementMigration();
        $migration->down();

        DB::connection('central')->table('job_batches')->insert([
            'id' => 'synthetic-old-batch',
            'name' => 'Synthetic old batch',
            'total_jobs' => 1,
            'pending_jobs' => 1,
            'failed_jobs' => 0,
            'failed_job_ids' => '[]',
            'created_at' => time(),
        ]);
        expect(fn () => $migration->up())->toThrow(RuntimeException::class, 'Cannot retire job batches while records exist.')
            ->and(DB::connection('central')->table('job_batches')->where('id', 'synthetic-old-batch')->exists())->toBeTrue();
        DB::connection('central')->table('job_batches')->delete();

        foreach (['completed', 'cancelled'] as $state) {
            DB::connection('central')->table('job_batches')->insert([
                'id' => 'synthetic-'.$state.'-batch', 'name' => 'Synthetic '.$state.' batch',
                'total_jobs' => 1, 'pending_jobs' => 0, 'failed_jobs' => 0,
                'failed_job_ids' => '[]', 'created_at' => time(),
                'finished_at' => $state === 'completed' ? time() : null,
                'cancelled_at' => $state === 'cancelled' ? time() : null,
            ]);
            expect(fn () => $migration->up())->toThrow(RuntimeException::class, 'Cannot retire job batches while records exist.')
                ->and(DB::connection('central')->table('job_batches')->where('id', 'synthetic-'.$state.'-batch')->exists())->toBeTrue();
            DB::connection('central')->table('job_batches')->delete();
        }

        Schema::connection('central')->create('synthetic_batch_dependents', function (Blueprint $table): void {
            $table->id();
            $table->string('batch_id');
            $table->foreign('batch_id')->references('id')->on('job_batches');
        });
        expect(fn () => $migration->up())->toThrow(RuntimeException::class, 'Cannot retire job batches with external foreign key dependencies.')
            ->and(Schema::connection('central')->hasTable('job_batches'))->toBeTrue();
        Schema::connection('central')->drop('synthetic_batch_dependents');

        withDisposableJobBatchShadow(function (string $shadow) use ($migration): void {
            Schema::connection($shadow)->create('synthetic_cross_batch_dependents', function (Blueprint $table): void {
                $table->id();
                $table->string('batch_id');
                $table->foreign('batch_id')->references('id')
                    ->on(DB::connection('central')->getDatabaseName().'.job_batches');
            });
            expect(fn () => $migration->up())->toThrow(RuntimeException::class, 'Cannot retire job batches with external foreign key dependencies.')
                ->and(Schema::connection('central')->hasTable('job_batches'))->toBeTrue();
        });
    });
});

test('retirement always targets central when another database is the default', function (): void {
    withDisposableJobBatchCentral(function (): void {
        migrateJobBatchCentral();
        $migration = jobBatchRetirementMigration();
        $migration->down();
        withDisposableJobBatchShadow(function (string $shadow) use ($migration): void {
            Schema::connection($shadow)->create('job_batches', function (Blueprint $table): void {
                $table->string('id')->primary();
                $table->string('name');
            });
            DB::connection($shadow)->table('job_batches')->insert(['id' => 'sentinel', 'name' => 'Synthetic sentinel']);
            $originalDefault = DB::getDefaultConnection();
            try {
                DB::setDefaultConnection($shadow);
                $migration->up();
                $migration->down();
                $migration->up();
            } finally {
                DB::setDefaultConnection($originalDefault);
            }

            expect(Schema::connection('central')->hasTable('job_batches'))->toBeFalse()
                ->and(DB::connection($shadow)->table('job_batches')->pluck('name')->all())->toBe(['Synthetic sentinel']);
        });

        expect(Schema::connection('central')->hasTable('job_batches'))->toBeFalse()
            ->and(Schema::connection('central')->hasTable('jobs'))->toBeTrue();
    });
});

test('retired batch APIs fail before SQL while ordinary central jobs and failed job logging still work', function (): void {
    withDisposableJobBatchCentral(function (): void {
        migrateJobBatchCentral();
        expect(config('queue.batching'))->toBeNull();

        $batchQueries = [];
        DB::connection('central')->listen(function ($query) use (&$batchQueries): void {
            if (str_contains($query->sql, 'job_batches')) {
                $batchQueries[] = $query->sql;
            }
        });
        expect(fn () => Bus::findBatch('synthetic-missing-batch'))
            ->toThrow(LogicException::class, 'Laravel job batching is retired; use individual queued jobs.');
        expect(fn () => app(BatchRepository::class))
            ->toThrow(LogicException::class, 'Laravel job batching is retired; use individual queued jobs.');
        expect(fn () => app(DatabaseBatchRepository::class))
            ->toThrow(LogicException::class, 'Laravel job batching is retired; use individual queued jobs.');
        expect(fn () => Bus::batch([])->dispatch())
            ->toThrow(LogicException::class, 'Laravel job batching is retired; use individual queued jobs.');
        expect($batchQueries)->toBe([]);

        $email = 'synthetic-'.Str::lower(Str::random(12)).'@example.test';
        Queue::connection('central_database')->push(new JobBatchRetirementProbe($email), '', 'retirement-probe');
        expect(Artisan::call('queue:work', [
            'connection' => 'central_database', '--queue' => 'retirement-probe',
            '--once' => true, '--tries' => 1, '--sleep' => 0,
        ]))->toBe(0);
        expect(DB::connection('central')->table('password_reset_tokens')->where('email', $email)->exists())->toBeTrue()
            ->and(DB::connection('central')->table('jobs')->count())->toBe(0);

        Queue::connection('central_database')->push(new JobBatchRetirementProbe($email, true), '', 'retirement-probe');
        Artisan::call('queue:work', [
            'connection' => 'central_database', '--queue' => 'retirement-probe',
            '--once' => true, '--tries' => 1, '--sleep' => 0,
        ]);
        expect(DB::connection('central')->table('failed_jobs')->count())->toBe(1)
            ->and(DB::connection('central')->table('jobs')->count())->toBe(0)
            ->and($batchQueries)->toBe([]);
    });
});

test('retired repositories also win when resolved before the bus dispatcher', function (): void {
    expect(fn () => app(DatabaseBatchRepository::class))
        ->toThrow(LogicException::class, 'Laravel job batching is retired; use individual queued jobs.');
    expect(fn () => app(BatchRepository::class))
        ->toThrow(LogicException::class, 'Laravel job batching is retired; use individual queued jobs.');
    expect(fn () => Bus::findBatch('synthetic-missing-batch'))
        ->toThrow(LogicException::class, 'Laravel job batching is retired; use individual queued jobs.');
});

function withDisposableJobBatchCentral(callable $callback): mixed
{
    assertDestructiveTestEnvironment();
    $database = 'testing_job_batch_retirement_'.Str::lower(Str::random(12));
    $quoted = '`'.$database.'`';
    $administrator = DB::connection('tenant_provisioner');
    $original = config('database.connections.central');
    $originalFailed = config('queue.failed.database');
    try {
        $administrator->statement("CREATE DATABASE {$quoted}");
        $connection = $original;
        unset($connection['url']);
        $connection['database'] = $database;
        DB::purge('central');
        config()->set('database.connections.central', $connection);
        config()->set('queue.failed.database', 'central');

        return $callback();
    } finally {
        DB::setDefaultConnection('central');
        DB::purge('central');
        config()->set('database.connections.central', $original);
        config()->set('queue.failed.database', $originalFailed);
        $administrator->statement("DROP DATABASE IF EXISTS {$quoted}");
        DB::purge('central');
    }
}

function migrateJobBatchCentral(bool $includeRetirement = true): void
{
    $paths = glob(database_path('migrations/*_*.php'));
    if ($paths === false) {
        throw new RuntimeException('Central migration files are unavailable.');
    }
    if (! $includeRetirement) {
        $paths = array_values(array_filter($paths, fn (string $path): bool => basename($path) !== '2026_10_28_102948_retire_unused_job_batches_table.php'));
    }
    expect(Artisan::call('migrate', [
        '--database' => 'central',
        '--path' => $paths,
        '--realpath' => true,
        '--force' => true,
    ]))->toBe(0);
}

function jobBatchRetainedRows(): array
{
    $connection = DB::connection('central');

    return [
        'jobs' => $connection->table('jobs')->orderBy('id')->get()->map(fn ($row): array => (array) $row)->all(),
        'failed_jobs' => $connection->table('failed_jobs')->orderBy('id')->get()->map(fn ($row): array => (array) $row)->all(),
        'password_reset_tokens' => $connection->table('password_reset_tokens')->orderBy('email')->get()->map(fn ($row): array => (array) $row)->all(),
    ];
}

function jobBatchCentralSchema(): array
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

function withDisposableJobBatchShadow(callable $callback): mixed
{
    $database = 'testing_job_batch_shadow_'.Str::lower(Str::random(12));
    $quoted = '`'.$database.'`';
    $name = 'job_batch_retirement_shadow';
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

function jobBatchRetirementMigration(): object
{
    return require database_path('migrations/2026_10_28_102948_retire_unused_job_batches_table.php');
}
