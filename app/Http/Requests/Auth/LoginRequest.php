<?php

namespace App\Http\Requests\Auth;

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
                            $query->whereIn('role', ['cashier', 'technician'])->whereNull('username');
                        });
                });
            };
        } else {
            $credentials['username'] = strtolower($identity);
            $credentials[] = static function ($query): void {
                $query->whereIn('role', ['cashier', 'technician']);
            };
        }

        Auth::guard($guard)->setRememberDuration((int) config('auth.remember_minutes', 43_200));

        if (! Auth::guard($guard)->attempt($credentials, $this->boolean('remember'))) {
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
