<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\ConfirmPasswordCodeRequest;
use App\Models\User;
use App\Support\Auth\TenantPasswordChallenge;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class NewPasswordController extends Controller
{
    public function create(Request $request): View|RedirectResponse
    {
        if (! $request->session()->has('password_recovery_challenge')) {
            return redirect()->route('password.request');
        }

        return view('auth.reset-password', [
            'email' => $request->session()->get('password_recovery_email'),
            'challengeId' => $request->session()->get('password_recovery_challenge'),
            'resendAvailableAt' => $request->session()->get('password_recovery_resend_available_at', 0),
        ]);
    }

    public function store(ConfirmPasswordCodeRequest $request, TenantPasswordChallenge $codes): RedirectResponse
    {
        $data = $request->validated();
        $email = Str::lower(trim($data['email']));
        $user = User::where('email', $email)->where('role', 'shop_admin')->where('is_active', true)->first();
        if ($user === null || $request->session()->get('password_recovery_email') !== $email
            || $request->session()->get('password_recovery_challenge') !== $data['challenge_id']) {
            throw ValidationException::withMessages(['code' => 'The code is invalid or expired. Request a new code.']);
        }
        $challengeId = $request->session()->has('password_recovery_resend_available_at')
            ? $codes->resolveForgotPublicChallenge($email, $data['challenge_id'])
            : $data['challenge_id'];
        if ($challengeId === null) {
            throw ValidationException::withMessages(['code' => 'The code is invalid or expired. Request a new code.']);
        }
        $updated = $codes->complete($challengeId, $data['code'], $user, 'forgot', null,
            function (User $target) use ($data): User {
                $target->forceFill(['password' => $data['password'], 'remember_token' => Str::random(60)])->save();

                return $target;
            });
        event(new PasswordReset($updated));
        $request->session()->forget(['password_recovery_email', 'password_recovery_challenge', 'password_recovery_resend_available_at']);
        $request->session()->regenerate();

        return redirect()->route('login')->with('status', 'Password reset. Sign in with your new password.');
    }
}
