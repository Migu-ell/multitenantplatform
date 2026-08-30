<?php

use App\Actions\Sales\BuildOfflineOwnerKeyAction;
use App\Models\User;
use Stancl\Tenancy\Contracts\Tenant;

test('offline owner keys partition users and tenants without exposing their identifiers', function (): void {
    $action = new BuildOfflineOwnerKeyAction;
    $tenantA = offlineOwnerTenant('tenant-a');
    $tenantB = offlineOwnerTenant('tenant-b');
    $userA = (new User)->forceFill(['id' => 1]);
    $userB = (new User)->forceFill(['id' => 2]);

    $tenantAUserA = $action->execute($tenantA, $userA);
    $tenantAUserB = $action->execute($tenantA, $userB);
    $tenantBUserA = $action->execute($tenantB, $userA);

    expect($tenantAUserA)->toMatch('/\A[a-f0-9]{64}\z/D')
        ->and($tenantAUserA)->not->toBe($tenantAUserB)
        ->and($tenantAUserA)->not->toBe($tenantBUserA)
        ->and($tenantAUserA)->not->toContain('tenant-a');
});

test('offline owner keys fail closed without complete context', function (): void {
    $action = new BuildOfflineOwnerKeyAction;
    $tenant = offlineOwnerTenant('tenant-a');
    $user = (new User)->forceFill(['id' => 1]);

    expect(fn () => $action->execute(null, $user))->toThrow(LogicException::class)
        ->and(fn () => $action->execute($tenant, null))->toThrow(LogicException::class);
});

function offlineOwnerTenant(string $key): Tenant
{
    return new class($key) implements Tenant
    {
        public function __construct(private readonly string $key) {}

        public function getTenantKeyName(): string
        {
            return 'id';
        }

        public function getTenantKey(): string
        {
            return $this->key;
        }

        public function getInternal(string $key): mixed
        {
            return null;
        }

        public function setInternal(string $key, mixed $value): self
        {
            return $this;
        }

        public function run(callable $callback): mixed
        {
            return $callback($this);
        }
    };
}
