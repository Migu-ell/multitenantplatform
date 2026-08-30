<section>
    <header>
        <h2 class="section-heading">Change password</h2>

        <p class="section-description">
            Use a new password with at least 8 characters that is difficult for other people to guess.
        </p>
    </header>

    <form method="post" action="{{ route('password.update') }}" class="mt-6 space-y-5">
        @csrf
        @method('put')

        <x-form-errors bag="updatePassword" title="We could not change your password." />

        <div>
            <x-input-label for="update_password_current_password" value="Current password" :required="true" />
            <x-text-input
                id="update_password_current_password"
                name="current_password"
                type="password"
                class="mt-2 block w-full"
                required
                autocomplete="current-password"
            />
            <x-input-error
                :messages="$errors->updatePassword->get('current_password')"
                for="current_password"
                class="mt-2"
            />
        </div>

        <div>
            <x-input-label for="update_password_password" value="New password" :required="true" />
            <p id="update_password_password-help" class="form-help">Use at least 8 characters.</p>
            <x-text-input
                id="update_password_password"
                name="password"
                type="password"
                class="mt-2 block w-full"
                required
                autocomplete="new-password"
                aria-describedby="update_password_password-help"
            />
            <x-input-error
                :messages="$errors->updatePassword->get('password')"
                for="password"
                class="mt-2"
            />
        </div>

        <div>
            <x-input-label for="update_password_password_confirmation" value="Confirm new password" :required="true" />
            <x-text-input
                id="update_password_password_confirmation"
                name="password_confirmation"
                type="password"
                class="mt-2 block w-full"
                required
                autocomplete="new-password"
            />
            <x-input-error
                :messages="$errors->updatePassword->get('password_confirmation')"
                for="password_confirmation"
                class="mt-2"
            />
        </div>

        <div class="flex flex-wrap items-center gap-3">
            <x-primary-button>Change password</x-primary-button>

            @if (session('status') === 'password-updated')
                <p class="text-app-body-sm font-medium text-success" role="status">
                    Password changed.
                </p>
            @endif
        </div>
    </form>
</section>
