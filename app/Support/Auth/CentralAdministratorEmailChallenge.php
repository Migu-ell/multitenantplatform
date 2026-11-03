<?php

declare(strict_types=1);

namespace App\Support\Auth;

use App\Models\CentralUser;
use App\Models\Tenant;
use App\Notifications\CentralAdministratorEmailCodeNotification;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

final class CentralAdministratorEmailChallenge
{
    public function binding(Tenant $tenant, int $target, array $data): array
    {
        return ['tenant' => (string) $tenant->getKey(), 'target' => $target,
            'email' => $data['email'], 'expected_email' => $data['expected_email'],
            'expected_tenant_email' => $data['expected_tenant_email']];
    }

    public function issue(CentralUser $actor, Tenant $tenant, int $target, array $data): string
    {
        $actor = $this->actor($actor, $data['current_password']);
        $this->assertTransport((string) config('mail.default'));
        if (! filter_var(config('mail.from.address'), FILTER_VALIDATE_EMAIL)) {
            throw $this->unavailable();
        }
        $cache = app('password-code.cache');
        $base = $this->base($actor);

        return $cache->lock($base.':lock', 120)->block(3, function () use ($cache, $base, $actor, $tenant, $target, $data): string {
            if ($cache->has($base.':resend')) {
                throw ValidationException::withMessages(['code' => 'Wait 60 seconds before requesting another code.']);
            }
            $sent = array_values(array_filter($cache->get($base.':hour', []), fn ($at) => is_int($at) && $at > now()->timestamp - 3600));
            if (count($sent) >= 10) {
                throw ValidationException::withMessages(['code' => 'Too many codes were requested. Try again later.']);
            }
            $id = (string) Str::uuid();
            $code = sprintf('%06d', random_int(0, 999999));
            $payload = ['binding' => $this->binding($tenant, $target, $data), 'fingerprint' => $this->fingerprint($actor),
                'digest' => $this->digest($id, $code), 'expires' => now()->timestamp + 600, 'attempts' => 0];
            $old = $cache->get($base.':active');
            try {
                if (! $cache->put($base.':challenge:'.$id, $payload, 600)
                    || ! $cache->put($base.':active', $id, 600)
                    || ! $cache->put($base.':resend', true, 60)
                    || ! $cache->put($base.':hour', [...$sent, now()->timestamp], 3600)) {
                    throw $this->unavailable();
                }
                if (is_string($old)) {
                    $cache->forget($base.':challenge:'.$old);
                }
                $actor->notify(new CentralAdministratorEmailCodeNotification($code));
            } catch (Throwable) {
                $cache->forget($base.':challenge:'.$id);
                $cache->forget($base.':active');
                $cache->forget($base.':resend');
                throw $this->unavailable();
            }

            return $id;
        });
    }

    /** Consume before the durable intent is written; failed SQL commits require a fresh code. */
    public function consume(CentralUser $actor, Tenant $tenant, int $target, array $data): string
    {
        $actor = $this->actor($actor, $data['current_password']);
        $id = $data['challenge_id'] ?? '';
        $code = $data['code'] ?? '';
        if (! is_string($id) || ! Str::isUuid($id) || ! is_string($code) || preg_match('/\A[0-9]{6}\z/', $code) !== 1) {
            throw $this->invalid();
        }
        $cache = app('password-code.cache');
        $base = $this->base($actor);

        return $cache->lock($base.':lock', 120)->block(3, function () use ($cache, $base, $actor, $tenant, $target, $data, $id, $code): string {
            $key = $base.':challenge:'.$id;
            $payload = $cache->get($key);
            if (! is_array($payload) || $cache->get($base.':active') !== $id
                || ($payload['attempts'] ?? 5) >= 5
                || $payload['expires'] <= now()->timestamp || $payload['binding'] !== $this->binding($tenant, $target, $data)
                || ! hash_equals($payload['fingerprint'], $this->fingerprint($actor))) {
                throw $this->invalid();
            }
            if (! hash_equals($payload['digest'], $this->digest($id, $code))) {
                $payload['attempts']++;
                if (! $cache->put($key, $payload, max(1, $payload['expires'] - now()->timestamp))) {
                    $cache->forget($key);
                    $cache->forget($base.':active');
                    throw $this->unavailable();
                }
                if ($payload['attempts'] >= 5) {
                    $cache->forget($key);
                    $cache->forget($base.':active');
                }
                throw $this->invalid();
            }
            if (! $cache->forget($key) || ! $cache->forget($base.':active')) {
                throw $this->unavailable();
            }

            return $this->fingerprint($actor);
        });
    }

    private function actor(CentralUser $actor, string $password): CentralUser
    {
        $fresh = CentralUser::query()->whereKey($actor->getKey())->lockForUpdate()->first();
        abort_unless($fresh !== null && $fresh->is_active && $fresh->role === 'super_admin', 403);
        if (! Hash::check($password, $fresh->getAuthPassword())) {
            throw ValidationException::withMessages(['current_password' => 'The current password is incorrect.']);
        }
        if (! filter_var($fresh->email, FILTER_VALIDATE_EMAIL)) {
            throw $this->unavailable();
        }

        return $fresh;
    }

    public function fingerprint(CentralUser $actor): string
    {
        return hash_hmac('sha256', json_encode([(string) $actor->getKey(), $actor->email, $actor->getAuthPassword(), $actor->role, (bool) $actor->is_active], JSON_THROW_ON_ERROR), $this->secret());
    }

    private function digest(string $id, string $code): string
    {
        return hash_hmac('sha256', $id.'|'.$code, $this->secret());
    }

    private function base(CentralUser $actor): string
    {
        return 'central-administrator-email-code:'.$actor->getKey();
    }

    private function secret(): string
    {
        $key = config('app.key');
        if (! is_string($key) || $key === '') {
            throw $this->unavailable();
        }

        return $key;
    }

    private function assertTransport(string $mailer, array $seen = []): void
    {
        $transport = config('mail.mailers.'.$mailer.'.transport');
        if (in_array($mailer, $seen, true) || ! is_string($transport) || $transport === 'log'
            || ($transport === 'array' && ! app()->environment(['local', 'testing', 'browser']))) {
            throw $this->unavailable();
        }
        if ($transport === 'smtp' && blank(config('mail.mailers.'.$mailer.'.host')) && blank(config('mail.mailers.'.$mailer.'.url'))) {
            throw $this->unavailable();
        }
        if (in_array($transport, ['failover', 'roundrobin'], true)) {
            $children = config('mail.mailers.'.$mailer.'.mailers', []);
            if ($children === []) {
                throw $this->unavailable();
            }
            foreach ($children as $child) {
                $this->assertTransport($child, [...$seen, $mailer]);
            }
        }
    }

    public function assertDeliveryAvailable(): void
    {
        $this->assertTransport((string) config('mail.default'));
        if (! filter_var(config('mail.from.address'), FILTER_VALIDATE_EMAIL)) {
            throw $this->unavailable();
        }
    }

    private function invalid(): ValidationException
    {
        return ValidationException::withMessages(['code' => 'The code is invalid or expired. Request a new code.']);
    }

    private function unavailable(): ValidationException
    {
        return ValidationException::withMessages(['code' => 'We could not send or verify the security code. Try again later.']);
    }
}
