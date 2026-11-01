<section x-data="{ proposedEmail: @js(old('new_email', old('email', session('profile_new_email', $user->email)))) }">
    <header>
        <h2 id="profile-information-heading" class="text-lg font-medium text-gray-900 dark:text-gray-100">
            {{ __('Profile Information') }}
        </h2>

        <p class="mt-1 text-sm text-gray-600 dark:text-gray-400">
            {{ __("Update your name and email address.") }}
        </p>
    </header>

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
            <x-text-input id="name" name="name" type="text" class="mt-1 block w-full" :value="old('name', $user->name)" required autofocus autocomplete="name" />
            <x-input-error class="mt-2" :messages="$errors->get('name')" />
        </div>

        <div>
            <x-input-label for="email" :value="__('Email')" />
            <x-text-input id="email" name="email" type="email" class="mt-1 block w-full" :value="old('new_email', old('email', session('profile_new_email', $user->email)))" x-model="proposedEmail" required autocomplete="username" />
            <x-input-error class="mt-2" :messages="$errors->get('email')" />

            @if ($user instanceof \Illuminate\Contracts\Auth\MustVerifyEmail && ! $user->hasVerifiedEmail())
                <div>
                    <p class="text-sm mt-2 text-gray-800 dark:text-gray-200">
                        {{ __('Your email address is unverified.') }}

                        <button form="send-verification" class="underline text-sm text-gray-600 dark:text-gray-400 hover:text-gray-900 dark:hover:text-gray-100 rounded-md focus:outline-none focus:ring-2 focus:ring-offset-2 focus:ring-indigo-500 dark:focus:ring-offset-gray-800">
                            {{ __('Resend verification email') }}
                        </button>
                    </p>

                    @if (session('status') === 'verification-link-sent')
                        <p class="mt-2 font-medium text-sm text-green-600 dark:text-green-400">
                            {{ __('A new verification link has been sent to your email address.') }}
                        </p>
                    @endif
                </div>
            @endif
        </div>

        @if ($user->role === 'shop_admin')
            <div x-show="proposedEmail !== @js($user->email)" x-cloak class="space-y-3">
                <p class="text-sm text-slate-600">Changing the email used for password codes requires a code sent to your current address.</p>
                <button type="submit" form="request-email-code" class="text-sm font-semibold text-teal-700 underline">Send email-change code</button>
                @if (session('status') === 'email-code-sent')
                    <p role="status" class="text-sm text-emerald-700">A six-digit code was sent to your current email.</p>
                @endif
                <input type="hidden" name="challenge_id" value="{{ session('profile_email_challenge') }}">
                <label for="email-change-code" class="block text-sm font-medium text-slate-800">Email-change code</label>
                <x-text-input id="email-change-code" name="code" type="text" inputmode="numeric" maxlength="6" pattern="[0-9]{6}" autocomplete="one-time-code" class="block w-full" />
                <x-input-error :messages="$errors->get('code')" class="mt-2" />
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
                    class="text-sm text-gray-600 dark:text-gray-400"
                >{{ __('Saved.') }}</p>
            @endif
        </div>
    </form>
</section>
