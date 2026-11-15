<?php

namespace App\Http\Requests\Auth;

use App\Models\User;
use App\Support\Legal\PolicyDocument;
use Illuminate\Auth\Events\Lockout;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class LoginRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'email' => ['required', 'string', 'max:255'],
            'password' => ['required', 'string'],
            'remember' => ['sometimes', 'boolean'],
        ];

    }

    /**
     * Attempt to authenticate the request's credentials.
     *
     * @throws ValidationException
     */
    public function authenticate(): void
    {
        $this->ensureIsNotRateLimited();

        $guard = $this->guardName();
        $identity = trim((string) $this->input('email'));
        $credentials = ['password' => $this->input('password')];
        $credentials['is_active'] = true;

        if ($guard === 'central') {
            $credentials['email'] = $identity;
            $credentials['role'] = 'super_admin';
        } elseif (! tenancy()->initialized || tenant('status') !== 'active') {
            RateLimiter::hit($this->throttleKey());

            throw ValidationException::withMessages([
                'email' => 'This tenant workspace is not active.',
            ]);
        } elseif (str_contains($identity, '@')) {
            $credentials['email'] = $identity;
            $credentials[] = static function ($query): void {
                $query->where(function ($query): void {
                    $query->where('role', 'shop_admin')
                        ->orWhere(function ($query): void {
                            $query->whereIn('role', User::STAFF_ROLES)->whereNull('username');
                        });
                });
            };
        } else {
            $credentials['username'] = strtolower($identity);
            $credentials[] = static function ($query): void {
                $query->whereIn('role', User::STAFF_ROLES);
            };
        }

        Auth::guard($guard)->setRememberDuration((int) config('auth.remember_minutes', 43_200));

        $mayLogin = function ($user) use ($guard): bool {
            if ($guard !== 'web' || ! config('legal.require_terms_acceptance')) {
                return true;
            }
            $policies = app(PolicyDocument::class);
            if (! $policies->bothReady()) {
                return true;
            }
            $version = $policies->load('terms')['version'];
            if ($user->terms_accepted_at !== null && $user->terms_accepted_version === $version) {
                return true;
            }
            if ($this->filled('terms_version') && $this->input('terms_version') !== $version) {
                throw ValidationException::withMessages([
                    'terms_version' => 'The Terms have changed. Reload the page and review the current version.',
                ]);
            }
            if (! $this->boolean('terms_accepted') || $this->input('terms_version') !== $version) {
                throw ValidationException::withMessages([
                    'terms_accepted' => 'Read and agree to the current Terms and Conditions to log in.',
                ]);
            }
            $user->forceFill(['terms_accepted_version' => $version, 'terms_accepted_at' => now()])->save();

            return true;
        };

        if (! Auth::guard($guard)->attemptWhen($credentials, $mayLogin, $this->boolean('remember'))) {
            RateLimiter::hit($this->throttleKey());

            throw ValidationException::withMessages([
                'email' => trans('auth.failed'),
            ]);
        }

        if (! $this->boolean('remember')) {
            Cookie::queue(Cookie::forget(Auth::guard($guard)->getRecallerName()));
        }

        RateLimiter::clear($this->throttleKey());
    }

    /**
     * Ensure the login request is not rate limited.
     *
     * @throws ValidationException
     */
    public function ensureIsNotRateLimited(): void
    {
        if (! RateLimiter::tooManyAttempts($this->throttleKey(), 5)) {
            return;
        }

        event(new Lockout($this));

        $seconds = RateLimiter::availableIn($this->throttleKey());

        throw ValidationException::withMessages([
            'email' => trans('auth.throttle', [
                'seconds' => $seconds,
                'minutes' => ceil($seconds / 60),
            ]),
        ]);
    }

    /**
     * Get the rate limiting throttle key for the request.
     */
    public function throttleKey(): string
    {
        return Str::transliterate(
            $this->guardName().'|'.$this->getHost().'|'.Str::lower($this->string('email')).'|'.$this->ip()
        );
    }

    public function guardName(): string
    {
        return in_array($this->getHost(), config('tenancy.central_domains', []), true)
            ? 'central'
            : 'web';
    }
}
