<?php

declare(strict_types=1);

namespace App\Support\Auth;

use App\Actions\Tenancy\UpdateAdministratorEmail;
use App\Models\User;
use App\Notifications\TenantPasswordCodeNotification;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use LogicException;
use Throwable;

final class TenantPasswordChallenge
{
    private const PURPOSES = ['forgot', 'self_change', 'staff_reset', 'email_change'];

    /**
     * Send one short-lived code to the persisted shop admin email and return only its opaque challenge ID.
     */
    public function issue(User $target, string $purpose, ?User $actor = null, array $metadata = []): string
    {
        $tenantId = $this->tenantId();
        $this->assertOrigin($target, $actor);
        $metadata = $this->metadata($purpose, $metadata);
        $target = User::query()->findOrFail($target->getKey());
        $actor = $actor === null ? null : User::query()->findOrFail($actor->getKey());
        $this->assertAllowed($target, $purpose, $actor);
        $this->assertMailTransport((string) config('mail.default'));
        if (! filter_var(config('mail.from.address'), FILTER_VALIDATE_EMAIL)) {
            throw $this->mailUnavailable('missing_sender');
        }

        $cache = $this->cache();
        $recipient = $actor ?? $target;
        $approverLock = $cache->lock($this->key('approver-lock', $tenantId, (string) $recipient->getKey()), $this->setting('lock_seconds'));

        return $approverLock->block($this->setting('lock_wait_seconds'), function () use ($cache, $tenantId, $target, $actor, $recipient, $purpose, $metadata): string {
            $accountKey = $this->accountKey($tenantId, $target, $purpose, $actor);

            return $cache->lock($accountKey.':lock', $this->setting('lock_seconds'))
                ->block($this->setting('lock_wait_seconds'), function () use ($cache, $tenantId, $target, $actor, $recipient, $purpose, $metadata, $accountKey): string {
                    $resendKey = $accountKey.':resend';
                    if ($cache->has($resendKey)) {
                        throw ValidationException::withMessages(['code' => 'Please wait before requesting another code.']);
                    }

                    $hourKey = $this->key('approver-hour', $tenantId, (string) $recipient->getKey());
                    $sentAt = array_values(array_filter($cache->get($hourKey, []), fn ($time) => is_int($time) && $time > now()->timestamp - 3600));
                    if (count($sentAt) >= $this->setting('hourly_limit')) {
                        throw ValidationException::withMessages(['code' => 'Too many codes were requested. Try again later.']);
                    }

                    $challengeId = (string) Str::uuid();
                    $code = sprintf('%06d', random_int(0, 999999));
                    $nonce = bin2hex(random_bytes(16));
                    $expiresAt = now()->addMinutes($this->setting('ttl_minutes'))->timestamp;
                    $challengeKey = $this->key('challenge', $tenantId, $challengeId);
                    $previousId = $cache->get($accountKey);
                    if (is_string($previousId)) {
                        $cache->forget($this->key('challenge', $tenantId, $previousId));
                    }

                    $payload = [
                        'tenant' => $tenantId,
                        'target' => (string) $target->getKey(),
                        'actor' => $actor === null ? null : (string) $actor->getKey(),
                        'purpose' => $purpose,
                        'metadata' => $metadata,
                        'target_fingerprint' => $this->fingerprint($target),
                        'actor_fingerprint' => $actor === null ? null : $this->fingerprint($actor),
                        'nonce' => $nonce,
                        'digest' => $this->digest($challengeId, $nonce, $code),
                        'attempts' => 0,
                        'expires_at' => $expiresAt,
                    ];
                    $ttl = $this->setting('ttl_minutes') * 60;
                    try {
                        if (! $cache->put($challengeKey, $payload, $ttl)
                            || ! $cache->put($accountKey, $challengeId, $ttl)
                            || ! $cache->put($resendKey, now()->timestamp + $this->resendSeconds($purpose), $this->resendSeconds($purpose))
                            || ! $cache->put($hourKey, [...$sentAt, now()->timestamp], 3600)) {
                            throw new LogicException('The security code could not be stored.');
                        }

                        // No queue serializes the plaintext code. Notification::fake still captures this send in tests.
                        try {
                            $recipient->notify(new TenantPasswordCodeNotification(
                                $code,
                                $purpose,
                                $target->name,
                                (string) tenant('shop_name'),
                                $this->setting('ttl_minutes'),
                            ));
                        } catch (Throwable $error) {
                            throw $this->mailUnavailable('delivery_failed', $error::class);
                        }
                    } catch (Throwable $error) {
                        $cache->forget($challengeKey);
                        $cache->forget($accountKey);
                        $cache->forget($resendKey);
                        throw $error;
                    }

                    return $challengeId;
                });
        });
    }

    /** Expose only a stable opaque alias, regardless of whether an account exists. */
    public function forgotPublicState(string $email): array
    {
        $tenantId = $this->tenantId();
        $key = $this->forgotPublicKey($tenantId, $email);
        $cache = $this->cache();
        $state = [
            'id' => (string) Str::uuid(),
            'challenge_id' => null,
            'resend_available_at' => now()->timestamp + $this->resendSeconds('forgot'),
        ];
        $cache->add($key, $state, $this->resendSeconds('forgot'));

        return $cache->get($key, $state);
    }

    public function attachForgotPublicChallenge(string $email, string $publicId, string $challengeId): void
    {
        $tenantId = $this->tenantId();
        $key = $this->forgotPublicKey($tenantId, $email);
        $cache = $this->cache();
        $cache->lock($key.':lock', $this->setting('lock_seconds'))
            ->block($this->setting('lock_wait_seconds'), function () use ($cache, $key, $publicId, $challengeId): void {
                $state = $cache->get($key);
                if (! is_array($state) || $state['id'] !== $publicId) {
                    throw new LogicException('The public security code challenge expired.');
                }
                $state['challenge_id'] = $challengeId;
                if (! $cache->put($key, $state, max(1, $state['resend_available_at'] - now()->timestamp))) {
                    throw new LogicException('The public security code challenge could not be stored.');
                }
            });
    }

    public function attachExistingForgotChallenge(string $email, string $publicId, User $target): void
    {
        $tenantId = $this->tenantId();
        $this->assertOrigin($target, null);
        $this->assertAllowed($target, 'forgot', null);
        $cache = $this->cache();
        $accountKey = $this->accountKey($tenantId, $target, 'forgot', null);
        $challengeId = $cache->get($accountKey);
        $payload = is_string($challengeId) ? $cache->get($this->key('challenge', $tenantId, $challengeId)) : null;
        if (is_array($payload) && ($payload['expires_at'] ?? 0) > now()->timestamp
            && ($payload['target'] ?? null) === (string) $target->getKey()
            && ($payload['purpose'] ?? null) === 'forgot') {
            $this->attachForgotPublicChallenge($email, $publicId, $challengeId);
        }
    }

    public function resolveForgotPublicChallenge(string $email, string $publicId): ?string
    {
        $state = $this->cache()->get($this->forgotPublicKey($this->tenantId(), $email));

        return is_array($state) && hash_equals($state['id'], $publicId)
            && $state['resend_available_at'] > now()->timestamp
            && is_string($state['challenge_id']) ? $state['challenge_id'] : null;
    }

    /**
     * The callback receives locked, freshly authorized target and actor models. Cache is consumed
     * inside the database transaction, so a cache failure rolls the mutation back; the account
     * lock remains held through commit. A database commit failure may require a fresh code.
     * Do not retry this callback: Redis consumption cannot be rolled back with SQL.
     */
    public function complete(
        string $challengeId,
        string $code,
        User $target,
        string $purpose,
        ?User $actor,
        callable $mutation,
        array $metadata = [],
    ): mixed {
        $tenantId = $this->tenantId();
        $this->assertOrigin($target, $actor);
        $metadata = $this->metadata($purpose, $metadata);
        if (! Str::isUuid($challengeId) || preg_match('/\A[0-9]{6}\z/', $code) !== 1) {
            throw $this->invalidCode();
        }

        $cache = $this->cache();
        $accountKey = $this->accountKey($tenantId, $target, $purpose, $actor);

        return $cache->lock($accountKey.':lock', $this->setting('lock_seconds'))
            ->block($this->setting('lock_wait_seconds'), function () use ($cache, $tenantId, $accountKey, $challengeId, $code, $target, $purpose, $actor, $metadata, $mutation): mixed {
                $challengeKey = $this->key('challenge', $tenantId, $challengeId);
                $payload = $cache->get($challengeKey);
                if (! is_array($payload) || $cache->get($accountKey) !== $challengeId
                    || $payload['tenant'] !== $tenantId
                    || $payload['target'] !== (string) $target->getKey()
                    || $payload['actor'] !== ($actor === null ? null : (string) $actor->getKey())
                    || $payload['purpose'] !== $purpose
                    || $payload['metadata'] !== $metadata
                    || $payload['expires_at'] < now()->timestamp) {
                    throw $this->invalidCode();
                }

                if (! hash_equals($payload['digest'], $this->digest($challengeId, $payload['nonce'], $code))) {
                    $attempts = $payload['attempts'] + 1;
                    if ($attempts >= $this->setting('max_attempts')) {
                        $cache->forget($challengeKey);
                        $cache->forget($accountKey);
                    } else {
                        $payload['attempts'] = $attempts;
                        if (! $cache->put($challengeKey, $payload, max(1, $payload['expires_at'] - now()->timestamp))) {
                            $cache->forget($challengeKey);
                            $cache->forget($accountKey);
                            throw new LogicException('The security code attempt could not be recorded.');
                        }
                    }
                    throw $this->invalidCode();
                }

                return DB::connection('tenant')->transaction(function () use ($cache, $accountKey, $challengeKey, $payload, $target, $purpose, $actor, $mutation): mixed {
                    $ids = array_unique(array_filter([(int) $target->getKey(), $actor?->getKey()]));
                    sort($ids, SORT_NUMERIC);
                    $locked = User::query()->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
                    $freshTarget = $locked->get($target->getKey());
                    $freshActor = $actor === null ? null : $locked->get($actor->getKey());
                    if (! $freshTarget || ($actor !== null && ! $freshActor)) {
                        throw $this->invalidCode();
                    }
                    try {
                        $this->assertAllowed($freshTarget, $purpose, $freshActor);
                    } catch (AuthorizationException) {
                        $cache->forget($challengeKey);
                        $cache->forget($accountKey);
                        throw $this->invalidCode();
                    }
                    if (! hash_equals($payload['target_fingerprint'], $this->fingerprint($freshTarget))
                        || ($freshActor !== null && ! hash_equals($payload['actor_fingerprint'], $this->fingerprint($freshActor)))) {
                        $cache->forget($challengeKey);
                        $cache->forget($accountKey);
                        throw $this->invalidCode();
                    }

                    UpdateAdministratorEmail::assertNoPendingChange((string) tenant('id'), $freshTarget->getKey());

                    $result = $mutation($freshTarget, $freshActor);
                    if (! $cache->forget($challengeKey) || ! $cache->forget($accountKey)) {
                        throw new LogicException('The security code could not be consumed.');
                    }

                    return $result;
                }, 1);
            });
    }

    private function assertOrigin(User $target, ?User $actor): void
    {
        if (! $target->belongsToCurrentTenant() || ($actor !== null && ! $actor->belongsToCurrentTenant())) {
            throw new AuthorizationException('This account is not in the current workspace.');
        }
    }

    private function assertAllowed(User $target, string $purpose, ?User $actor): void
    {
        if (! in_array($purpose, self::PURPOSES, true) || ! $target->is_active) {
            throw new AuthorizationException('This password action is unavailable.');
        }
        if ($purpose === 'forgot') {
            if ($actor !== null || $target->role !== 'shop_admin') {
                throw new AuthorizationException('This password action is unavailable.');
            }

            return;
        }
        if ($actor === null || ! $actor->is_active || $actor->role !== 'shop_admin') {
            throw new AuthorizationException('This password action is unavailable.');
        }
        if ($purpose === 'staff_reset') {
            if ($actor->is($target) || ! in_array($target->role, ['cashier', 'technician'], true)) {
                throw new AuthorizationException('This password action is unavailable.');
            }

            return;
        }
        if (! $actor->is($target) || $target->role !== 'shop_admin') {
            throw new AuthorizationException('This password action is unavailable.');
        }
    }

    private function metadata(string $purpose, array $metadata): array
    {
        if ($purpose !== 'email_change') {
            if ($metadata !== []) {
                throw new AuthorizationException('This password action is unavailable.');
            }

            return [];
        }
        if (array_keys($metadata) !== ['new_email'] || ! is_string($metadata['new_email'])) {
            throw new AuthorizationException('A proposed email is required.');
        }
        $email = Str::lower(trim($metadata['new_email']));
        if (strlen($email) > 255 || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            throw new AuthorizationException('A valid proposed email is required.');
        }

        return ['new_email' => $email];
    }

    private function fingerprint(User $user): string
    {
        return hash_hmac('sha256', json_encode([
            'id' => (string) $user->getKey(),
            'email' => Str::lower((string) $user->email),
            'password' => $user->getAuthPassword(),
            'role' => $user->role,
            'active' => (bool) $user->is_active,
            'updated_at' => $user->getRawOriginal('updated_at'),
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES), $this->secret());
    }

    private function digest(string $challengeId, string $nonce, string $code): string
    {
        return hash_hmac('sha256', $challengeId.'|'.$nonce.'|'.$code, $this->secret());
    }

    private function secret(): string
    {
        $key = config('app.key');
        if (! is_string($key) || $key === '') {
            throw new LogicException('The application key is required for security codes.');
        }

        return $key;
    }

    private function tenantId(): string
    {
        if (! tenancy()->initialized || ! is_string(tenant('id')) || tenant('id') === '') {
            throw new AuthorizationException('A tenant workspace is required.');
        }

        return tenant('id');
    }

    private function cache(): mixed
    {
        $store = config('password_codes.store');
        if (! is_string($store) || $store === '') {
            throw new LogicException('A security code cache store is required.');
        }

        return app('password-code.cache');
    }

    private function assertMailTransport(string $mailer, array $seen = []): void
    {
        if (in_array($mailer, $seen, true)) {
            throw $this->mailUnavailable('invalid_transport');
        }
        $transport = config('mail.mailers.'.$mailer.'.transport');
        if (! is_string($transport) || $transport === 'log'
            || ($transport === 'array' && ! app()->environment(['local', 'testing', 'browser']))) {
            throw $this->mailUnavailable('unsafe_transport');
        }
        if ($transport === 'smtp' && blank(config('mail.mailers.'.$mailer.'.host'))
            && blank(config('mail.mailers.'.$mailer.'.url'))) {
            throw $this->mailUnavailable('missing_smtp_host');
        }
        if (in_array($transport, ['failover', 'roundrobin'], true)) {
            foreach (config('mail.mailers.'.$mailer.'.mailers', []) as $child) {
                $this->assertMailTransport($child, [...$seen, $mailer]);
            }
        }
    }

    private function mailUnavailable(string $reason, ?string $exceptionClass = null): ValidationException
    {
        Log::warning('Security code email is unavailable.', array_filter([
            'reason' => $reason,
            'exception_class' => $exceptionClass,
        ]));

        return ValidationException::withMessages([
            'code' => 'We could not send the verification email. Please try again later or contact the platform administrator.',
        ]);
    }

    private function accountKey(string $tenantId, User $target, string $purpose, ?User $actor): string
    {
        return $this->key('active', $tenantId, $purpose, (string) $target->getKey(), (string) ($actor?->getKey() ?? 'guest'));
    }

    private function forgotPublicKey(string $tenantId, string $email): string
    {
        return $this->key('forgot-public', $tenantId, hash_hmac('sha256', Str::lower(trim($email)), $this->secret()));
    }

    private function key(string ...$parts): string
    {
        return 'tenant-password-code:'.implode(':', $parts);
    }

    private function setting(string $key): int
    {
        $value = config('password_codes.'.$key);
        if (! is_int($value) || $value < 1) {
            throw new LogicException('A security code limit is invalid.');
        }

        return $value;
    }

    private function resendSeconds(string $purpose): int
    {
        return $this->setting($purpose === 'forgot' ? 'forgot_resend_seconds' : 'resend_seconds');
    }

    private function invalidCode(): ValidationException
    {
        return ValidationException::withMessages(['code' => 'The code is invalid or expired. Request a new code.']);
    }
}
