<?php

declare(strict_types=1);

namespace App\Actions\Tenancy;

use App\Models\CentralUser;
use App\Models\Tenant;
use App\Models\User;
use App\Support\Auth\AdministratorEmailConfirmation;
use App\Support\Auth\CentralAdministratorEmailChallenge;
use App\Support\Auth\TenantPasswordChallenge;
use App\Tenancy\MySqlTenantProvisioningLock;
use App\Tenancy\ScopedIssuedTenantConnection;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

class UpdateAdministratorEmail
{
    private const PENDING = 'administrator_email_change';

    public function __construct(
        private readonly MySqlTenantProvisioningLock $lifecycle,
        private readonly ScopedIssuedTenantConnection $issued,
        private readonly AssessTenantRuntimeReadiness $readiness,
        private readonly CentralAdministratorEmailChallenge $codes,
    ) {}

    public static function pendingContext(Tenant $tenant): ?array
    {
        $pending = $tenant->getAttribute(self::PENDING);
        if (! is_array($pending)) {
            return null;
        }

        return array_intersect_key($pending, array_flip([
            'administrator_id', 'email', 'expected_email', 'expected_tenant_email',
        ]));
    }

    public static function assertNoPendingChange(string $tenantId, int|string $userId): void
    {
        $pending = Tenant::query()->findOrFail($tenantId)->getAttribute(self::PENDING);
        if (is_array($pending) && (string) $pending['administrator_id'] === (string) $userId) {
            throw ValidationException::withMessages(['code' => 'A platform administrator is updating this account. Try again after the email change is complete.']);
        }
    }

    public function update(Tenant $tenant, int $administratorId, CentralUser $actor, array $data): void
    {
        $this->lifecycle->runUsingCentralAccount($tenant, function () use ($tenant, $administratorId, $actor, $data): void {
            DB::connection('central')->transaction(function () use ($tenant, $administratorId, $actor, $data): void {
                $fresh = $this->authorizeActor($actor, $data['current_password']);
                $locked = Tenant::whereKey($tenant->getKey())->lockForUpdate()->firstOrFail();
                $this->assertReady($locked);
                $durable = $locked->getAttribute(self::PENDING);
                if (is_array($durable)) {
                    $pending = $locked->getAttribute(AdministratorEmailConfirmation::ATTRIBUTE);
                    if (! is_array($pending) || ($durable['confirmation_id'] ?? null) !== $pending['request_id']
                        || (int) $pending['administrator_id'] !== $administratorId
                        || $pending['email'] !== $data['email'] || $pending['expected_email'] !== $data['expected_email']
                        || $pending['expected_tenant_email'] !== $data['expected_tenant_email']) {
                        $this->invalid('Finish the previously confirmed change using its original details.');
                    }
                    $this->withIssued($locked, function (Connection $connection) use ($locked, $administratorId, $fresh, $data, $pending): void {
                        $connection->transaction(function () use ($connection, $locked, $administratorId, $fresh, $data, $pending): void {
                            $target = $connection->table('users')->where('id', $administratorId)->lockForUpdate()->first();
                            if ($target === null || $target->role !== 'shop_admin' || ! $target->is_active
                                || ! in_array($target->email, [$pending['expected_email'], $pending['email']], true)) {
                                $this->invalid('The account no longer matches this pending change.');
                            }
                            $fingerprint = $this->codes->consume($fresh, $locked, $administratorId, $data);
                            $pending['actor_type'] = 'central';
                            $pending['actor_id'] = (int) $fresh->id;
                            $pending['target_fingerprint'] = AdministratorEmailConfirmation::targetFingerprint($target, $pending['expected_email']);
                            app(AdministratorEmailConfirmation::class)->refresh($locked, $pending, $fingerprint);
                        }, 1);
                    });

                    return;
                }
                if ($locked->email !== $data['expected_tenant_email']) {
                    $this->invalid('The tenant details changed. Reload this page.');
                }
                $this->assertCentralUnique($locked, $data['email']);
                $this->withIssued($locked, function (Connection $connection) use ($locked, $administratorId, $fresh, $data): void {
                    $connection->transaction(function () use ($connection, $locked, $administratorId, $fresh, $data): void {
                        $target = $connection->table('users')->where('id', $administratorId)->lockForUpdate()->first();
                        $this->validateTarget($connection, $administratorId, $data['expected_email'], $data['email']);
                        $fingerprint = $this->codes->consume($fresh, $locked, $administratorId, $data);
                        app(AdministratorEmailConfirmation::class)->store($locked, $target, $data, 'central', (int) $fresh->id, $fingerprint);
                    }, 1);
                });
            }, 1);
        });
    }

    public function requestSelf(Tenant $tenant, User $user, array $data, TenantPasswordChallenge $codes): void
    {
        $this->lifecycle->runUsingCentralAccount($tenant, function () use ($tenant, $user, $data, $codes): void {
            DB::connection('central')->transaction(function () use ($tenant, $user, $data, $codes): void {
                $locked = Tenant::whereKey($tenant->getKey())->lockForUpdate()->firstOrFail();
                $this->assertReady($locked);
                if (self::pendingContext($locked) !== null) {
                    $this->invalid('Finish the previously confirmed email change first.');
                }
                $this->assertCentralUnique($locked, $data['email']);
                $codes->complete($data['challenge_id'], $data['code'], $user, 'email_change', $user,
                    function (User $target) use ($locked, $data): void {
                        $this->validateTarget(DB::connection('tenant'), (int) $target->id, $target->email, $data['email']);
                        $target->forceFill(['name' => $data['name']])->save();
                        app(AdministratorEmailConfirmation::class)->store($locked, $target, $data, 'self', (int) $target->id, AdministratorEmailConfirmation::targetFingerprint($target));
                    }, ['new_email' => $data['email']]);
            }, 1);
        });
    }

    public function cancel(Tenant $tenant, int $administratorId, CentralUser|User $actor, string $actorType): void
    {
        $this->lifecycle->runUsingCentralAccount($tenant, function () use ($tenant, $administratorId, $actor, $actorType): void {
            DB::connection('central')->transaction(function () use ($tenant, $administratorId, $actor, $actorType): void {
                $locked = Tenant::whereKey($tenant->getKey())->lockForUpdate()->firstOrFail();
                if ($actorType === 'central' && $actor instanceof CentralUser) {
                    $fresh = CentralUser::whereKey($actor->id)->lockForUpdate()->first();
                    abort_unless($fresh && $fresh->role === 'super_admin' && $fresh->is_active, 403);
                } else {
                    abort_unless($actorType === 'self' && $actor instanceof User && $actor->belongsToCurrentTenant() && (int) $actor->id === $administratorId, 403);
                    $fresh = User::whereKey($actor->id)->lockForUpdate()->first();
                    abort_unless($fresh && $fresh->role === 'shop_admin' && $fresh->is_active, 403);
                }
                $durable = $locked->getAttribute(self::PENDING);
                if (is_array($durable)) {
                    if ((int) $durable['administrator_id'] !== $administratorId) {
                        $this->invalid('A different administrator account has a change in progress.');
                    }
                    $untouched = $this->withIssued($locked, fn (Connection $connection) => $connection->transaction(function () use ($connection, $durable): bool {
                        $target = $connection->table('users')->where('id', $durable['administrator_id'])->lockForUpdate()->first();

                        return $target !== null && $target->email === $durable['expected_email'] && ! hash_equals($durable['receipt'], (string) $target->remember_token);
                    }, 1));
                    if (! $untouched) {
                        $this->invalid('This change has already started. Use its confirmation link to finish it.');
                    }
                    $locked->setAttribute(self::PENDING, null);
                }
                $pending = $locked->getAttribute(AdministratorEmailConfirmation::ATTRIBUTE);
                if (is_array($pending) && (int) $pending['administrator_id'] === $administratorId && $pending['status'] === 'pending') {
                    $locked->setAttribute(AdministratorEmailConfirmation::ATTRIBUTE, null);
                    $locked->save();
                }
            }, 1);
        });
    }

    public function confirm(Tenant $tenant, string $requestId, string $token): string
    {
        return $this->lifecycle->runUsingCentralAccount($tenant, function () use ($tenant, $requestId, $token): string {
            $confirmation = app(AdministratorEmailConfirmation::class)->proof($tenant->fresh(), $requestId, $token);
            if ($confirmation['status'] === 'completed') {
                return $confirmation['email'];
            }
            $this->apply($tenant, $confirmation);

            return $confirmation['email'];
        });
    }

    private function apply(Tenant $tenant, array $confirmation): void
    {
        $administratorId = (int) $confirmation['administrator_id'];
        $data = $confirmation;
        $intent = DB::connection('central')->transaction(function () use ($tenant, $administratorId, $confirmation, $data): array {
            $locked = Tenant::query()->whereKey($tenant->getKey())->lockForUpdate()->firstOrFail();
            $this->assertReady($locked);
            $this->assertConfirmationCurrent($locked, $confirmation);
            $pending = $locked->getAttribute(self::PENDING);
            if (is_array($pending)) {
                if (($pending['confirmation_id'] ?? null) !== $confirmation['request_id']
                    || (int) $pending['administrator_id'] !== $administratorId
                    || $pending['email'] !== $data['email']
                    || $pending['expected_email'] !== $data['expected_email']
                    || $pending['expected_tenant_email'] !== $data['expected_tenant_email']) {
                    $this->invalid('Complete the pending administrator email change before starting another change.');
                }

                return $pending;
            }
            if ($locked->email !== $data['expected_tenant_email']) {
                $this->invalid('The tenant details changed. Reload this page before changing the email.');
            }
            $this->assertCentralUnique($locked, $data['email']);
            $this->withIssued($locked, function (Connection $connection) use ($administratorId, $confirmation, $data): void {
                $this->validateTarget($connection, $administratorId, $data['expected_email'], $data['email']);
                $target = $connection->table('users')->where('id', $administratorId)->first();
                $this->assertTargetProof($target, $confirmation);
            });
            $intent = [
                'operation_id' => (string) Str::uuid(),
                'administrator_id' => $administratorId,
                'email' => $data['email'],
                'expected_email' => $data['expected_email'],
                'expected_tenant_email' => $data['expected_tenant_email'],
                'receipt' => Str::random(60),
                'actor_id' => $confirmation['actor_id'],
                'actor_type' => $confirmation['actor_type'],
                'confirmation_id' => $confirmation['request_id'],
                'verified_at' => now()->toDateTimeString(),
                'started_at' => now()->toIso8601String(),
            ];
            $locked->setAttribute(self::PENDING, $intent);
            $locked->save();

            return $intent;
        });

        $tenantCommitted = false;
        $provenPreMutationFailure = false;
        try {
            DB::connection('central')->transaction(function () use ($tenant, $administratorId, $confirmation, $intent, &$tenantCommitted, &$provenPreMutationFailure): void {
                $locked = Tenant::query()->whereKey($tenant->getKey())->lockForUpdate()->firstOrFail();
                $this->assertReady($locked);
                $this->assertConfirmationCurrent($locked, $confirmation);
                if (! $this->sameIntent($locked->getAttribute(self::PENDING), $intent) || $locked->email !== $intent['expected_tenant_email']) {
                    $this->invalid('The pending email change no longer matches the tenant. Reload the page.');
                }
                $this->withIssued($locked, function (Connection $connection) use ($locked, $administratorId, $confirmation, $intent, &$provenPreMutationFailure): void {
                    $connection->transaction(function () use ($locked, $connection, $administratorId, $confirmation, $intent, &$provenPreMutationFailure): void {
                        $user = $connection->table('users')->where('id', $administratorId)->lockForUpdate()->first();
                        $this->assertTargetProof($user, $confirmation);
                        if ($user !== null && $user->role === 'shop_admin' && $user->email === $intent['email']) {
                            $this->assertCentralUnique($locked, $intent['email']);
                            $connection->table('users')->where('id', $administratorId)->update([
                                'email_verified_at' => $intent['verified_at'],
                                'remember_token' => $intent['receipt'],
                                'updated_at' => now(),
                            ]);

                            return;
                        }
                        try {
                            $this->validateTarget($connection, $administratorId, $intent['expected_email'], $intent['email']);
                            $this->assertCentralUnique($locked, $intent['email']);
                        } catch (ValidationException $error) {
                            $provenPreMutationFailure = $user !== null
                                && $user->email === $intent['expected_email']
                                && ! hash_equals($intent['receipt'], (string) $user->remember_token);
                            throw $error;
                        }
                        $connection->table('users')->where('id', $administratorId)->update([
                            'email' => $intent['email'],
                            'email_verified_at' => $intent['verified_at'],
                            'remember_token' => $intent['receipt'],
                            'updated_at' => now(),
                        ]);
                    }, 1);
                });
                $tenantCommitted = true;
                $this->finalize($locked, $intent, (int) $confirmation['actor_id']);
            }, 1);
        } catch (Throwable $error) {
            $validation = $this->validationCause($error);
            if ($validation !== null && ! $tenantCommitted && $provenPreMutationFailure) {
                DB::connection('central')->transaction(function () use ($tenant, $intent): void {
                    $locked = Tenant::query()->whereKey($tenant->getKey())->lockForUpdate()->firstOrFail();
                    if ($this->sameIntent($locked->getAttribute(self::PENDING), $intent)) {
                        $locked->setAttribute(self::PENDING, null);
                        $locked->save();
                    }
                });
                throw $validation;
            }
            throw $error;
        }
    }

    private function assertConfirmationCurrent(Tenant $tenant, array $confirmation): void
    {
        $stored = $tenant->getAttribute(AdministratorEmailConfirmation::ATTRIBUTE);
        if (! $this->sameIntent($stored, $confirmation) || $confirmation['expires_at'] <= now()->timestamp) {
            $this->invalid('This confirmation changed or expired. Request another link.');
        }
        if ($confirmation['actor_type'] === 'central') {
            app(AdministratorEmailConfirmation::class)->assertActor($confirmation);
        }
    }

    private function assertTargetProof(?object $target, array $confirmation): void
    {
        if ($target === null || ! in_array($target->email, [$confirmation['expected_email'], $confirmation['email']], true)
            || ! hash_equals($confirmation['target_fingerprint'], AdministratorEmailConfirmation::targetFingerprint($target, $confirmation['expected_email']))) {
            $this->invalid('The administrator account changed. Request a new confirmation.');
        }
        if ($confirmation['actor_type'] === 'self') {
            app(AdministratorEmailConfirmation::class)->assertActor($confirmation, $target);
        }
    }

    protected function finalize(Tenant $tenant, array $intent, int $actorId): void
    {
        $history = $tenant->getAttribute('administrator_email_changes') ?? [];
        $history[] = [
            'operation_id' => $intent['operation_id'], 'administrator_id' => $intent['administrator_id'],
            'previous_login_email' => $intent['expected_email'], 'previous_tenant_email' => $intent['expected_tenant_email'],
            'email' => $intent['email'], 'started_by' => $intent['actor_id'], 'completed_by' => $actorId,
            'started_actor_type' => $intent['actor_type'] ?? 'central',
            'completed_actor_type' => $tenant->getAttribute(AdministratorEmailConfirmation::ATTRIBUTE)['actor_type'],
            'started_at' => $intent['started_at'], 'completed_at' => now()->toIso8601String(),
        ];
        $tenant->email = $intent['email'];
        $tenant->setAttribute('administrator_email_changes', array_slice($history, -20));
        $tenant->setAttribute(self::PENDING, null);
        $confirmation = $tenant->getAttribute(AdministratorEmailConfirmation::ATTRIBUTE);
        $confirmation['status'] = 'completed';
        $tenant->setAttribute(AdministratorEmailConfirmation::ATTRIBUTE, $confirmation);
        $tenant->save();
    }

    private function withIssued(Tenant $tenant, callable $callback): mixed
    {
        try {
            return $this->issued->runForCompleted(
                $tenant, $tenant->currentProvisioningAttempt, $tenant->runtimeDatabaseCredential,
                fn (string $name, Connection $connection) => $callback($connection),
            );
        } catch (Throwable $error) {
            throw $this->validationCause($error) ?? $error;
        }
    }

    private function assertReady(Tenant $tenant): void
    {
        if (! in_array($tenant->status, ['active', 'inactive'], true) || ! $this->readiness->canActivate($tenant)) {
            $this->invalid('Tenant setup must be complete before changing an administrator email.');
        }
    }

    private function authorizeActor(CentralUser $actor, string $password): CentralUser
    {
        $fresh = CentralUser::query()->whereKey($actor->getKey())->lockForUpdate()->first();
        abort_unless($fresh !== null && $fresh->is_active && $fresh->role === 'super_admin', 403);
        if (! Hash::check($password, $fresh->getAuthPassword())) {
            throw ValidationException::withMessages(['current_password' => 'The current password is incorrect.']);
        }

        return $fresh;
    }

    private function validateTarget(Connection $connection, int $id, string $expected, string $email): void
    {
        $target = $connection->table('users')->where('id', $id)->first();
        if ($target === null || $target->role !== 'shop_admin' || $target->email !== $expected) {
            $this->invalid('The administrator account changed. Reload the page before trying again.');
        }
        if ($email === $expected) {
            $this->invalid('Enter a different email address.');
        }
        if ($connection->table('users')->where('email', $email)->where('id', '!=', $id)->exists()) {
            $this->invalid('That email address is already used in this shop.');
        }
    }

    private function assertCentralUnique(Tenant $tenant, string $email): void
    {
        if (Tenant::withTrashed()->where('email', $email)->whereKeyNot($tenant->getKey())->lockForUpdate()->first(['id']) !== null) {
            $this->invalid('That email address is already used by another tenant.');
        }
    }

    private function validationCause(Throwable $error): ?ValidationException
    {
        do {
            if ($error instanceof ValidationException) {
                return $error;
            }
            $error = $error->getPrevious();
        } while ($error !== null);

        return null;
    }

    private function sameIntent(mixed $stored, array $expected): bool
    {
        if (! is_array($stored)) {
            return false;
        }
        ksort($stored);
        ksort($expected);

        return $stored === $expected;
    }

    private function invalid(string $message): never
    {
        throw ValidationException::withMessages(['email' => $message]);
    }
}
