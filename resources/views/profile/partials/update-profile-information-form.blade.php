<section x-data="{ proposedEmail: @js(old('new_email', old('email', session('profile_new_email', $user->email)))) }">
    <header>
        <h2 id="profile-information-heading" class="text-lg font-medium text-gray-900">
            {{ __('Profile Information') }}
        </h2>

        <p class="mt-1 text-sm text-gray-600">
            {{ __("Update your name and email address.") }}
        </p>
    </header>

    @if (! empty($emailConfirmationPending))
        <div class="mt-4 rounded-xl border border-teal-200 bg-teal-50 p-4 text-sm text-teal-950">
            <p class="font-semibold">Waiting for confirmation</p>
            <p class="mt-1">A confirmation link was sent to <strong class="break-all">{{ $emailConfirmationPending['email'] }}</strong>. Your current email remains active until you confirm the new address.</p>
            <p class="mt-1">Link expires {{ \Carbon\CarbonImmutable::createFromTimestamp($emailConfirmationPending['expires_at'], 'Asia/Manila')->format('M j, Y, g:i A') }} (Manila).</p>
            <form method="POST" action="{{ route('profile.email.cancel') }}" class="mt-3">
                @csrf
                <button type="submit" class="min-h-11 font-semibold text-teal-800 underline underline-offset-4 hover:text-teal-950">Cancel pending email change</button>
            </form>
        </div>
    @endif

    <form id="send-verification" method="post" action="{{ route('verification.send') }}">
        @csrf
    </form>

    @if ($user->role === 'shop_admin')
        <form id="request-email-code" method="post" action="{{ route('profile.email.code') }}">
            @csrf
            <input type="hidden" name="new_email" :value="proposedEmail">
        </form>
    @endif

    <form method="post" action="{{ route('profile.update') }}" class="mt-6 space-y-6">
        @csrf
        @method('patch')

        <div>
            <x-input-label for="name" :value="__('Name')" />
            <x-text-input id="name" name="name" type="text" class="mt-1 block w-full" :value="old('name', $user->name)" required autocomplete="name" />
            <x-input-error class="mt-2" :messages="$errors->get('name')" />
        </div>

        <div>
            <x-input-label for="email" :value="__('Email')" />
            <x-text-input id="email" name="email" type="email" class="mt-1 block w-full" :value="old('new_email', old('email', session('profile_new_email', $user->email)))" x-model="proposedEmail" required autocomplete="username" />
            <x-input-error class="mt-2" :messages="$errors->get('email')" />

            @if ($user instanceof \Illuminate\Contracts\Auth\MustVerifyEmail && ! $user->hasVerifiedEmail())
                <div>
                    <p class="text-sm mt-2 text-gray-800">
                        {{ __('Your email address is unverified.') }}

                        <button form="send-verification" class="underline text-sm text-gray-600 hover:text-gray-900 rounded-md focus:outline-none focus:ring-2 focus:ring-offset-2 focus:ring-indigo-500">
                            {{ __('Resend verification email') }}
                        </button>
                    </p>

                    @if (session('status') === 'verification-link-sent')
                        <p class="mt-2 font-medium text-sm text-green-700">
                            {{ __('A new verification link has been sent to your email address.') }}
                        </p>
                    @endif
                </div>
            @endif
        </div>

        @if ($user->role === 'shop_admin')
            <div x-show="proposedEmail !== @js($user->email)" x-cloak class="space-y-3">
                <p class="text-sm text-slate-600">A code sent to your current address authorizes the request. You must then confirm the new address from its inbox. Your current email stays active until confirmation.</p>
                <button type="submit" form="request-email-code" class="text-sm font-semibold text-teal-700 underline">Send email-change code</button>
                @if (session('status') === 'email-code-sent')
                    <p role="status" class="text-sm text-emerald-700">A six-digit code was sent to your current email.</p>
                @endif
                <input type="hidden" name="challenge_id" value="{{ session('profile_email_challenge') }}">
                <label for="email-change-code" class="block text-sm font-medium text-slate-800">Email-change code</label>
                <x-text-input id="email-change-code" name="code" type="text" inputmode="numeric" maxlength="6" pattern="[0-9]{6}" autocomplete="one-time-code" class="block w-full" />
                <x-input-error :messages="old('email') || old('new_email') ? $errors->get('code') : []" class="mt-2" />
                <x-input-error :messages="old('email') || old('new_email') ? $errors->get('challenge_id') : []" class="mt-2" />
            </div>
        @endif

        <div class="flex items-center gap-4">
            <x-primary-button>{{ __('Save') }}</x-primary-button>

            @if (session('status') === 'profile-updated')
                <p
                    x-data="{ show: true }"
                    x-show="show"
                    x-transition
                    x-init="setTimeout(() => show = false, 2000)"
                    class="text-sm text-gray-600"
                >{{ __('Saved.') }}</p>
            @endif
        </div>
    </form>
</section>
