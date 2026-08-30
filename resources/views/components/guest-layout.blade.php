@php
    $title = $title ?? null;
    $isPlatformAdmin = request()->routeIs('admin.*');
    $homeUrl = $isPlatformAdmin ? route('landing') : url('/login');
    $accessLabel = $isPlatformAdmin ? 'Platform administration' : 'Shop workspace';
    $tenantName = ! $isPlatformAdmin && function_exists('tenancy') && tenancy()->initialized
        ? trim((string) tenant('shop_name'))
        : '';
    $workspaceName = $isPlatformAdmin
        ? 'Platform administration'
        : ($tenantName !== '' ? $tenantName : 'Shop workspace');
    $pageTitle = trim(strip_tags((string) $title));
    $documentTitle = collect([$pageTitle, $workspaceName, 'MAGJP'])
        ->filter(fn (string $part): bool => $part !== '')
        ->implode(' | ');
    $accessDescription = $isPlatformAdmin
        ? 'Use this separate central session to provision tenant workspaces and review platform operations.'
        : 'Staff sign in through this shop domain and see only the work permitted for their assigned role.';
    $accessItems = $isPlatformAdmin
        ? [
            ['Tenant workspaces', 'Create and review tenant provisioning state.'],
            ['Platform oversight', 'Inspect supported central activity and recovery paths.'],
            ['Separate session', 'Central access remains isolated from every shop login.'],
        ]
        : [
            ['Shop admin', 'Sales, inventory, customers, staff, repairs, and analytics.'],
            ['Cashier', 'Checkout and permitted sales history.'],
            ['Technician', 'Assigned repair work and permitted status updates.'],
        ];
    $domainNote = $isPlatformAdmin
        ? 'This sign-in opens platform administration. Tenant staff use their assigned shop domain.'
        : 'This sign-in belongs to '.($tenantName !== '' ? $tenantName : 'the current shop domain').'. Contact your shop admin if you need account access.';
@endphp

<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>{{ $documentTitle }}</title>
    <meta name="description" content="Secure access to the MAGJP retail service operations platform.">
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body class="bg-canvas text-ink antialiased">
    <a href="#main-content" class="skip-link min-h-control">Skip to main content</a>

    <main id="main-content" tabindex="-1" class="auth-page-shell focus:outline-none">
        <section class="auth-access-board" aria-label="{{ $accessLabel }} access">
            <aside class="auth-context-panel" aria-label="MAGJP {{ \Illuminate\Support\Str::lower($accessLabel) }} context">
                <div>
                    <a href="{{ $homeUrl }}" class="auth-brand">
                        <span class="auth-brand-mark" aria-hidden="true">
                            <x-lucide name="store" class="h-6 w-6" />
                        </span>
                        <span class="auth-brand-copy">
                            <span class="auth-brand-name">MAGJP</span>
                            <span class="auth-brand-context">{{ $workspaceName }}</span>
                        </span>
                    </a>

                    <div class="auth-context-copy">
                        <span class="auth-context-label">{{ $accessLabel }}</span>
                        <h2 class="auth-context-heading">
                            {{ $isPlatformAdmin ? 'Keep every workspace accountable.' : 'Access follows the work.' }}
                        </h2>
                        <p class="auth-context-description">{{ $accessDescription }}</p>

                        <dl class="auth-context-list">
                            @foreach ($accessItems as [$itemTitle, $itemDescription])
                                <div>
                                    <dt>{{ $itemTitle }}</dt>
                                    <dd>{{ $itemDescription }}</dd>
                                </div>
                            @endforeach
                        </dl>
                    </div>
                </div>

                <p class="auth-context-footer">
                    <x-lucide name="shield-check" class="mt-0.5 h-4 w-4 shrink-0" />
                    <span>{{ $isPlatformAdmin ? 'Central and tenant sessions remain separate.' : 'Shop records remain inside this tenant workspace.' }}</span>
                </p>
            </aside>

            <div class="auth-form-surface">
                <div class="auth-form-content">
                    {{ $slot }}

                    <p class="auth-domain-note">{{ $domainNote }}</p>
                </div>
            </div>
        </section>
    </main>
</body>
</html>
