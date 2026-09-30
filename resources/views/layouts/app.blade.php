<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>{{ $title ?? 'CESSNET' }}</title>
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
<body class="{{ ($fixedViewport ?? false) ? 'h-screen overflow-hidden' : 'min-h-screen' }} bg-slate-50 font-sans text-slate-900 antialiased">
    <div x-data="{ sidebarOpen: false }">
        <x-sidebar :show-footer-profile="$sidebarFooterProfile ?? false" />

        <div class="lg:ml-72 flex {{ ($fixedViewport ?? false) ? 'h-screen min-h-0' : 'min-h-screen' }} flex-col">
            @unless ($hideHeader ?? false)
                <x-header />
            @endunless

            <main class="min-h-0 flex-1 {{ ($fixedViewport ?? false) ? 'overflow-hidden' : 'overflow-auto' }}">
                <div class="{{ ($fixedViewport ?? false) ? 'h-full min-h-0' : '' }} p-4 sm:p-6 lg:p-8">
                    {{ $slot }}
                </div>
            </main>
        </div>
    </div>
</body>
</html>
