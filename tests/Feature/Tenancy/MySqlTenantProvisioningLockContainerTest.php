<?php

use App\Actions\Tenancy\CopyLegacyTenantData;
use App\Actions\Tenancy\DeployTenantSchema as DeployTenantSchemaAction;
use App\Actions\Tenancy\ProvisionTenant;
use App\Console\Commands\CopyCentralTenantData;
use App\Console\Commands\DeployTenantSchema;
use App\Enums\ProvisioningErrorCode;
use App\Exceptions\TenantProvisioningException;
use App\Models\Tenant;
use App\Tenancy\MySqlTenantProvisioningLock;
use App\Tenancy\ScopedIssuedTenantConnection;

test('the resolved lifecycle graph shares one process lock instance', function (): void {
    $lock = app(MySqlTenantProvisioningLock::class);

    expect(app(MySqlTenantProvisioningLock::class))->toBe($lock)
        ->and(lifecycleLockPrivateProperty(app(ProvisionTenant::class), 'provisioningLock'))->toBe($lock)
        ->and(lifecycleLockPrivateProperty(app(ScopedIssuedTenantConnection::class), 'provisioningLock'))->toBe($lock)
        ->and(lifecycleLockPrivateProperty(app(DeployTenantSchemaAction::class), 'provisioningLock'))->toBe($lock)
        ->and(lifecycleLockPrivateProperty(app(CopyLegacyTenantData::class), 'provisioningLock'))->toBe($lock)
        ->and(lifecycleLockPrivateProperty(app(DeployTenantSchema::class), 'lifecycleLock'))->toBe($lock)
        ->and(lifecycleLockPrivateProperty(app(CopyCentralTenantData::class), 'lifecycleLock'))->toBe($lock);
});

test('global and tenant lock state is shared across the resolved lifecycle graph', function (): void {
    $tenant = new Tenant(['id' => 'shared-lock-state']);
    $sharedStateVerified = false;
    $commandLock = lifecycleLockPrivateProperty(
        app(DeployTenantSchema::class),
        'lifecycleLock',
    );
    $actionLock = lifecycleLockPrivateProperty(
        app(DeployTenantSchemaAction::class),
        'provisioningLock',
    );
    $issuedConnectionLock = lifecycleLockPrivateProperty(
        app(ScopedIssuedTenantConnection::class),
        'provisioningLock',
    );

    $commandLock->withGlobalLock(function () use (
        $tenant,
        $actionLock,
        $issuedConnectionLock,
        &$sharedStateVerified,
    ): void {
        $actionLock->withTenantLockWhileGlobalHeld(
            $tenant,
            function () use ($issuedConnectionLock, $tenant, &$sharedStateVerified): void {
                $issuedConnectionLock->assertOwned($tenant);
                $sharedStateVerified = true;
            },
        );
    });

    expect($sharedStateVerified)->toBeTrue();
});

test('the resolved lifecycle graph rejects reentrant global and nested tenant locks', function (): void {
    $tenant = new Tenant(['id' => 'shared-lock-reentrancy']);
    $otherTenant = new Tenant(['id' => 'shared-lock-nested-tenant']);
    $commandLock = lifecycleLockPrivateProperty(
        app(CopyCentralTenantData::class),
        'lifecycleLock',
    );
    $copyActionLock = lifecycleLockPrivateProperty(
        app(CopyLegacyTenantData::class),
        'provisioningLock',
    );

    $commandLock->withGlobalLock(function () use (
        $tenant,
        $otherTenant,
        $copyActionLock,
    ): void {
        expect(fn () => $copyActionLock->withGlobalLock(fn () => null))
            ->toThrow(
                TenantProvisioningException::class,
                ProvisioningErrorCode::DatabaseLockTimeout->safeMessage(),
            );

        $copyActionLock->withTenantLockWhileGlobalHeld(
            $tenant,
            function () use ($copyActionLock, $otherTenant): void {
                expect(fn () => $copyActionLock->withTenantLockWhileGlobalHeld(
                    $otherTenant,
                    fn () => null,
                ))->toThrow(
                    TenantProvisioningException::class,
                    ProvisioningErrorCode::DatabaseLockTimeout->safeMessage(),
                );
            },
        );
    });
});

function lifecycleLockPrivateProperty(object $object, string $property): mixed
{
    return (new ReflectionProperty($object, $property))->getValue($object);
}
