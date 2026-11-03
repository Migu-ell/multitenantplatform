<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\ConfirmPasswordCodeRequest;
use App\Http\Requests\Auth\RequestOwnPasswordCodeRequest;
use App\Models\User;
use App\Support\Auth\TenantPasswordChallenge;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class PasswordController extends Controller
{
    public function edit(Request $request): RedirectResponse
    {
        abort_unless($request->user()->role === 'shop_admin', 403);

        return redirect()->to(route('app.settings.index').'#account-password');
    }

    public function sendCode(RequestOwnPasswordCodeRequest $request, TenantPasswordChallenge $codes): RedirectResponse
    {
        $actor = $request->user();
        $challenge = $codes->issue($actor, 'self_change', $actor);
        $request->session()->put('password_change_challenge', $challenge);

        return redirect()->to(route('app.settings.index').'#account-password')->with('status', 'A six-digit code was sent to your registered email.');
    }

    public function update(ConfirmPasswordCodeRequest $request, TenantPasswordChallenge $codes): RedirectResponse
    {
        $actor = $request->user();
        abort_unless($actor->role === 'shop_admin', 403);
        $data = $request->validated();
        if ($request->session()->get('password_change_challenge') !== $data['challenge_id']) {
            throw ValidationException::withMessages(['code' => 'Request a code for this password change first.']);
        }
        $updated = $codes->complete($data['challenge_id'], $data['code'], $actor, 'self_change', $actor,
            function (User $target) use ($data): User {
                $target->forceFill(['password' => $data['password'], 'remember_token' => Str::random(60)])->save();

                return $target;
            });
        event(new PasswordReset($updated));
        auth('web')->logoutCurrentDevice();
        $request->session()->invalidate();
        $request->session()->regenerateToken();
        request()->attributes->set('tenant_activity_outcome', 'completed');

        return redirect()->route('login')->with('status', 'Password changed. Sign in with your new password.');
    }
}
