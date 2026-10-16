<?php

declare(strict_types=1);

namespace App\Services\Sandbox;

use App\Support\Tenancy\MySqlTenantIdentifier;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Symfony\Component\Process\Process;

final class SandboxDatabaseSnapshot
{
    /** @return array<string, array{count:int, sha256:string}> */
    public function fingerprints(string $database, bool $businessOnly = false): array
    {
        if ($database !== 'magjp_browser') {
            MySqlTenantIdentifier::assertDatabaseName($database);
        }
        $connection = DB::connection('tenant_provisioner');
        $tables = $connection->table('information_schema.tables')
            ->where('TABLE_SCHEMA', $database)->where('TABLE_TYPE', 'BASE TABLE')
            ->orderBy('TABLE_NAME')->pluck('TABLE_NAME');
        $fingerprints = [];
        foreach ($tables as $table) {
            if ($businessOnly && in_array($table, ['sessions', 'cache', 'cache_locks', 'jobs', 'failed_jobs'], true)) {
                continue;
            }
            MySqlTenantIdentifier::quoteIdentifier($table);
            $rowHashes = [];
            foreach ($connection->table($database.'.'.$table)->cursor() as $row) {
                $values = (array) $row;
                ksort($values);
                $rowHashes[] = hash('sha256', serialize($values));
            }
            sort($rowHashes, SORT_STRING);
            $fingerprints[$table] = ['count' => count($rowHashes), 'sha256' => hash('sha256', implode('', $rowHashes))];
        }

        return $fingerprints;
    }

    /** @return array{bytes:int, sha256:string} */
    public function backup(string $database, string $directory): array
    {
        MySqlTenantIdentifier::assertDatabaseName($database);
        if (! is_dir($directory) || ! chmod($directory, 0700)) {
            throw new RuntimeException('sandbox_backup_directory_invalid');
        }
        $credentialPath = $directory.'/mysql-private.cnf';
        $sqlPath = $directory.'/before.sql';
        if (file_exists($credentialPath) || file_exists($sqlPath)) {
            throw new RuntimeException('sandbox_backup_already_exists');
        }
        $configuration = config('database.connections.tenant_provisioner');
        $contents = "[client]\n";
        foreach (['host' => 'host', 'port' => 'port', 'user' => 'username', 'password' => 'password'] as $option => $field) {
            $value = (string) ($configuration[$field] ?? '');
            if (strpbrk($value, "\r\n\0") !== false) {
                throw new RuntimeException('sandbox_backup_credentials_invalid');
            }
            $contents .= $option.'="'.addcslashes($value, '\\"')."\"\n";
        }
        if (file_put_contents($credentialPath, $contents, LOCK_EX) === false || ! chmod($credentialPath, 0600)) {
            throw new RuntimeException('sandbox_backup_credentials_failed');
        }
        $output = fopen($sqlPath, 'xb');
        if ($output === false || ! chmod($sqlPath, 0600)) {
            @unlink($credentialPath);
            throw new RuntimeException('sandbox_backup_output_failed');
        }
        try {
            $process = new Process([
                '/usr/bin/mysqldump', '--defaults-extra-file='.$credentialPath,
                '--single-transaction', '--quick', '--skip-lock-tables', '--no-tablespaces',
                '--set-gtid-purged=OFF', '--column-statistics=0', $database,
            ]);
            $process->setTimeout(180);
            $exit = $process->run(function (string $type, string $buffer) use ($output): void {
                if ($type === Process::OUT && fwrite($output, $buffer) !== strlen($buffer)) {
                    throw new RuntimeException('sandbox_backup_write_failed');
                }
            });
            if ($exit !== 0) {
                throw new RuntimeException('sandbox_backup_dump_failed');
            }
        } finally {
            fclose($output);
            @unlink($credentialPath);
        }
        $bytes = filesize($sqlPath);
        $hash = hash_file('sha256', $sqlPath);
        if (! is_int($bytes) || $bytes === 0 || ! is_string($hash)) {
            throw new RuntimeException('sandbox_backup_verification_failed');
        }

        return ['bytes' => $bytes, 'sha256' => $hash];
    }
}
