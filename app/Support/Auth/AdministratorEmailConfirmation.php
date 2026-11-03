<?php

declare(strict_types=1);

namespace App\Support\Auth;

use App\Models\CentralUser;
use App\Models\Tenant;
use App\Notifications\AdministratorEmailConfirmationNotification;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class AdministratorEmailConfirmation
{
    public const ATTRIBUTE = 'administrator_email_confirmation';

    public static function context(Tenant $tenant): ?array
    {
        $pending = $tenant->getAttribute(self::ATTRIBUTE);
        if (! is_array($pending) || $pending['status'] !== 'pending' || $pending['expires_at'] <= now()->timestamp) {
            return null;
        }

        return array_intersect_key($pending, array_flip(['administrator_id', 'email', 'expires_at']));
    }

    public static function targetFingerprint(object $user, ?string $email = null): string
    {
        return hash_hmac('sha256', json_encode([(string) $user->id, $email ?? $user->email, $user->password, $user->role, (bool) $user->is_active], JSON_THROW_ON_ERROR), self::secret());
    }

    /** Caller owns the central tenant lock and has just completed the appropriate old-inbox authorization. */
    public function store(Tenant $tenant, object $target, array $data, string $actorType, int $actorId, string $actorFingerprint): void
    {
        app(CentralAdministratorEmailChallenge::class)->assertDeliveryAvailable();
        $token = bin2hex(random_bytes(32));
        $id = (string) Str::uuid();
        $pending = ['request_id' => $id, 'administrator_id' => (int) $target->id,
            'email' => $data['email'], 'expected_email' => $target->email, 'expected_tenant_email' => $tenant->email,
            'actor_type' => $actorType, 'actor_id' => $actorId, 'actor_fingerprint' => $actorFingerprint,
            'target_fingerprint' => self::targetFingerprint($target), 'expires_at' => now()->timestamp + 1800,
            'status' => 'pending', 'requested_at' => now()->toIso8601String(),
            'token_digest' => $this->digest($tenant, $id, $token)];
        $tenant->setAttribute(self::ATTRIBUTE, $pending);
        $tenant->save();
        $url = route('email-change.confirm', ['tenant' => $tenant->getKey(), 'requestid' => $id]).'#token='.$token;
        try {
            Notification::route('mail', $data['email'])->notify(new AdministratorEmailConfirmationNotification($url, $tenant->shop_name, $data['email']));
        } catch (\Throwable) {
            throw ValidationException::withMessages(['email' => 'We could not send the new-address confirmation. Your current email is unchanged.']);
        }
    }

    public function proof(Tenant $tenant, string $requestId, string $token): array
    {
        $pending = $tenant->getAttribute(self::ATTRIBUTE);
        if (! is_array($pending) || ! Str::isUuid($requestId) || preg_match('/\A[a-f0-9]{64}\z/', $token) !== 1
            || $pending['request_id'] !== $requestId || $pending['expires_at'] <= now()->timestamp
            || ! hash_equals($pending['token_digest'], $this->digest($tenant, $requestId, $token))) {
            throw ValidationException::withMessages(['confirmation' => 'This confirmation is invalid or expired. Request a new link.']);
        }

        return $pending;
    }

    /** Re-authorized recovery preserves the durable operation ID while invalidating its previous link. */
    public function refresh(Tenant $tenant, array $pending, string $actorFingerprint): void
    {
        app(CentralAdministratorEmailChallenge::class)->assertDeliveryAvailable();
        $token = bin2hex(random_bytes(32));
        $pending['expires_at'] = now()->timestamp + 1800;
        $pending['actor_fingerprint'] = $actorFingerprint;
        $pending['token_digest'] = $this->digest($tenant, $pending['request_id'], $token);
        $tenant->setAttribute(self::ATTRIBUTE, $pending);
        $tenant->save();
        $url = route('email-change.confirm', ['tenant' => $tenant, 'requestid' => $pending['request_id']]).'#token='.$token;
        try {
            Notification::route('mail', $pending['email'])->notify(new AdministratorEmailConfirmationNotification($url, $tenant->shop_name, $pending['email']));
        } catch (\Throwable) {
            throw ValidationException::withMessages(['email' => 'We could not send the confirmation link. Try again later.']);
        }
    }

    public function assertActor(array $pending, ?object $self = null): void
    {
        if ($pending['actor_type'] === 'central') {
            $actor = CentralUser::query()->whereKey($pending['actor_id'])->lockForUpdate()->first();
            $valid = $actor !== null && $actor->role === 'super_admin' && $actor->is_active
                && hash_equals($pending['actor_fingerprint'], app(CentralAdministratorEmailChallenge::class)->fingerprint($actor));
        } else {
            $valid = $self !== null && (int) $self->id === (int) $pending['actor_id'] && $self->role === 'shop_admin' && $self->is_active
                && hash_equals($pending['actor_fingerprint'], self::targetFingerprint($self, $pending['expected_email']));
        }
        if (! $valid) {
            throw ValidationException::withMessages(['confirmation' => 'The approving account changed. Request a new confirmation.']);
        }
    }

    private function digest(Tenant $tenant, string $id, string $token): string
    {
        return hash_hmac('sha256', (string) $tenant->getKey().'|'.$id.'|'.$token, self::secret());
    }

    private static function secret(): string
    {
        $key = config('app.key');
        if (! is_string($key) || $key === '') {
            throw ValidationException::withMessages(['confirmation' => 'Email confirmation is temporarily unavailable.']);
        }

        return $key;
    }
}
