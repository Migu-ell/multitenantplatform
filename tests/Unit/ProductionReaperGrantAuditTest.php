<?php

use App\Console\Commands\VerifyProductionDatabaseGrants;

function verifyProductionReaperGrants(string $grants): void
{
    $verifier = new VerifyProductionDatabaseGrants;
    $method = new ReflectionMethod($verifier, 'assertReaperGrants');
    $method->invoke($verifier, $grants);
}

test('production reaper accepts its required global grants', function (string $grants) {
    verifyProductionReaperGrants($grants);
    expect(true)->toBeTrue();
})->with([
    'MySQL split static and dynamic rows' => [
        'GRANT PROCESS ON *.* TO `tenant_session_reaper`@`10.249.53.0/255.255.255.0`'."\n".
        'GRANT CONNECTION_ADMIN ON *.* TO `tenant_session_reaper`@`10.249.53.0/255.255.255.0`',
    ],
    'combined privileges' => [
        'GRANT PROCESS, CONNECTION_ADMIN ON *.* TO `tenant_session_reaper`@`localhost`',
    ],
    'optional global usage row' => [
        'GRANT USAGE ON *.* TO `tenant_session_reaper`@`localhost`'."\n".
        'GRANT PROCESS, CONNECTION_ADMIN ON *.* TO `tenant_session_reaper`@`localhost`',
    ],
]);

test('production reaper refuses unexpected privileges scopes identities and delegation', function (string $grants) {
    expect(fn () => verifyProductionReaperGrants($grants))->toThrow(RuntimeException::class);
})->with([
    'global data read' => ['GRANT PROCESS, CONNECTION_ADMIN, SELECT ON *.* TO `tenant_session_reaper`@`localhost`'],
    'global create user' => ['GRANT PROCESS, CONNECTION_ADMIN, CREATE USER ON *.* TO `tenant_session_reaper`@`localhost`'],
    'global super' => ['GRANT PROCESS, CONNECTION_ADMIN, SUPER ON *.* TO `tenant_session_reaper`@`localhost`'],
    'all privileges' => ['GRANT ALL PRIVILEGES ON *.* TO `tenant_session_reaper`@`localhost`'],
    'tenant scope' => ['GRANT PROCESS, CONNECTION_ADMIN ON `tenant_demo`.* TO `tenant_session_reaper`@`localhost`'],
    'central table scope' => ['GRANT PROCESS, CONNECTION_ADMIN ON `central`.`tenants` TO `tenant_session_reaper`@`localhost`'],
    'extra database grant row' => [
        'GRANT PROCESS, CONNECTION_ADMIN ON *.* TO `tenant_session_reaper`@`localhost`'."\n".
        'GRANT SELECT ON `tenant_demo`.* TO `tenant_session_reaper`@`localhost`',
    ],
    'wrong username prefix' => ['GRANT PROCESS, CONNECTION_ADMIN ON *.* TO `other_tenant_session_reaper`@`localhost`'],
    'wrong username suffix' => ['GRANT PROCESS, CONNECTION_ADMIN ON *.* TO `tenant_session_reaper_extra`@`localhost`'],
    'grant option' => ['GRANT PROCESS, CONNECTION_ADMIN ON *.* TO `tenant_session_reaper`@`localhost` WITH GRANT OPTION'],
    'dynamic privilege grant option' => [
        'GRANT PROCESS ON *.* TO `tenant_session_reaper`@`localhost`'."\n".
        'GRANT CONNECTION_ADMIN ON *.* TO `tenant_session_reaper`@`localhost` WITH GRANT OPTION',
    ],
    'missing connection administration' => ['GRANT PROCESS ON *.* TO `tenant_session_reaper`@`localhost`'],
    'missing process inspection' => ['GRANT CONNECTION_ADMIN ON *.* TO `tenant_session_reaper`@`localhost`'],
    'role delegation' => [
        'GRANT PROCESS, CONNECTION_ADMIN ON *.* TO `tenant_session_reaper`@`localhost`'."\n".
        'GRANT `extra_role`@`localhost` TO `tenant_session_reaper`@`localhost`',
    ],
]);
