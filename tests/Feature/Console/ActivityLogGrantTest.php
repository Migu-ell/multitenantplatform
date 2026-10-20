<?php

use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;

/** @return list<string> */
function activityRuntimeGrants(?string $activityGrant): array
{
    $account = '`central_web`@`172.28.0.0/255.255.255.0`';
    $grants = ['GRANT USAGE ON *.* TO '.$account];
    foreach (['users', 'tenants', 'domains', 'tenant_provisioning_attempts', 'tenant_database_credentials', 'tenant_data_copies', 'tenant_schema_deployments', 'jobs', 'failed_jobs', 'tenant_cutover_evidences'] as $table) {
        $grants[] = 'GRANT SELECT ON `central`.`'.$table.'` TO '.$account;
    }
    $grants[] = 'GRANT UPDATE (`password`, `remember_token`, `ui_theme`, `updated_at`) ON `central`.`users` TO '.$account;
    if ($activityGrant !== null) {
        $grants[] = 'GRANT '.$activityGrant.' ON `central`.`tenant_activity_logs` TO '.$account;
    }

    return $grants;
}

test('runtime grant audit requires precisely read and append access for activity logs', function (?string $grant, int $exitCode): void {
    $this->app->detectEnvironment(fn (): string => 'production');
    $connection = Mockery::mock(ConnectionInterface::class);
    $connection->shouldReceive('select')->once()->with('SHOW GRANTS FOR CURRENT_USER')
        ->andReturn(array_map(fn (string $line): object => (object) ['grant' => $line], activityRuntimeGrants($grant)));
    DB::shouldReceive('connection')->once()->with('central')->andReturn($connection);

    $this->artisan('production:verify-database-grants', ['--profile' => 'runtime'])
        ->assertExitCode($exitCode);
})->with([
    'read and append' => ['SELECT, INSERT', 0],
    'table missing' => [null, 1],
    'read only' => ['SELECT', 1],
    'append only' => ['INSERT', 1],
    'write or overwrite' => ['SELECT, INSERT, UPDATE', 1],
    'delete rows' => ['SELECT, INSERT, DELETE', 1],
]);
