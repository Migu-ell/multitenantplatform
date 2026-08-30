<section>
    <header>
        <h2 class="section-heading">Profile information</h2>

        <p class="section-description">
            Update the name and email address used for your MAGJP account.
        </p>
    </header>

    <form id="send-verification" method="post" action="{{ route('verification.send') }}">
        @csrf
    </form>

    <form method="post" action="{{ route('profile.update') }}" class="mt-6">
        @csrf
        @method('patch')

        <x-form-errors title="We could not update your profile." />

        <x-input
            id="name"
            name="name"
            type="text"
            label="Name"
            :value="$user->name"
            autocomplete="name"
            required
        />

        <x-input
            id="email"
            name="email"
            type="email"
            label="Email address"
            :value="$user->email"
            autocomplete="email"
            required
        />

        @if ($user instanceof \Illuminate\Contracts\Auth\MustVerifyEmail && ! $user->hasVerifiedEmail())
            <div class="alert alert-warning mb-5">
                <p class="text-app-label">Your email address is not verified.</p>
                <p class="mt-1">
                    Verify your email to keep account recovery and security notices available.
                </p>

                <button form="send-verification" type="submit" class="btn-secondary mt-3">
                    Resend verification email
                </button>
            </div>

            @if (session('status') === 'verification-link-sent')
                <p class="alert alert-success mb-5" role="status">
                    A new verification link has been sent to your email address.
                </p>
            @endif
        @endif

        <div class="flex flex-wrap items-center gap-3">
            <x-primary-button>Save profile</x-primary-button>

            @if (session('status') === 'profile-updated')
                <p class="text-app-body-sm font-medium text-success" role="status">
                    Profile saved.
                </p>
            @endif
        </div>
    </form>
</section>
