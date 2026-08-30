@props([
    'central' => false,
    'showFooterProfile' => false,
    'drawerOnly' => false,
])

@php
    $isCentral = (bool) $central;
    $guard = $isCentral ? 'central' : 'web';
    $user = auth($guard)->user();
    $role = $user?->role;
    $roleLabels = [
        'super_admin' => 'Superadmin',
        'shop_admin' => 'Shop admin',
        'cashier' => 'Cashier',
        'technician' => 'Technician',
    ];
    $roleLabel = $roleLabels[$role] ?? 'User';
    $tenantName = ! $isCentral && function_exists('tenancy') && tenancy()->initialized
        ? (string) tenant('shop_name')
        : null;
    $workspaceName = $isCentral ? 'Platform administration' : ($tenantName ?: 'Shop workspace');
    $logoutRoute = $isCentral ? route('admin.logout') : route('logout');
@endphp

<aside
    id="primary-navigation"
    x-cloak
    x-trap.noscroll="sidebarOpen && navigationIsModal()"
    x-ref="sidebar"
    :class="sidebarOpen || (!drawerMode && desktop) ? 'translate-x-0' : '-translate-x-full'"
    :inert="navigationIsModal() && !sidebarOpen"
    :aria-hidden="(navigationIsModal() && !sidebarOpen).toString()"
    :role="navigationIsModal() && sidebarOpen ? 'dialog' : null"
    :aria-modal="navigationIsModal() && sidebarOpen ? 'true' : null"
    aria-labelledby="primary-navigation-title"
    @class([
        'app-sidebar-surface fixed inset-y-0 left-0 z-modal w-[264px] transform overflow-y-auto text-white shadow-overlay transition-transform duration-state',
        'lg:translate-x-0 lg:shadow-none' => ! $drawerOnly,
    ])
>
    <div class="flex min-h-full flex-col">
        <div class="flex min-h-20 items-center gap-3 border-b border-white/10 px-4">
            <span class="flex h-10 w-10 shrink-0 items-center justify-center rounded-control bg-primary text-white">
                <x-lucide name="store" class="h-5 w-5" />
            </span>

            <div class="min-w-0 flex-1">
                <p class="text-app-title text-white">MAGJP</p>
                <p id="primary-navigation-title" class="truncate text-app-body-sm text-sidebar-muted">
                    {{ $workspaceName }}
                </p>
            </div>

            <button
                type="button"
                x-ref="sidebarClose"
                @click="closeNavigation()"
                @class([
                    'inline-flex min-h-control min-w-control items-center justify-center rounded-control text-sidebar-muted transition duration-state hover:bg-sidebar-active hover:text-white focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-focus',
                    'lg:hidden' => ! $drawerOnly,
                ])
                aria-label="Close navigation"
            >
                <x-lucide name="x" class="h-6 w-6" />
            </button>
        </div>

        <nav aria-label="{{ $isCentral ? 'Platform navigation' : 'Shop navigation' }}" class="flex-1 px-3 py-5">
            <p class="mb-2 px-3 text-app-label text-sidebar-muted">
                {{ $isCentral ? 'Platform' : 'Workspace' }}
            </p>

            <div class="space-y-1">
                @if ($isCentral)
                    <x-sidebar-link
                        :href="route('admin.dashboard')"
                        :active="request()->routeIs('admin.dashboard')"
                        icon="layout-dashboard"
                    >
                        Dashboard
                    </x-sidebar-link>

                    <x-sidebar-link
                        :href="route('admin.tenants.index')"
                        :active="request()->routeIs('admin.tenants.*')"
                        icon="building-2"
                    >
                        Tenant management
                    </x-sidebar-link>

                    <x-sidebar-link
                        :href="route('admin.reports.index')"
                        :active="request()->routeIs('admin.reports.*')"
                        icon="bar-chart-3"
                    >
                        Reports
                    </x-sidebar-link>
                @else
                    <x-sidebar-link
                        :href="route('app.dashboard')"
                        :active="request()->routeIs('app.dashboard')"
                        icon="layout-dashboard"
                    >
                        Dashboard
                    </x-sidebar-link>

                    @if ($role === 'shop_admin')
                        <x-sidebar-link
                            :href="route('app.products.index')"
                            :active="request()->routeIs('app.products.*')"
                            icon="package"
                        >
                            Inventory
                        </x-sidebar-link>

                        <x-sidebar-link
                            :href="route('app.customers.index')"
                            :active="request()->routeIs('app.customers.*')"
                            icon="users"
                        >
                            Customers
                        </x-sidebar-link>
                    @endif

                    @if (in_array($role, ['shop_admin', 'cashier'], true))
                        <x-sidebar-link
                            :href="route('app.sales.index')"
                            :active="request()->routeIs('app.sales.*')"
                            icon="receipt"
                        >
                            {{ $role === 'cashier' ? 'My sales' : 'Sales' }}
                        </x-sidebar-link>
                    @endif

                    @if ($role === 'shop_admin')
                        <x-sidebar-link
                            :href="route('app.staff.index')"
                            :active="request()->routeIs('app.staff.*')"
                            icon="users-round"
                        >
                            Staff
                        </x-sidebar-link>

                        <x-sidebar-link
                            :href="route('app.analytics.index')"
                            :active="request()->routeIs('app.analytics.*')"
                            icon="trending-up"
                        >
                            Forecast
                        </x-sidebar-link>
                    @endif

                    @if (in_array($role, ['shop_admin', 'technician'], true))
                        <x-sidebar-link
                            :href="route('app.repair-jobs.index')"
                            :active="request()->routeIs('app.repair-jobs.*')"
                            icon="wrench"
                        >
                            {{ $role === 'technician' ? 'My repair jobs' : 'Repairs' }}
                        </x-sidebar-link>
                    @endif
                @endif
            </div>
        </nav>

        <div class="border-t border-white/10 p-3">
            @if ($showFooterProfile && $user)
                <div class="mb-2 flex items-center gap-3 rounded-control bg-sidebar-active px-3 py-3">
                    <span class="flex h-9 w-9 shrink-0 items-center justify-center rounded-pill bg-primary text-white">
                        <x-lucide name="user-round" class="h-5 w-5" />
                    </span>
                    <div class="min-w-0">
                        <p class="truncate text-app-label text-white">{{ $user->name }}</p>
                        <p class="truncate text-app-body-sm text-sidebar-muted">{{ $roleLabel }}</p>
                    </div>
                </div>
            @endif

            @if ($user)
                <form method="POST" action="{{ $logoutRoute }}" @unless($isCentral) data-offline-logout @endunless>
                    @csrf
                    <button
                        type="submit"
                        class="flex min-h-control w-full items-center gap-3 rounded-control px-3 text-app-label text-sidebar-muted transition duration-state hover:bg-sidebar-active hover:text-white focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-focus"
                    >
                        <x-lucide name="log-out" class="h-5 w-5" />
                        Log out
                    </button>
                </form>
            @endif
        </div>
    </div>
</aside>

<button
    type="button"
    x-cloak
    x-show="sidebarOpen && navigationIsModal()"
    x-transition.opacity.duration.175ms
    @click="closeNavigation()"
    @class([
        'fixed inset-0 z-backdrop bg-slate-950/60',
        'lg:hidden' => ! $drawerOnly,
    ])
    aria-label="Close navigation"
></button>
