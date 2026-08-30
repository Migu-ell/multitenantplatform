<x-app-layout>
    <x-slot name="title">Profile</x-slot>

    <x-slot name="header">
        <h1 class="page-heading">Account profile</h1>
        <p class="page-subheading">
            Keep your sign-in details accurate and protect access to your shop workspace.
        </p>
    </x-slot>

    <div class="page-shell max-w-4xl">
        <section class="rounded-surface border border-divider bg-surface p-4 sm:p-6">
            <div class="max-w-2xl">
                @include('profile.partials.update-profile-information-form')
            </div>
        </section>

        <section class="rounded-surface border border-divider bg-surface p-4 sm:p-6">
            <div class="max-w-2xl">
                @include('profile.partials.update-password-form')
            </div>
        </section>

        <section class="rounded-surface border border-danger/30 bg-surface p-4 sm:p-6">
            <div class="max-w-2xl">
                @include('profile.partials.delete-user-form')
            </div>
        </section>
    </div>
</x-app-layout>
