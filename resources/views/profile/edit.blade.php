<x-layouts.app title="My profile">
    <div class="page-shell max-w-4xl">
        <header>
            <h1 class="page-heading">My profile</h1>
            <p class="page-subheading">Your account details and password.</p>
        </header>
        <section class="surface-panel p-5 sm:p-8" aria-labelledby="profile-information-heading">
            @if ($user->role === 'shop_admin')
                <div class="max-w-xl">
                    @include('profile.partials.update-profile-information-form')
                </div>
            @else
                <h2 id="profile-information-heading" class="section-heading">Account information</h2>
                <dl class="mt-5 grid gap-5 sm:grid-cols-2">
                    <div><dt class="text-sm font-medium text-slate-600">Name</dt><dd class="mt-1 break-words text-sm text-slate-950">{{ $user->name }}</dd></div>
                    <div><dt class="text-sm font-medium text-slate-600">Staff username</dt><dd class="mt-1 break-all text-sm text-slate-950">{{ $user->username ?: 'Not assigned — use your existing email login until your shop administrator assigns a username.' }}</dd></div>
                    <div><dt class="text-sm font-medium text-slate-600">Contact email</dt><dd class="mt-1 break-all text-sm text-slate-950">{{ $user->email ?: 'Not provided' }}</dd></div>
                    <div><dt class="text-sm font-medium text-slate-600">Role</dt><dd class="mt-1 text-sm text-slate-950">{{ ucfirst(str_replace('_', ' ', $user->role)) }}</dd></div>
                </dl>
            @endif
        </section>
        <section class="surface-panel p-5 sm:p-8">
            <div class="max-w-xl">
                @include('profile.partials.update-password-form')
            </div>
        </section>
    </div>
</x-layouts.app>
