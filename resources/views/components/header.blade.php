@php
    $isAdmin = request()->routeIs('admin.*');
    $user = auth()->user();
    $roleLabels = [
        'super_admin' => 'Super Admin',
        'shop_admin' => 'Shop Admin',
        'cashier' => 'Cashier',
        'technician' => 'Technician',
    ];
    $roleLabel = $roleLabels[$user?->role] ?? 'User';
    $workspaceLabel = $isAdmin ? 'Platform Admin' : 'Shop';
@endphp
<header class="sticky top-0 z-40 border-b border-slate-200/80 bg-white/90 shadow-sm shadow-slate-200/50 text-slate-900 backdrop-blur">
    <div class="mx-auto flex max-w-7xl items-center gap-4 px-4 py-3 sm:px-6 lg:px-8">
        <button type="button" @click="sidebarOpen = !sidebarOpen" aria-label="Toggle navigation" class="inline-flex h-11 w-11 items-center justify-center rounded-xl border border-slate-200 bg-white text-slate-600 shadow-sm transition hover:bg-slate-50 hover:text-slate-950 focus:outline-none focus:ring-2 focus:ring-teal-500/25 lg:hidden">
            <i class="fas fa-bars text-sm"></i>
        </button>

        <div class="min-w-0">
            <div class="flex items-center gap-2 text-[11px] font-semibold uppercase tracking-[0.16em] text-slate-500">
                <span>{{ $workspaceLabel }}</span>
                <span class="hidden h-1 w-1 rounded-full bg-slate-300 sm:block"></span>
                <span class="hidden text-teal-700 sm:inline">{{ $roleLabel }}</span>
            </div>
            <h2 class="mt-0.5 truncate text-lg font-semibold tracking-tight text-slate-950">Multi Tenant Platform</h2>
        </div>

        <div class="hidden flex-1 md:block">
            <div class="relative mx-auto max-w-xl">
                <span class="pointer-events-none absolute inset-y-0 left-0 flex items-center pl-3.5 text-slate-400">
                    <i class="fas fa-search text-sm"></i>
                </span>
                <input type="search" aria-label="Search products, sales, repairs" placeholder="Search products, sales, repairs"
                       class="h-11 w-full rounded-xl border border-slate-200 bg-slate-50 py-2.5 pl-10 pr-4 text-sm text-slate-900 placeholder:text-slate-400 transition focus:border-teal-500 focus:bg-white focus:outline-none focus:ring-4 focus:ring-teal-500/10" />
            </div>
        </div>

        <div class="ml-auto flex items-center gap-2">
            <button type="button" title="No new notifications" aria-label="Notifications" class="inline-flex h-11 w-11 items-center justify-center rounded-xl border border-slate-200 bg-white text-slate-500 shadow-sm transition hover:bg-slate-50 hover:text-slate-950 focus:outline-none focus:ring-2 focus:ring-teal-500/25">
                <i class="fas fa-bell text-sm"></i>
            </button>

            <x-dropdown align="right" width="48">
                <x-slot name="trigger">
                    <button type="button" aria-label="Open account menu" class="inline-flex min-h-11 items-center gap-3 rounded-xl border border-slate-200 bg-white px-3 py-2 text-sm text-slate-700 shadow-sm transition hover:bg-slate-50 focus:outline-none focus:ring-2 focus:ring-teal-500/25">
                        <span class="flex h-9 w-9 shrink-0 items-center justify-center rounded-lg bg-slate-950 text-cyan-300 ring-1 ring-slate-800">
                            <i class="fas fa-user text-sm"></i>
                        </span>
                        <span class="hidden flex-col items-start leading-tight sm:flex">
                            <span class="max-w-36 truncate font-semibold text-slate-950">{{ $user->name }}</span>
                            <span class="text-xs font-medium text-slate-500">{{ $roleLabel }}</span>
                        </span>
                        <i class="fas fa-chevron-down text-xs text-slate-400"></i>
                    </button>
                </x-slot>

                <x-slot name="content">
                    <div class="border-b border-slate-100 px-4 py-3">
                        <p class="text-sm font-semibold text-slate-900">{{ $user->name }}</p>
                        <p class="mt-1 text-xs font-medium text-slate-500">Logged in as {{ $roleLabel }}</p>
                    </div>
                    @unless ($isAdmin)
                        <x-dropdown-link href="{{ route('profile.edit') }}" class="text-slate-700">My profile</x-dropdown-link>
                    @endunless
                    @if ($isAdmin || $user->role === 'shop_admin')
                        <x-dropdown-link href="{{ route($isAdmin ? 'admin.settings.index' : 'app.settings.index') }}" class="text-slate-700">Settings</x-dropdown-link>
                    @endif
                    <form method="POST" action="{{ route('logout') }}" @unless ($isAdmin) data-offline-logout @endunless>
                        @csrf
                        <button type="submit" class="min-h-11 w-full px-4 py-2 text-left text-sm text-slate-700 transition hover:bg-slate-50">Logout</button>
                    </form>
                </x-slot>
            </x-dropdown>
        </div>
    </div>
</header>
