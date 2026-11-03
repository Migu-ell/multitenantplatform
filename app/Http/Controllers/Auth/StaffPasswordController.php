<?php

namespace App\Http\Controllers\Auth;

use App\Actions\Sales\BuildOfflineOwnerKeyAction;
use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\UpdateStaffPasswordRequest;
use App\Models\User;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class StaffPasswordController extends Controller
{
    public function edit(Request $request, BuildOfflineOwnerKeyAction $offlineOwner): View|RedirectResponse
    {
        abort_unless(in_array($request->user('web')?->role, ['cashier', 'technician'], true), 403);

        if (! $request->user('web')->password_change_required) {
            return redirect()->to(route('app.settings.index').'#account-password');
        }

        return view('auth.staff-change-password', [
            'offlineOwnerKey' => $offlineOwner->execute(tenant(), $request->user('web')),
        ]);
    }

    public function update(UpdateStaffPasswordRequest $request): RedirectResponse
    {
        $data = $request->validated();
        $actor = $request->user('web');

        $updated = DB::connection('tenant')->transaction(function () use ($actor, $data): User {
            $target = User::query()->whereKey($actor->getKey())->lockForUpdate()->firstOrFail();
            abort_unless($target->belongsToCurrentTenant()
                && $target->is_active
                && in_array($target->role, ['cashier', 'technician'], true), 403);

            if (! Hash::check($data['current_password'], $target->getAuthPassword())) {
                throw ValidationException::withMessages(['current_password' => 'The current password is incorrect.']);
            }
            if (Hash::check($data['password'], $target->getAuthPassword())) {
                throw ValidationException::withMessages(['password' => 'Choose a new password.']);
            }

            $target->forceFill([
                'password' => $data['password'],
                'password_change_required' => false,
                'remember_token' => Str::random(60),
            ])->save();

            return $target;
        }, 1);

        event(new PasswordReset($updated));
        auth('web')->logoutCurrentDevice();
        $request->session()->invalidate();
        $request->session()->regenerateToken();
        request()->attributes->set('tenant_activity_outcome', 'completed');

        return redirect()->route('login')->with('status', 'Password changed. Sign in with your new password.');
    }
}
