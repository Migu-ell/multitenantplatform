@php
    $hideHeader = $hideHeader ?? true;
    $sidebarFooterProfile = $sidebarFooterProfile ?? true;
    $fixedViewport = $fixedViewport ?? false;
    $mobileReports = $mobileReports ?? false;
    $presets = config('tenant_appearance.presets');
    $storedTheme = auth('central')->user()?->ui_theme;
    $adminTheme = is_string($storedTheme) && array_key_exists($storedTheme, $presets)
        ? $storedTheme : config('tenant_appearance.default');
@endphp

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <x-authenticated-page />
    <title>{{ $title ?? 'Multi Tenant Platform - Super Admin' }}</title>
    <link rel="icon" href="{{ url('/icons/magjp.svg') }}" type="image/svg+xml">
    @vite(['resources/css/app.css', 'resources/js/app.js'])
    <script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
</head>
<body data-mobile-workspace @if ($fixedViewport) data-mobile-document @endif data-tenant-theme="{{ $adminTheme }}" @if ($mobileReports) data-mobile-reports @endif class="bg-slate-50 font-sans {{ $fixedViewport ? 'overflow-hidden' : 'min-h-screen' }}">
    <x-skip-link />
    <div x-data="{ sidebarOpen: false, toastOpen: @js(session()->has('success')), toastMessage: @js(session('success')), toastType: @js(session('success') ? 'success' : null) }" class="min-h-screen">
        <x-sidebar :show-footer-profile="$sidebarFooterProfile" :show-mobile-close="true" />

        <div class="workspace-page-frame admin-page-frame flex h-screen min-h-0 flex-col lg:ml-72">
            @unless ($hideHeader)
                <x-header />
            @else
                <div class="flex shrink-0 items-center border-b border-slate-200 bg-white px-3 py-2 lg:hidden">
                    <button type="button" @click="sidebarOpen = !sidebarOpen" :aria-expanded="sidebarOpen.toString()" aria-label="Toggle navigation" class="inline-flex h-11 w-11 items-center justify-center rounded-xl border border-slate-200 text-slate-700 focus:outline-none focus:ring-2 focus:ring-teal-500">
                        <i class="fas fa-bars" aria-hidden="true"></i>
                    </button>
                    <span class="ml-3 text-sm font-semibold text-slate-900">Platform Admin</span>
                </div>
            @endunless

            <main id="main-content" tabindex="-1" class="workspace-page-content admin-page-content min-h-0 flex-1 {{ $fixedViewport ? 'overflow-hidden' : 'overflow-auto' }}">
                <div class="workspace-page-inner admin-page-inner {{ $fixedViewport ? 'h-full min-h-0' : '' }} p-3 sm:p-4 lg:p-5">
                    {{ $slot }}
                </div>
            </main>
        </div>

        <template x-if="toastOpen">
            <div x-show="toastOpen" x-transition role="status" class="workspace-toast fixed bottom-4 right-4 z-50 w-96 max-w-[calc(100%-2rem)] rounded-lg border border-slate-200 bg-white p-4 shadow-xl">
                <div class="flex items-start gap-3">
                    <div class="mt-1 text-emerald-700">
                        <i class="fas fa-check-circle"></i>
                    </div>
                    <div>
                        <p class="text-sm font-semibold text-slate-900">Success</p>
                        <p class="mt-1 text-sm text-slate-600" x-text="toastMessage"></p>
                    </div>
                    <button type="button" @click="toastOpen = false" aria-label="Dismiss notification" class="ml-auto flex h-11 w-11 shrink-0 items-center justify-center rounded-lg text-slate-600 hover:bg-slate-100 hover:text-slate-900">
                        <i class="fas fa-times"></i>
                    </button>
                </div>
            </div>
        </template>
    </div>
</body>
</html>
