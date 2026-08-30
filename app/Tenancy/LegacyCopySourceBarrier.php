<?php

declare(strict_types=1);

namespace App\Tenancy;

use App\Services\Tenancy\TenantCopyManifest;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

final class LegacyCopySourceBarrier
{
    private const CONNECTION = 'legacy_copy_barrier';

    private bool $active = false;

    private ?int $connectionId = null;

    public function __construct(private readonly TenantCopyManifest $manifest) {}

    public function run(callable $callback): mixed
    {
        if ($this->active) {
            throw new RuntimeException('Legacy copy source barrier cannot be nested.');
        }

        $source = config('database.connections.legacy_copy_source');
        if (! is_array($source) || array_key_exists('url', $source)) {
            throw new RuntimeException('Legacy copy source barrier configuration is invalid.');
        }

        $original = config('database.connections.'.self::CONNECTION);
        DB::purge(self::CONNECTION);
        config()->set('database.connections.'.self::CONNECTION, $source);
        $connection = null;

        $result = null;
        $callbackException = null;
        $releaseException = null;

        try {
            $connection = DB::connection(self::CONNECTION);
            $connection->disableQueryLog();
            $this->assertCentralTarget($connection);
            $timeout = (int) config('tenancy.legacy_copy_barrier_timeout', 10);
            if ($timeout < 1 || $timeout > 60) {
                throw new RuntimeException('Legacy copy source barrier timeout is invalid.');
            }

            $connection->statement("SET SESSION lock_wait_timeout = {$timeout}");
            $connection->unprepared('LOCK TABLES '.$this->lockList($connection));
            $identity = $connection->selectOne('SELECT CONNECTION_ID() AS connection_id');
            $this->connectionId = (int) ($identity->connection_id ?? 0);
            $this->active = $this->connectionId > 0;
            $this->assertHeld();
            $result = $callback();
            $this->assertHeld();
        } catch (Throwable $exception) {
            $callbackException = $exception;
        }

        if ($connection instanceof Connection) {
            try {
                $this->assertHeld();
                if (! $connection->unprepared('UNLOCK TABLES')) {
                    throw new RuntimeException('Legacy copy source barrier could not be released.');
                }
            } catch (Throwable $exception) {
                $releaseException = $exception;
            }
        }

        $this->active = false;
        $this->connectionId = null;
        DB::purge(self::CONNECTION);
        config()->set('database.connections.'.self::CONNECTION, $original);

        if ($callbackException !== null) {
            throw $callbackException;
        }

        if ($releaseException !== null) {
            throw $releaseException;
        }

        return $result;
    }

    public function assertHeld(): void
    {
        if (! $this->active || $this->connectionId === null) {
            throw new RuntimeException('Legacy copy source barrier is not active.');
        }

        try {
            $identity = DB::connection(self::CONNECTION)
                ->selectOne('SELECT CONNECTION_ID() AS connection_id');
        } catch (Throwable $exception) {
            throw new RuntimeException(
                'Legacy copy source barrier ownership was lost.',
                previous: $exception,
            );
        }

        if ((int) ($identity->connection_id ?? 0) !== $this->connectionId) {
            throw new RuntimeException('Legacy copy source barrier ownership was lost.');
        }
    }

    private function assertCentralTarget(Connection $connection): void
    {
        $expected = config('database.connections.central.database');
        $selected = $connection->selectOne('SELECT DATABASE() AS database_name');

        if ($connection->getDriverName() !== 'mysql'
            || ! is_string($expected)
            || $expected === ''
            || ! hash_equals($expected, $connection->getDatabaseName())
            || ! hash_equals($expected, (string) ($selected->database_name ?? ''))
        ) {
            throw new RuntimeException('Legacy copy source barrier reached an unexpected database.');
        }
    }

    private function lockList(Connection $connection): string
    {
        $database = $this->quoteIdentifier($connection->getDatabaseName());

        return collect($this->manifest->tables())
            ->map(fn (string $table): string => $database.'.'.$this->quoteIdentifier($table).' READ')
            ->implode(', ');
    }

    private function quoteIdentifier(string $identifier): string
    {
        if (preg_match('/\A[a-zA-Z0-9_]+\z/D', $identifier) !== 1) {
            throw new RuntimeException('Legacy copy barrier identifier is invalid.');
        }

        return '`'.$identifier.'`';
    }
}
