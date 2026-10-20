<?php

use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;

test('runtime grant verification requires the personal theme column grant', function (bool $includeTheme): void {
    $this->app->detectEnvironment(fn (): string => 'production');
    $account = '`central_web`@`172.28.0.0/255.255.255.0`';
    $grants = ['GRANT USAGE ON *.* TO '.$account];
    foreach (['users', 'tenants', 'domains', 'tenant_provisioning_attempts', 'tenant_database_credentials', 'tenant_data_copies', 'tenant_schema_deployments', 'jobs', 'failed_jobs', 'tenant_cutover_evidences'] as $table) {
        $grants[] = 'GRANT SELECT ON `central`.`'.$table.'` TO '.$account;
    }
    $columns = $includeTheme ? '`password`, `remember_token`, `ui_theme`, `updated_at`' : '`password`, `remember_token`, `updated_at`';
    $grants[] = 'GRANT UPDATE ('.$columns.') ON `central`.`users` TO '.$account;
    $connection = Mockery::mock(ConnectionInterface::class);
    $connection->shouldReceive('select')->once()->with('SHOW GRANTS FOR CURRENT_USER')
        ->andReturn(array_map(fn (string $grant): object => (object) ['grant' => $grant], $grants));
    DB::shouldReceive('connection')->once()->with('central')->andReturn($connection);

    $this->artisan('production:verify-database-grants', ['--profile' => 'runtime'])
        ->assertExitCode($includeTheme ? 0 : 1);
})->with([true, false]);
