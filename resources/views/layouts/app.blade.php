<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>{{ $title ?? 'Multi Tenant Platform' }}</title>
    @vite(['resources/css/app.css', 'resources/js/app.js'])
    <meta name="theme-color" content="#047857">
    <meta name="magjp-pwa" content="tenant">
    @isset($offlineDeviceOwnerKey)
        <meta name="magjp-offline-owner-key" content="{{ $offlineDeviceOwnerKey }}">
    @endisset
    <meta name="magjp-central-landing-url" content="{{ route('landing') }}">
    <link rel="manifest" href="{{ url('/manifest.webmanifest') }}">
    <link rel="icon" href="{{ url('/icons/magjp.svg') }}" type="image/svg+xml">
    <script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
</head>
@php
    $shopAdminHeaderless = auth()->user()?->role === 'shop_admin' && ! request()->routeIs('admin.*');
    $tenantTheme = null;
    if (tenancy()->initialized && ! request()->routeIs('admin.*')) {
        $storedTheme = tenant('ui_theme');
        $presets = config('tenant_appearance.presets', []);
        $tenantTheme = is_string($storedTheme) && array_key_exists($storedTheme, $presets)
            ? $storedTheme
            : config('tenant_appearance.default', 'classic');
    }
@endphp
<body data-mobile-workspace @if ($fixedViewport ?? false) data-mobile-document @endif @if ($tenantTheme) data-tenant-theme="{{ $tenantTheme }}" @endif class="{{ ($fixedViewport ?? false) ? 'h-[100dvh] overflow-hidden' : 'min-h-screen' }} bg-slate-50 font-sans text-slate-900 antialiased">
    <x-skip-link />
    <div x-data="{ sidebarOpen: false }">
        <x-sidebar :show-footer-profile="($sidebarFooterProfile ?? false) || $shopAdminHeaderless" :show-mobile-close="true" />

        <div class="workspace-page-frame lg:ml-72 flex {{ ($fixedViewport ?? false) ? 'h-[100dvh] min-h-0' : 'min-h-screen' }} flex-col">
            @unless (($hideHeader ?? false) || $shopAdminHeaderless)
                <x-header />
            @endunless

            @if ($shopAdminHeaderless)
                <div class="flex h-12 shrink-0 items-center border-b border-slate-200 bg-white px-4 lg:hidden">
                    <button type="button" @click="sidebarOpen = true" :aria-expanded="sidebarOpen.toString()" aria-label="Open navigation"
                            class="inline-flex h-11 w-11 items-center justify-center rounded-lg text-slate-700 hover:bg-slate-100 focus:outline-none focus:ring-2 focus:ring-teal-600">
                        <i class="fas fa-bars" aria-hidden="true"></i>
                    </button>
                </div>
            @endif

            <main id="main-content" tabindex="-1" class="workspace-page-content min-h-0 flex-1 {{ ($fixedViewport ?? false) ? 'overflow-hidden' : 'overflow-auto' }}">
                <div class="workspace-page-inner {{ ($fixedViewport ?? false) ? 'h-full min-h-0' : '' }} p-4 sm:p-6 lg:p-8">
                    {{ $slot }}
                </div>
            </main>
        </div>
    </div>
</body>
</html>
