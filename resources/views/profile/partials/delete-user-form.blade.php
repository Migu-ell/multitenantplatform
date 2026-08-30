<section class="space-y-6">
    <header>
        <h2 class="section-heading text-danger">Delete account</h2>

        <p class="section-description">
            Permanently remove your MAGJP user account. You will be signed out, and records tied to this account may also be deleted. This cannot be undone.
        </p>
    </header>

    <x-danger-button
        type="button"
        x-on:click.prevent="$dispatch('open-modal', 'confirm-user-deletion')"
    >
        Delete account
    </x-danger-button>

    <x-modal
        name="confirm-user-deletion"
        :show="$errors->userDeletion->isNotEmpty()"
        max-width="lg"
        labelledby="confirm-user-deletion-title"
        focusable
    >
        <form method="post" action="{{ route('profile.destroy') }}" class="p-5 sm:p-6">
            @csrf
            @method('delete')

            <h2 id="confirm-user-deletion-title" class="pr-12 text-app-title text-ink">
                Permanently delete your account?
            </h2>

            <p class="mt-2 max-w-copy text-app-body-sm text-ink-muted">
                Enter your current password to confirm. Your account and records linked to it may be removed permanently.
            </p>

            <div class="mt-5">
                <x-input-label for="delete_account_password" value="Current password" :required="true" />

                <input
                    id="delete_account_password"
                    name="password"
                    type="password"
                    class="form-control mt-2 block w-full"
                    required
                    autocomplete="current-password"
                    @if ($errors->userDeletion->has('password')) aria-invalid="true" aria-describedby="delete_account_password-error" @endif
                >

                <x-input-error
                    id="delete_account_password-error"
                    :messages="$errors->userDeletion->get('password')"
                    class="mt-2"
                />
            </div>

            <div class="mt-6 flex flex-col-reverse gap-3 sm:flex-row sm:justify-end">
                <x-secondary-button class="w-full sm:w-auto" x-on:click="$dispatch('close')">
                    Cancel
                </x-secondary-button>

                <x-danger-button class="w-full sm:w-auto">
                    Delete account permanently
                </x-danger-button>
            </div>
        </form>
    </x-modal>
</section>
