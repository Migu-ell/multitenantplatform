<?php

namespace App\Http\Controllers;

use App\Actions\Tenancy\UpdateAdministratorEmail;
use App\Http\Requests\Auth\RequestEmailChangeCodeRequest;
use App\Http\Requests\ProfileUpdateRequest;
use App\Models\User;
use App\Support\Auth\TenantPasswordChallenge;
use App\Support\Auth\TenantSessionFingerprint;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redirect;
use Illuminate\Validation\ValidationException;

class ProfileController extends Controller
{
    /**
     * Display the user's profile form.
     */
    public function edit(Request $request): RedirectResponse
    {
        return Redirect::route('app.settings.index');
    }

    /**
     * Update the user's profile information.
     */
    public function update(ProfileUpdateRequest $request, TenantPasswordChallenge $codes): RedirectResponse
    {
        abort_unless($request->user()->role === 'shop_admin' && $request->user()->is_active && $request->user()->belongsToCurrentTenant(), 403);

        $data = $request->validated();
        $user = $request->user();
        if ($data['email'] !== $user->email) {
            if (! isset($data['challenge_id'], $data['code']) || $request->session()->get('profile_email_challenge') !== $data['challenge_id']) {
                throw ValidationException::withMessages(['code' => 'Verify a code sent to your current email before changing the delivery address.']);
            }
            app(UpdateAdministratorEmail::class)->requestSelf(tenant(), $user, $data, $codes);
            $request->session()->forget(['profile_email_challenge', 'profile_new_email']);
            $request->session()->put(TenantSessionFingerprint::SESSION_KEY, TenantSessionFingerprint::for($user->fresh()));

            return Redirect::route('app.settings.index')->with('status', 'email-confirmation-sent');
        }
        DB::connection('tenant')->transaction(function () use ($user, $data): void {
            $fresh = User::query()->whereKey($user->getKey())->lockForUpdate()->firstOrFail();
            abort_unless($fresh->role === 'shop_admin' && $fresh->is_active, 403);
            UpdateAdministratorEmail::assertNoPendingChange((string) tenant('id'), $fresh->getKey());
            if ($fresh->email !== $data['email']) {
                throw ValidationException::withMessages(['email' => 'Your account email changed. Reload Settings before saving.']);
            }
            $fresh->fill(['name' => $data['name']])->save();
        });

        return Redirect::route('app.settings.index')->with('status', 'profile-updated');
    }

    public function sendEmailCode(RequestEmailChangeCodeRequest $request, TenantPasswordChallenge $codes): RedirectResponse
    {
        abort_unless($request->user()->role === 'shop_admin', 403);
        $data = $request->validated();
        $challenge = $codes->issue($request->user(), 'email_change', $request->user(), $data);
        $request->session()->put('profile_email_challenge', $challenge);
        $request->session()->put('profile_new_email', $data['new_email']);

        return Redirect::route('app.settings.index')->with('status', 'email-code-sent');
    }

    public function cancelEmailConfirmation(Request $request, UpdateAdministratorEmail $update): RedirectResponse
    {
        $user = $request->user();
        abort_unless($user instanceof User && $user->belongsToCurrentTenant(), 403);
        $update->cancel(tenant(), (int) $user->id, $user, 'self');

        return Redirect::route('app.settings.index')->with('status', 'email-confirmation-cancelled');
    }

    public function destroy(Request $request): RedirectResponse
    {
        abort(403);
    }
}
