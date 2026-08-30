<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>Workspace access | MAGJP</title>
    <meta name="description" content="Learn how MAGJP tenant workspaces are provisioned and where platform and shop users sign in.">
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body class="bg-canvas text-ink antialiased">
    <a href="#main-content" class="skip-link min-h-control">Skip to main content</a>

    <div class="min-h-[100dvh]">
        <header class="border-b border-divider bg-surface">
            <div class="mx-auto flex max-w-7xl flex-col items-stretch gap-3 px-4 py-3 sm:min-h-16 sm:flex-row sm:items-center sm:justify-between sm:px-6 sm:py-0 lg:px-8">
                <a href="{{ route('landing') }}" class="flex min-h-control w-fit items-center gap-3 rounded-control">
                    <span class="flex h-10 w-10 items-center justify-center rounded-control bg-sidebar text-primary-soft" aria-hidden="true">
                        <x-lucide name="store" class="h-5 w-5" />
                    </span>
                    <span>
                        <span class="block text-base font-bold leading-tight tracking-tight text-ink">MAGJP</span>
                        <span class="block text-xs leading-tight text-ink-muted">Retail service operations</span>
                    </span>
                </a>
                <a href="{{ route('admin.login') }}" class="btn-secondary whitespace-nowrap">Platform admin sign in</a>
            </div>
        </header>

        <main id="main-content" tabindex="-1">
            <div class="mx-auto grid max-w-7xl gap-10 px-4 py-12 sm:px-6 sm:py-16 lg:grid-cols-[minmax(0,0.9fr)_minmax(22rem,1.1fr)] lg:px-8 lg:py-20">
                <section aria-labelledby="access-heading">
                    <p class="text-sm font-semibold text-primary">Workspace access</p>
                    <h1 id="access-heading" class="mt-3 max-w-xl text-3xl font-bold leading-tight tracking-tight text-ink sm:text-4xl">
                        New shop workspaces are created by a platform administrator.
                    </h1>
                    <p class="mt-5 max-w-xl text-base leading-7 text-ink-muted">
                        MAGJP uses a separate domain and database for every tenant. Provisioning is controlled so a workspace can be checked before shop staff receive access.
                    </p>

                    <div class="mt-8 border-y border-divider">
                        <div class="grid gap-3 border-b border-divider py-5 sm:grid-cols-[2.75rem_1fr]">
                            <span class="flex h-10 w-10 items-center justify-center rounded-control bg-primary-soft font-semibold text-primary" aria-hidden="true">1</span>
                            <div>
                                <h2 class="font-semibold text-ink">Request a workspace through your organization</h2>
                                <p class="mt-1 text-sm leading-6 text-ink-muted">Contact the MAGJP platform administrator through your organization's agreed channel.</p>
                            </div>
                        </div>
                        <div class="grid gap-3 border-b border-divider py-5 sm:grid-cols-[2.75rem_1fr]">
                            <span class="flex h-10 w-10 items-center justify-center rounded-control bg-primary-soft font-semibold text-primary" aria-hidden="true">2</span>
                            <div>
                                <h2 class="font-semibold text-ink">Administrator provisions the tenant</h2>
                                <p class="mt-1 text-sm leading-6 text-ink-muted">The platform administrator creates and verifies the isolated shop workspace.</p>
                            </div>
                        </div>
                        <div class="grid gap-3 py-5 sm:grid-cols-[2.75rem_1fr]">
                            <span class="flex h-10 w-10 items-center justify-center rounded-control bg-primary-soft font-semibold text-primary" aria-hidden="true">3</span>
                            <div>
                                <h2 class="font-semibold text-ink">Shop staff use the tenant domain</h2>
                                <p class="mt-1 text-sm leading-6 text-ink-muted">The shop admin receives the shop-specific web address and manages assigned staff access.</p>
                            </div>
                        </div>
                    </div>
                </section>

                <section class="self-start rounded-surface border border-divider bg-surface p-6 sm:p-8" aria-labelledby="signin-heading">
                    <span class="flex h-11 w-11 items-center justify-center rounded-control bg-primary-soft text-primary" aria-hidden="true">
                        <x-lucide name="lock-keyhole" class="h-6 w-6" />
                    </span>
                    <h2 id="signin-heading" class="mt-5 text-2xl font-semibold tracking-tight text-ink">Where should I sign in?</h2>

                    <div class="mt-6 divide-y divide-divider border-y border-divider">
                        <div class="py-5">
                            <h3 class="font-semibold text-ink">Shop admin, cashier, or technician</h3>
                            <p class="mt-2 text-sm leading-6 text-ink-muted">
                                Open the shop-specific web address supplied by your shop admin. The central MAGJP site cannot choose a tenant for you.
                            </p>
                        </div>
                        <div class="py-5">
                            <h3 class="font-semibold text-ink">Platform administrator</h3>
                            <p class="mt-2 text-sm leading-6 text-ink-muted">
                                Use the central administration sign-in for tenant provisioning and platform oversight.
                            </p>
                            <a href="{{ route('admin.login') }}" class="btn-primary mt-4">
                                Platform admin sign in
                                <x-lucide name="arrow-right" class="h-4 w-4" />
                            </a>
                        </div>
                    </div>

                    @if (session('status'))
                        <div class="alert alert-warning mt-6" role="status">
                            {{ session('status') }}
                        </div>
                    @endif

                    @if ($errors->any())
                        <div class="alert alert-danger mt-6" role="alert">
                            <p class="font-semibold">The request could not be completed.</p>
                            <ul class="mt-2 list-disc space-y-1 pl-5">
                                @foreach ($errors->all() as $error)
                                    <li>{{ $error }}</li>
                                @endforeach
                            </ul>
                        </div>
                    @endif

                    <div class="alert alert-info mt-6">
                        <p class="font-semibold">Self-service registration is unavailable.</p>
                        <p class="mt-1 leading-6">This page does not collect shop details, account credentials, or passwords.</p>
                    </div>

                    <a href="{{ route('landing') }}" class="btn-ghost mt-4">
                        <x-lucide name="arrow-right" class="h-4 w-4 rotate-180" />
                        Back to MAGJP
                    </a>
                </section>
            </div>
        </main>
    </div>
</body>
</html>
