@php
    $user = Auth::user();
    $dashboardUrl = Route::has('app.dashboard')
        ? route('app.dashboard')
        : (Route::has('dashboard') ? route('dashboard') : url('/dashboard'));
@endphp

<nav aria-label="Account navigation" class="border-b border-divider bg-surface">
    <div class="mx-auto flex min-h-16 max-w-content items-center gap-4 px-4 sm:px-6 lg:px-8">
        <a
            href="{{ $dashboardUrl }}"
            class="inline-flex min-h-control items-center gap-3 rounded-control focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-focus"
        >
            <span class="flex h-9 w-9 items-center justify-center rounded-control bg-primary text-app-label text-surface" aria-hidden="true">
                M
            </span>
            <span class="text-app-title text-ink">MAGJP</span>
        </a>

        <div class="hidden self-stretch sm:flex sm:items-stretch">
            <x-nav-link :href="$dashboardUrl" :active="request()->routeIs('app.dashboard', 'dashboard')">
                Dashboard
            </x-nav-link>
        </div>

        <div class="ml-auto hidden items-center gap-2 sm:flex">
            @if (Route::has('profile.edit'))
                <a href="{{ route('profile.edit') }}" class="btn-ghost px-3">
                    Profile
                </a>
            @endif

            <form method="POST" action="{{ route('logout') }}">
                @csrf
                <button type="submit" class="btn-ghost px-3">Log out</button>
            </form>
        </div>

        <details class="relative ml-auto sm:hidden">
            <summary
                class="btn-icon list-none [&::-webkit-details-marker]:hidden"
                aria-label="Open account navigation"
            >
                <x-lucide name="menu" class="h-6 w-6" />
            </summary>

            <div class="absolute right-0 z-dropdown mt-2 w-[calc(100vw-2rem)] max-w-sm rounded-control bg-surface p-2 shadow-floating ring-1 ring-divider">
                @if ($user)
                    <div class="px-3 py-3">
                        <p class="truncate text-app-label text-ink">{{ $user->name }}</p>
                        <p class="truncate text-app-body-sm text-ink-muted">{{ $user->email }}</p>
                    </div>
                @endif

                <div class="space-y-1 border-t border-divider pt-2">
                    <x-responsive-nav-link :href="$dashboardUrl" :active="request()->routeIs('app.dashboard', 'dashboard')">
                        Dashboard
                    </x-responsive-nav-link>

                    @if (Route::has('profile.edit'))
                        <x-responsive-nav-link :href="route('profile.edit')" :active="request()->routeIs('profile.edit')">
                            Profile
                        </x-responsive-nav-link>
                    @endif

                    <form method="POST" action="{{ route('logout') }}">
                        @csrf
                        <button
                            type="submit"
                            class="flex min-h-control w-full items-center rounded-control px-3 text-start text-app-label text-ink transition duration-state hover:bg-surface-subtle focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-focus"
                        >
                            Log out
                        </button>
                    </form>
                </div>
            </div>
        </details>
    </div>
</nav>
