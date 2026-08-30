@props([
    'central' => false,
    'compact' => false,
    'drawerOnly' => false,
])

@php
    $isCentral = (bool) $central;
    $guard = $isCentral ? 'central' : 'web';
    $user = auth($guard)->user();
    $roleLabels = [
        'super_admin' => 'Superadmin',
        'shop_admin' => 'Shop admin',
        'cashier' => 'Cashier',
        'technician' => 'Technician',
    ];
    $roleLabel = $roleLabels[$user?->role] ?? 'User';
    $tenantName = ! $isCentral && function_exists('tenancy') && tenancy()->initialized
        ? (string) tenant('shop_name')
        : null;
    $workspaceName = $isCentral ? 'Platform administration' : ($tenantName ?: 'Shop workspace');
    $logoutRoute = $isCentral ? route('admin.logout') : route('logout');
    $profileAvailable = ! $isCentral && \Illuminate\Support\Facades\Route::has('profile.edit');
@endphp

<header class="sticky top-0 z-sticky border-b border-divider bg-surface">
    <div class="flex min-h-16 items-center gap-3 px-4 sm:px-6 lg:px-8">
        <button
            type="button"
            x-ref="sidebarTrigger"
            @click="openNavigation()"
            :aria-expanded="sidebarOpen.toString()"
            aria-controls="primary-navigation"
            aria-label="Open navigation"
            @class([
                'btn-icon shrink-0',
                'lg:hidden' => ! $drawerOnly,
            ])
        >
            <x-lucide name="menu" class="h-6 w-6" />
        </button>

        <div class="min-w-0">
            <p class="truncate text-app-label text-ink">{{ $workspaceName }}</p>
            <p class="truncate text-app-body-sm text-ink-muted">
                {{ $isCentral ? 'MAGJP central workspace' : 'MAGJP · '.$roleLabel }}
            </p>
        </div>

        @if ($user)
            <div class="ml-auto flex items-center gap-1 sm:gap-2">
                @unless ($compact)
                    <div class="mr-2 hidden min-w-0 text-right md:block">
                        <p class="max-w-48 truncate text-app-label text-ink">{{ $user->name }}</p>
                        <p class="text-app-body-sm text-ink-muted">{{ $roleLabel }}</p>
                    </div>
                @endunless

                @if ($profileAvailable)
                    <a href="{{ route('profile.edit') }}" class="btn-ghost px-3">
                        <x-lucide name="user-round" class="h-5 w-5" />
                        <span class="hidden sm:inline">Profile</span>
                        <span class="sr-only sm:hidden">Profile</span>
                    </a>
                @endif

                <form method="POST" action="{{ $logoutRoute }}" @unless($isCentral) data-offline-logout @endunless>
                    @csrf
                    <button type="submit" class="btn-ghost px-3">
                        <x-lucide name="log-out" class="h-5 w-5" />
                        <span class="hidden sm:inline">Log out</span>
                        <span class="sr-only sm:hidden">Log out</span>
                    </button>
                </form>
            </div>
        @endif
    </div>
</header>
