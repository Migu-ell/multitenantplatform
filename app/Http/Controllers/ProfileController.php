<?php

namespace App\Http\Controllers;

use App\Http\Requests\Auth\RequestEmailChangeCodeRequest;
use App\Http\Requests\ProfileUpdateRequest;
use App\Models\User;
use App\Support\Auth\TenantPasswordChallenge;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Redirect;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class ProfileController extends Controller
{
    /**
     * Display the user's profile form.
     */
    public function edit(Request $request): View
    {
        return view('profile.edit', [
            'user' => $request->user(),
        ]);
    }

    /**
     * Update the user's profile information.
     */
    public function update(ProfileUpdateRequest $request, TenantPasswordChallenge $codes): RedirectResponse
    {
        $data = $request->validated();
        $user = $request->user();
        if ($user->role === 'shop_admin' && $data['email'] !== $user->email) {
            if (! isset($data['challenge_id'], $data['code']) || $request->session()->get('profile_email_challenge') !== $data['challenge_id']) {
                throw ValidationException::withMessages(['code' => 'Verify a code sent to your current email before changing the delivery address.']);
            }
            $codes->complete($data['challenge_id'], $data['code'], $user, 'email_change', $user,
                function (User $target) use ($data): void {
                    $target->forceFill(['name' => $data['name'], 'email' => $data['email'], 'email_verified_at' => null])->save();
                }, ['new_email' => $data['email']]);
            $request->session()->forget(['profile_email_challenge', 'profile_new_email']);

            return Redirect::route('profile.edit')->with('status', 'profile-updated');
        }
        $user->fill(['name' => $data['name'], 'email' => $data['email']]);

        if ($request->user()->isDirty('email')) {
            $request->user()->email_verified_at = null;
        }

        $request->user()->save();

        return Redirect::route('profile.edit')->with('status', 'profile-updated');
    }

    public function sendEmailCode(RequestEmailChangeCodeRequest $request, TenantPasswordChallenge $codes): RedirectResponse
    {
        abort_unless($request->user()->role === 'shop_admin', 403);
        $data = $request->validated();
        $challenge = $codes->issue($request->user(), 'email_change', $request->user(), $data);
        $request->session()->put('profile_email_challenge', $challenge);
        $request->session()->put('profile_new_email', $data['new_email']);

        return Redirect::route('profile.edit')->with('status', 'email-code-sent');
    }

    /**
     * Delete the user's account.
     */
    public function destroy(Request $request): RedirectResponse
    {
        $request->validateWithBag('userDeletion', [
            'password' => ['required', 'current_password'],
        ]);

        $user = $request->user();

        Auth::logout();

        $user->delete();

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return Redirect::to('/');
    }
}
