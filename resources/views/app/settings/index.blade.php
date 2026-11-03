<x-layouts.app title="Settings - Multi Tenant Platform">
    <div class="mx-auto max-w-4xl space-y-6">
        <header>
            <h1 class="text-2xl font-semibold text-slate-950">Settings</h1>
            <p class="mt-2 text-sm text-slate-600">{{ $role === 'shop_admin' ? 'Your account, password, and shop appearance.' : 'Your account and password.' }}</p>
        </header>

        @if (session('success'))
            <p role="status" class="text-sm font-medium text-emerald-800">{{ session('success') }}</p>
        @endif

        <section class="rounded-xl border border-slate-200 bg-white p-5 sm:p-7" aria-labelledby="profile-information-heading">
            @if ($role === 'shop_admin')
                <div class="max-w-xl">
                    @include('profile.partials.update-profile-information-form')
                </div>
            @else
                <h2 id="profile-information-heading" class="text-lg font-semibold text-slate-950">Account information</h2>
                <dl class="mt-4 grid gap-4 text-sm sm:grid-cols-2">
                    <div><dt class="font-medium text-slate-600">Name</dt><dd class="mt-1 break-words text-slate-950">{{ $user->name }}</dd></div>
                    <div><dt class="font-medium text-slate-600">Username</dt><dd class="mt-1 break-all text-slate-950">{{ $user->username ?: 'Not assigned' }}</dd></div>
                    <div><dt class="font-medium text-slate-600">Contact email</dt><dd class="mt-1 break-all text-slate-950">{{ $user->email ?: 'Not provided' }}</dd></div>
                    <div><dt class="font-medium text-slate-600">Role</dt><dd class="mt-1 text-slate-950">{{ ucfirst($role) }}</dd></div>
                </dl>
            @endif
        </section>

        <section id="account-password" class="scroll-mt-20 rounded-xl border border-slate-200 bg-white p-5 sm:p-7" aria-labelledby="settings-password-heading">
            <div class="max-w-xl">
                <h2 id="settings-password-heading" class="text-lg font-semibold text-slate-950">Change password</h2>
                @include('app.settings.partials.password')
            </div>
        </section>

        @if ($role === 'shop_admin')
            <details class="rounded-xl border border-slate-200 bg-white p-5 sm:p-7" @if ($errors->has('theme')) open @endif>
                <summary class="w-fit cursor-pointer text-lg font-semibold text-slate-950 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-4 focus-visible:outline-teal-700">Workspace appearance</summary>
                <div class="mt-5">
                    @include('app.settings.partials.appearance')
                </div>
            </details>
        @endif
    </div>
</x-layouts.app>
