<?php

declare(strict_types=1);

namespace App\Support\Tenancy;

use Illuminate\Database\Connection;

final class MySqlConnectionTarget
{
    public static function matches(
        Connection $connection,
        string $expectedConnectionName,
        string $expectedDatabase,
    ): bool {
        if ($expectedDatabase === ''
            || ! hash_equals($expectedConnectionName, (string) $connection->getName())
            || ! hash_equals($expectedDatabase, $connection->getDatabaseName())
        ) {
            return false;
        }

        $selected = $connection->selectOne('SELECT DATABASE() AS database_name');
        $liveDatabase = (string) ($selected->database_name ?? '');

        return $liveDatabase !== '' && hash_equals($expectedDatabase, $liveDatabase);
    }
}
