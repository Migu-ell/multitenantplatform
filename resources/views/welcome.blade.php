@php
    $adminLoginUrl = route('admin.login');
    $workspaceAccessUrl = route('register');

    $operations = [
        [
            'icon' => 'receipt',
            'title' => 'Sales',
            'description' => 'Record checkout transactions and keep daily sales activity visible to permitted staff.',
        ],
        [
            'icon' => 'package',
            'title' => 'Inventory',
            'description' => 'Maintain product records, stock quantities, and clear low-stock visibility.',
        ],
        [
            'icon' => 'wrench',
            'title' => 'Repairs',
            'description' => 'Assign repair work and track each job through its recorded service status.',
        ],
        [
            'icon' => 'bar-chart-3',
            'title' => 'Analytics',
            'description' => 'Review sales trends and operational summaries that support purchasing decisions.',
        ],
    ];

    $roles = [
        [
            'name' => 'Platform administrator',
            'scope' => 'Central platform',
            'description' => 'Provisions tenant workspaces and oversees platform-level operations.',
        ],
        [
            'name' => 'Shop admin',
            'scope' => 'Tenant workspace',
            'description' => 'Manages products, customers, staff, sales, repairs, and shop analytics.',
        ],
        [
            'name' => 'Cashier',
            'scope' => 'Tenant workspace',
            'description' => 'Completes sales and reviews permitted sales activity.',
        ],
        [
            'name' => 'Technician',
            'scope' => 'Tenant workspace',
            'description' => 'Works on assigned repair jobs and records service progress.',
        ],
    ];
@endphp

<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>MAGJP | Retail Service Operations</title>
    <meta name="description" content="MAGJP brings sales, inventory, repair work, and shop analytics into a tenant-isolated operations platform.">
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body class="bg-canvas text-ink antialiased">
    <a href="#main-content" class="skip-link min-h-control">Skip to main content</a>

    <div class="min-h-[100dvh]">
        <header
            class="relative border-b border-divider bg-surface"
            x-data="{ open: false }"
            @keydown.escape.window="if (open) { open = false; $nextTick(() => $refs.menuButton.focus()) }"
        >
            <div class="mx-auto flex min-h-16 max-w-7xl items-center justify-between gap-4 px-4 sm:px-6 lg:px-8">
                <a href="{{ route('landing') }}" class="flex min-h-control items-center gap-3 rounded-control">
                    <span class="flex h-10 w-10 items-center justify-center rounded-control bg-sidebar text-primary-soft" aria-hidden="true">
                        <x-lucide name="store" class="h-5 w-5" />
                    </span>
                    <span>
                        <span class="block text-base font-bold leading-tight tracking-tight text-ink">MAGJP</span>
                        <span class="block text-xs leading-tight text-ink-muted">Retail service operations</span>
                    </span>
                </a>

                <nav class="hidden items-center gap-1 lg:flex" aria-label="Primary navigation">
                    <a href="#operations" class="btn-ghost">Operations</a>
                    <a href="#roles" class="btn-ghost">Roles</a>
                    <a href="#access" class="btn-ghost">Workspace access</a>
                </nav>

                <div class="hidden lg:block">
                    <a href="{{ $adminLoginUrl }}" class="btn-primary">
                        Platform admin sign in
                        <x-lucide name="arrow-right" class="h-4 w-4" />
                    </a>
                </div>

                <button
                    type="button"
                    x-ref="menuButton"
                    class="btn-icon lg:hidden"
                    @click="open = ! open"
                    :aria-expanded="open.toString()"
                    :aria-label="open ? 'Close navigation menu' : 'Open navigation menu'"
                    aria-controls="mobile-navigation"
                >
                    <x-lucide x-show="! open" name="menu" class="h-6 w-6" />
                    <x-lucide x-show="open" x-cloak name="x" class="h-6 w-6" />
                </button>
            </div>

            <nav
                id="mobile-navigation"
                x-ref="mobileMenu"
                x-show="open"
                x-cloak
                x-transition.opacity.duration.150ms
                @click.outside="open = false"
                class="absolute inset-x-0 top-full z-dropdown border-b border-divider bg-surface px-4 py-3 shadow-floating lg:hidden"
                aria-label="Mobile navigation"
            >
                <div class="mx-auto grid max-w-7xl gap-1">
                    <a href="#operations" @click="open = false" class="btn-ghost justify-start">Operations</a>
                    <a href="#roles" @click="open = false" class="btn-ghost justify-start">Roles</a>
                    <a href="#access" @click="open = false" class="btn-ghost justify-start">Workspace access</a>
                    <a href="{{ $adminLoginUrl }}" class="btn-primary mt-2">Platform admin sign in</a>
                </div>
            </nav>
        </header>

        <main id="main-content" tabindex="-1">
            <section class="border-b border-divider bg-surface">
                <div class="mx-auto grid max-w-7xl gap-10 px-4 py-14 sm:px-6 sm:py-20 lg:grid-cols-[minmax(0,1.08fr)_minmax(20rem,0.72fr)] lg:items-center lg:px-8 lg:py-24">
                    <div class="max-w-3xl">
                        <p class="text-sm font-semibold text-primary">Operations built around real shop roles</p>
                        <h1 class="mt-4 max-w-3xl text-4xl font-bold leading-tight tracking-tight text-ink sm:text-5xl">
                            Keep daily retail and repair work in one clear system.
                        </h1>
                        <p class="mt-6 max-w-2xl text-lg leading-8 text-ink-muted">
                            MAGJP brings the sales counter, inventory records, repair desk, and shop analytics together without mixing one tenant's data with another.
                        </p>
                        <div class="mt-8 flex flex-col gap-3 sm:flex-row">
                            <a href="#operations" class="btn-primary">
                                Explore operations
                                <x-lucide name="arrow-right" class="h-4 w-4" />
                            </a>
                            <a href="#access" class="btn-secondary">Find your sign-in path</a>
                        </div>
                    </div>

                    <aside class="rounded-surface border border-divider bg-surface-subtle p-5 sm:p-6" aria-labelledby="workspace-boundary-heading">
                        <div class="flex items-start gap-4">
                            <span class="flex h-11 w-11 shrink-0 items-center justify-center rounded-control bg-primary-soft text-primary" aria-hidden="true">
                                <x-lucide name="shield-check" class="h-6 w-6" />
                            </span>
                            <div>
                                <h2 id="workspace-boundary-heading" class="text-app-title text-ink">A separate workspace for every shop</h2>
                                <p class="mt-2 text-sm leading-6 text-ink-muted">
                                    Each tenant uses its own domain and database. Staff enter through their assigned shop address, while platform administration stays central.
                                </p>
                            </div>
                        </div>
                        <dl class="mt-6 divide-y divide-divider border-y border-divider">
                            <div class="grid gap-1 py-4 sm:grid-cols-[8rem_1fr]">
                                <dt class="text-app-label text-ink">Shop records</dt>
                                <dd class="text-sm leading-6 text-ink-muted">Kept inside the tenant workspace.</dd>
                            </div>
                            <div class="grid gap-1 py-4 sm:grid-cols-[8rem_1fr]">
                                <dt class="text-app-label text-ink">Staff access</dt>
                                <dd class="text-sm leading-6 text-ink-muted">Limited by assigned role and permissions.</dd>
                            </div>
                            <div class="grid gap-1 py-4 sm:grid-cols-[8rem_1fr]">
                                <dt class="text-app-label text-ink">Platform access</dt>
                                <dd class="text-sm leading-6 text-ink-muted">Reserved for the platform administrator.</dd>
                            </div>
                        </dl>
                    </aside>
                </div>
            </section>

            <section id="operations" class="scroll-mt-6">
                <div class="mx-auto max-w-7xl px-4 py-14 sm:px-6 sm:py-20 lg:px-8">
                    <div class="max-w-2xl">
                        <h2 class="text-3xl font-semibold tracking-tight text-ink">Daily operations, connected</h2>
                        <p class="mt-3 text-base leading-7 text-ink-muted">
                            MAGJP keeps core service-management work close together so each role can focus on its next permitted task.
                        </p>
                    </div>

                    <div class="mt-10 overflow-hidden rounded-surface border border-divider bg-surface">
                        @foreach ($operations as $operation)
                            <article class="grid gap-4 border-b border-divider p-5 last:border-b-0 sm:grid-cols-[3rem_12rem_1fr] sm:items-start sm:p-6">
                                <span class="flex h-11 w-11 items-center justify-center rounded-control bg-primary-soft text-primary" aria-hidden="true">
                                    <x-lucide :name="$operation['icon']" class="h-5 w-5" />
                                </span>
                                <h3 class="text-lg font-semibold text-ink">{{ $operation['title'] }}</h3>
                                <p class="max-w-2xl text-sm leading-6 text-ink-muted">{{ $operation['description'] }}</p>
                            </article>
                        @endforeach
                    </div>
                </div>
            </section>

            <section id="roles" class="scroll-mt-6 border-y border-divider bg-surface">
                <div class="mx-auto max-w-7xl px-4 py-14 sm:px-6 sm:py-20 lg:px-8">
                    <div class="grid gap-8 lg:grid-cols-[minmax(16rem,0.7fr)_minmax(0,1.3fr)]">
                        <div class="max-w-lg">
                            <h2 class="text-3xl font-semibold tracking-tight text-ink">Four roles, clear boundaries</h2>
                            <p class="mt-3 text-base leading-7 text-ink-muted">
                                Access follows the work each person is responsible for. MAGJP does not expose every tool to every account.
                            </p>
                        </div>

                        <div class="border-t border-divider">
                            @foreach ($roles as $role)
                                <article class="grid gap-2 border-b border-divider py-5 sm:grid-cols-[11rem_9rem_1fr] sm:gap-4">
                                    <h3 class="font-semibold text-ink">{{ $role['name'] }}</h3>
                                    <p class="text-sm font-medium text-primary">{{ $role['scope'] }}</p>
                                    <p class="text-sm leading-6 text-ink-muted">{{ $role['description'] }}</p>
                                </article>
                            @endforeach
                        </div>
                    </div>
                </div>
            </section>

            <section id="access" class="scroll-mt-6">
                <div class="mx-auto max-w-7xl px-4 py-14 sm:px-6 sm:py-20 lg:px-8">
                    <div class="rounded-surface border border-primary/30 bg-primary-soft p-6 sm:p-8 lg:grid lg:grid-cols-[1fr_auto] lg:items-center lg:gap-10">
                        <div class="max-w-3xl">
                            <h2 class="text-2xl font-semibold tracking-tight text-ink">Use the right address for your account</h2>
                            <p class="mt-3 text-base leading-7 text-ink-muted">
                                Shop admins, cashiers, and technicians sign in through their shop-specific domain. Ask your shop admin for that web address and your assigned account.
                            </p>
                            <p class="mt-2 text-sm leading-6 text-ink-muted">
                                New tenant workspaces are created by the platform administrator. Self-service registration is not available.
                            </p>
                        </div>
                        <div class="mt-6 flex flex-col gap-3 sm:flex-row lg:mt-0 lg:flex-col">
                            <a href="{{ $adminLoginUrl }}" class="btn-primary">Platform admin sign in</a>
                            <a href="{{ $workspaceAccessUrl }}" class="btn-secondary">How workspace access works</a>
                        </div>
                    </div>
                </div>
            </section>
        </main>

        <footer class="border-t border-divider bg-surface">
            <div class="mx-auto flex max-w-7xl flex-col gap-4 px-4 py-8 sm:px-6 md:flex-row md:items-center md:justify-between lg:px-8">
                <div class="flex items-center gap-3">
                    <span class="flex h-10 w-10 items-center justify-center rounded-control bg-sidebar text-primary-soft" aria-hidden="true">
                        <x-lucide name="store" class="h-5 w-5" />
                    </span>
                    <div>
                        <p class="font-semibold text-ink">MAGJP</p>
                        <p class="text-sm text-ink-muted">Retail service operations</p>
                    </div>
                </div>
                <p class="text-sm text-ink-muted">&copy; {{ date('Y') }} MAGJP. All rights reserved.</p>
            </div>
        </footer>
    </div>
</body>
</html>
