@props([
    'showFooterProfile' => false,
    'showMobileClose' => false,
])

<aside x-cloak x-data="{ isMobileNavigation: window.innerWidth < 1024 }" :inert="isMobileNavigation && !sidebarOpen" :class="sidebarOpen ? 'translate-x-0' : '-translate-x-full lg:translate-x-0'"
    @if ($showMobileClose)
        x-trap.inert.noscroll="sidebarOpen && isMobileNavigation"
        @keydown.escape.window="sidebarOpen = false"
        @resize.window.debounce="isMobileNavigation = window.innerWidth < 1024; if (!isMobileNavigation) sidebarOpen = false"
    @endif
    class="app-sidebar-surface fixed inset-y-0 left-0 z-50 w-72 overflow-y-auto text-slate-100 shadow-2xl transition-transform duration-300 lg:translate-x-0 lg:shadow-none">
    <div class="flex h-full flex-col">
        @if ($showMobileClose)
            <div class="flex items-center justify-between px-5 pt-4 lg:hidden">
                <span class="text-sm font-semibold">Navigation</span>
                <button type="button" @click="sidebarOpen = false" class="inline-flex h-11 w-11 items-center justify-center rounded-lg border border-white/20 text-white focus-visible:outline focus-visible:outline-2 focus-visible:outline-cyan-300" aria-label="Close navigation" title="Close navigation">
                    <i class="fas fa-times" aria-hidden="true"></i>
                </button>
            </div>
        @endif
        <div class="px-5 py-5">
            <div class="app-brand-tile rounded-2xl border border-white/10 p-4 shadow-sm">
                <div class="flex items-center gap-3">
                    <div class="flex h-11 w-11 items-center justify-center rounded-xl bg-gradient-to-br from-cyan-300 to-emerald-300 text-slate-950 shadow-sm">
                        <i class="fas fa-microchip text-base"></i>
                    </div>
                    <div class="min-w-0">
                        <p class="text-[11px] font-semibold uppercase tracking-[0.16em] text-cyan-200">MTP</p>
                        <p class="text-sm font-semibold leading-5 text-white">Multi Tenant Platform</p>
                    </div>
                </div>
            </div>
        </div>

        @php
            $linkBase = 'group relative flex items-center gap-3 rounded-xl px-3 py-2.5 text-sm font-semibold transition duration-200';
            $linkInactive = 'text-slate-300 hover:bg-white/[0.06] hover:text-white';
            $linkActive = 'bg-white text-slate-950 shadow-sm ring-1 ring-white/70';
            $iconBase = 'inline-flex h-9 w-9 shrink-0 items-center justify-center rounded-lg transition duration-200';
            $iconInactive = 'bg-white/[0.06] text-cyan-200 group-hover:bg-white/[0.1] group-hover:text-cyan-100';
            $iconActive = 'bg-slate-950 text-cyan-300 ring-1 ring-slate-800';
            $isAdmin = request()->routeIs('admin.*');
            $user = auth()->user();
            $roleLabels = [
                'super_admin' => 'Super Admin',
                'shop_admin' => 'Shop Admin',
                'cashier' => 'Cashier',
                'technician' => 'Technician',
            ];
            $roleLabel = $roleLabels[$user?->role] ?? 'User';
        @endphp

        <nav class="flex-1 space-y-6 px-3 pb-5" aria-label="Main navigation">
            @if ($isAdmin)
                <div class="space-y-1">
                    <p class="px-3 pb-2 text-[11px] font-semibold uppercase tracking-[0.16em] text-slate-400">Administration</p>

                    <a href="{{ route('admin.dashboard') }}" @if (request()->routeIs('admin.dashboard')) aria-current="page" @endif class="{{ $linkBase }} {{ request()->routeIs('admin.dashboard') ? $linkActive : $linkInactive }}">
                        <span class="{{ $iconBase }} {{ request()->routeIs('admin.dashboard') ? $iconActive : $iconInactive }}"><i class="fas fa-chart-line"></i></span>
                        Dashboard
                    </a>
                    <a href="{{ route('admin.tenants.index') }}" @if (request()->routeIs('admin.tenants.*')) aria-current="page" @endif class="{{ $linkBase }} {{ request()->routeIs('admin.tenants.*') ? $linkActive : $linkInactive }}">
                        <span class="{{ $iconBase }} {{ request()->routeIs('admin.tenants.*') ? $iconActive : $iconInactive }}"><i class="fas fa-store"></i></span>
                        Tenants
                    </a>
                    <a href="{{ route('admin.reports.index') }}" @if (request()->routeIs('admin.reports.*')) aria-current="page" @endif class="{{ $linkBase }} {{ request()->routeIs('admin.reports.*') ? $linkActive : $linkInactive }}">
                        <span class="{{ $iconBase }} {{ request()->routeIs('admin.reports.*') ? $iconActive : $iconInactive }}"><i class="fas fa-file-alt"></i></span>
                        Reports
                    </a>
                    <a href="{{ route('admin.settings.index') }}" @if (request()->routeIs('admin.settings.*')) aria-current="page" @endif class="{{ $linkBase }} {{ request()->routeIs('admin.settings.*') ? $linkActive : $linkInactive }}">
                        <span class="{{ $iconBase }} {{ request()->routeIs('admin.settings.*') ? $iconActive : $iconInactive }}"><i class="fas fa-cog"></i></span>
                        Settings
                    </a>
                </div>
            @else
                @php
                    $role = auth()->user()->role;
                @endphp

                <div class="space-y-1">
                    <p class="px-3 pb-2 text-[11px] font-semibold uppercase tracking-[0.16em] text-slate-400">Shop</p>

                    <a href="{{ route('app.dashboard') }}" @if (request()->routeIs('app.dashboard')) aria-current="page" @endif class="{{ $linkBase }} {{ request()->routeIs('app.dashboard') ? $linkActive : $linkInactive }}">
                        <span class="{{ $iconBase }} {{ request()->routeIs('app.dashboard') ? $iconActive : $iconInactive }}"><i class="fas fa-tachometer-alt"></i></span>
                        Dashboard
                    </a>

                    @if ($role === 'shop_admin')
                        <a href="{{ route('app.products.index') }}" @if (request()->routeIs('app.products.*')) aria-current="page" @endif class="{{ $linkBase }} {{ request()->routeIs('app.products.*') ? $linkActive : $linkInactive }}">
                            <span class="{{ $iconBase }} {{ request()->routeIs('app.products.*') ? $iconActive : $iconInactive }}"><i class="fas fa-boxes"></i></span>
                            Inventory
                        </a>
                        <a href="{{ route('app.rma.index') }}" @if (request()->routeIs('app.rma.*')) aria-current="page" @endif class="{{ $linkBase }} {{ request()->routeIs('app.rma.*') ? $linkActive : $linkInactive }}">
                            <span class="{{ $iconBase }} {{ request()->routeIs('app.rma.*') ? $iconActive : $iconInactive }}"><i class="fas fa-undo-alt"></i></span>
                            Warranty &amp; RMA
                        </a>
                    @endif

                    @if (in_array($role, ['shop_admin', 'cashier'], true))
                        <a href="{{ route('app.quotations.index') }}" @if (request()->routeIs('app.quotations.*')) aria-current="page" @endif class="{{ $linkBase }} {{ request()->routeIs('app.quotations.*') ? $linkActive : $linkInactive }}">
                            <span class="{{ $iconBase }} {{ request()->routeIs('app.quotations.*') ? $iconActive : $iconInactive }}"><i class="fas fa-file-invoice"></i></span>
                            Quotations
                        </a>
                        <a href="{{ route('app.sales.index') }}" @if (request()->routeIs('app.sales.*')) aria-current="page" @endif class="{{ $linkBase }} {{ request()->routeIs('app.sales.*') ? $linkActive : $linkInactive }}">
                            <span class="{{ $iconBase }} {{ request()->routeIs('app.sales.*') ? $iconActive : $iconInactive }}"><i class="fas fa-chart-bar"></i></span>
                            {{ $role === 'cashier' ? 'My Sales' : 'Sales' }}
                        </a>
                    @endif

                    @if ($role === 'shop_admin')
                        <a href="{{ route('app.staff.index') }}" @if (request()->routeIs('app.staff.*')) aria-current="page" @endif class="{{ $linkBase }} {{ request()->routeIs('app.staff.*') ? $linkActive : $linkInactive }}">
                            <span class="{{ $iconBase }} {{ request()->routeIs('app.staff.*') ? $iconActive : $iconInactive }}"><i class="fas fa-users-cog"></i></span>
                            Staff
                        </a>
                        <a href="{{ route('app.analytics.index') }}" @if (request()->routeIs('app.analytics.*')) aria-current="page" @endif class="{{ $linkBase }} {{ request()->routeIs('app.analytics.*') ? $linkActive : $linkInactive }}">
                            <span class="{{ $iconBase }} {{ request()->routeIs('app.analytics.*') ? $iconActive : $iconInactive }}"><i class="fas fa-lightbulb"></i></span>
                            Forecast
                        </a>
                    @endif

                    @if (in_array($role, ['shop_admin', 'technician'], true))
                        <a href="{{ route('app.repair-jobs.index') }}" @if (request()->routeIs('app.repair-jobs.*')) aria-current="page" @endif class="{{ $linkBase }} {{ request()->routeIs('app.repair-jobs.*') ? $linkActive : $linkInactive }}">
                            <span class="{{ $iconBase }} {{ request()->routeIs('app.repair-jobs.*') ? $iconActive : $iconInactive }}"><i class="fas fa-tools"></i></span>
                            {{ $role === 'technician' ? 'My Repair Jobs' : 'Repairs' }}
                        </a>
                    @endif

                    @if ($role === 'shop_admin')
                        <a href="{{ route('app.settings.index') }}" @if (request()->routeIs('app.settings.*')) aria-current="page" @endif class="{{ $linkBase }} {{ request()->routeIs('app.settings.*') ? $linkActive : $linkInactive }}">
                            <span class="{{ $iconBase }} {{ request()->routeIs('app.settings.*') ? $iconActive : $iconInactive }}"><i class="fas fa-sliders-h"></i></span>
                            Settings
                        </a>
                    @endif
                </div>
            @endif
        </nav>

        <div class="border-t border-white/10 p-4">
            @unless ($isAdmin)
                <x-policy-links class="mb-4 px-1 text-xs text-slate-300" link-class="hover:text-white focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-cyan-300" />
            @endunless
            @if ($showFooterProfile && ($isAdmin || $user?->role === 'shop_admin') && $user)
                <div class="mb-3 rounded-xl border border-white/10 bg-white/[0.06] p-3 shadow-sm">
                    <div class="flex items-center gap-3">
                        <div class="flex h-10 w-10 shrink-0 items-center justify-center rounded-xl bg-gradient-to-br from-cyan-300 to-emerald-300 text-slate-950 shadow-sm">
                            <i class="fas {{ $isAdmin ? 'fa-user-shield' : 'fa-user' }} text-sm"></i>
                        </div>
                        <div class="min-w-0 flex-1">
                            <p class="truncate text-sm font-semibold text-white">{{ $user->name }}</p>
                            <p class="mt-0.5 truncate text-xs font-medium text-cyan-200">{{ $roleLabel }}</p>
                        </div>
                        @if ($isAdmin)
                            <button type="button" x-data @click="$dispatch('open-modal', 'admin-notifications')" title="Notifications" aria-label="Notifications" class="inline-flex h-11 w-11 shrink-0 items-center justify-center rounded-lg border border-white/10 bg-white/[0.05] text-cyan-200 transition hover:bg-white/[0.09] hover:text-white focus:outline-none focus:ring-4 focus:ring-cyan-400/10">
                                <x-lucide name="bell" class="h-4 w-4" aria-hidden="true" />
                            </button>
                        @endif
                    </div>
                </div>
            @endif

            <form method="POST" action="{{ route('logout') }}" @unless ($isAdmin) data-offline-logout @endunless>
                @csrf
                <button type="submit" class="flex min-h-11 w-full items-center justify-center gap-2 rounded-xl border border-white/10 bg-white/[0.04] px-4 py-2.5 text-sm font-semibold text-slate-200 transition hover:bg-white/[0.08] hover:text-white focus:outline-none focus:ring-4 focus:ring-cyan-400/10">
                    <i class="fas fa-sign-out-alt text-cyan-300"></i>
                    Logout
                </button>
            </form>
        </div>
    </div>
</aside>

<div @click="sidebarOpen = false" x-cloak :class="sidebarOpen ? 'visible opacity-100' : 'invisible opacity-0'" class="fixed inset-0 z-40 bg-slate-950/50 transition duration-300 lg:hidden"></div>

@if ($isAdmin && $showFooterProfile)
    <x-modal name="admin-notifications" maxWidth="md" labelledby="admin-notifications-title" focusable>
        <div class="p-6">
            <div class="flex items-center justify-between gap-4">
                <h2 id="admin-notifications-title" class="text-lg font-semibold text-slate-950">Notifications</h2>
                <button type="button" x-data @click="$dispatch('close-modal', 'admin-notifications')" class="btn-icon" aria-label="Close notifications"><x-lucide name="x" class="h-5 w-5" aria-hidden="true" /></button>
            </div>
            <p class="mt-4 text-sm text-slate-600">No notifications are available.</p>
            <x-button :href="route('admin.reports.index')" variant="secondary" class="mt-6">View tenant activities</x-button>
        </div>
    </x-modal>
@endif
