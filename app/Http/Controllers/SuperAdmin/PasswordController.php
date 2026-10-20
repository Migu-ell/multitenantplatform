<?php

declare(strict_types=1);

namespace App\Http\Controllers\SuperAdmin;

use App\Http\Controllers\Controller;
use App\Models\CentralUser;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;

final class PasswordController extends Controller
{
    public function edit()
    {
        return view('super-admin.settings.password');
    }

    public function update(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'current_password' => ['required', 'string', 'current_password:central'],
            'password' => ['required', 'string', 'confirmed', 'different:current_password', Password::min(12), 'max:72'],
        ]);
        $user = DB::connection('central')->transaction(function () use ($request, $data): CentralUser {
            $user = CentralUser::whereKey($request->user('central')->getKey())->lockForUpdate()->firstOrFail();
            if (! Hash::check($data['current_password'], $user->getAuthPassword())) {
                throw ValidationException::withMessages(['current_password' => 'The current password is incorrect.']);
            }
            $user->forceFill(['password' => $data['password'], 'remember_token' => Str::random(60)])->save();

            return $user;
        });
        event(new PasswordReset($user));
        Auth::guard('central')->logoutCurrentDevice();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('admin.login')->with('status', 'Password changed. Sign in with your new password.');
    }
}
