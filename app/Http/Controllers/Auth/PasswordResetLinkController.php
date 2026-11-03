<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\RequestPasswordCodeRequest;
use App\Models\User;
use App\Support\Auth\TenantPasswordChallenge;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class PasswordResetLinkController extends Controller
{
    public function create(): View
    {
        return view('auth.forgot-password');
    }

    public function store(RequestPasswordCodeRequest $request, TenantPasswordChallenge $codes): RedirectResponse
    {
        $email = Str::lower(trim($request->validated('email')));
        $publicState = $codes->forgotPublicState($email);
        $user = User::where('email', $email)->where('role', 'shop_admin')->where('is_active', true)->first();
        if ($user !== null) {
            try {
                $codes->attachForgotPublicChallenge($email, $publicState['id'], $codes->issue($user, 'forgot'));
            } catch (ValidationException) {
                $codes->attachExistingForgotChallenge($email, $publicState['id'], $user);
            }
        }
        $request->session()->put('password_recovery_email', $email);
        $request->session()->put('password_recovery_challenge', $publicState['id']);
        $request->session()->put('password_recovery_resend_available_at', $publicState['resend_available_at']);

        return redirect()->route('password.reset')->with('status', 'If this is an active shop admin account, a six-digit code has been sent to its registered email.');
    }
}
