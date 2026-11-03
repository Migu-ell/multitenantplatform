<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    @if ($offlineOwnerKey)
        <meta name="magjp-pwa" content="tenant">
        <meta name="magjp-offline-owner-key" content="{{ $offlineOwnerKey }}">
    @endif
    <title>{{ config('app.public_name', 'Multi Tenant Platform') }}</title>
    <link rel="icon" href="{{ url('/icons/magjp.svg') }}" type="image/svg+xml">
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body class="bg-slate-50 text-slate-950 antialiased">
    <x-skip-link />
    <main id="main-content" tabindex="-1" class="grid min-h-screen lg:grid-cols-[0.92fr_1.08fr]">
        <section class="hidden bg-slate-950 p-8 text-white lg:flex lg:flex-col lg:justify-between">
            <a href="{{ url('/') }}" class="flex items-center gap-3 rounded-xl focus:outline-none focus:ring-4 focus:ring-teal-300/20">
                <span class="flex h-10 w-10 items-center justify-center rounded-xl bg-white text-slate-950"><x-lucide name="store" class="h-5 w-5" /></span>
                <span>
                    <span class="block text-sm font-semibold leading-none">MTP</span>
                    <span class="mt-1 block text-xs text-slate-400">Multi Tenant Platform</span>
                </span>
            </a>

            <div class="max-w-md">
                <p class="text-sm font-semibold uppercase text-teal-300">Shop accounts</p>
                <h2 class="mt-4 text-4xl font-semibold">Manage your shop's daily work.</h2>
                <p class="mt-4 text-sm leading-6 text-slate-300">Sign in to record sales, manage stock, or update repair jobs. Your role determines the tools you can use.</p>
            </div>

            <div class="grid gap-3 text-sm text-slate-300">
                <div class="flex items-center gap-3 rounded-xl border border-white/10 bg-white/[0.06] p-3">
                    <x-lucide name="shield-check" class="h-5 w-5 text-teal-300" />
                    Separate records for each shop
                </div>
                <div class="flex items-center gap-3 rounded-xl border border-white/10 bg-white/[0.06] p-3">
                    <x-lucide name="users" class="h-5 w-5 text-teal-300" />
                    Staff access by role
                </div>
            </div>
        </section>

        <section class="flex min-h-screen items-center justify-center px-4 py-10 sm:px-6 lg:px-8">
            <div class="w-full max-w-md">
                <div class="mb-8 flex items-center justify-center lg:hidden">
                    <a href="{{ url('/') }}" class="flex items-center gap-3">
                        <span class="flex h-10 w-10 items-center justify-center rounded-xl bg-slate-950 text-teal-300"><x-lucide name="store" class="h-5 w-5" /></span>
                        <span class="font-semibold text-slate-950">MTP</span>
                    </a>
                </div>

                <div class="rounded-xl border border-slate-200 bg-white p-6 shadow-sm sm:p-8">
                    @if ($showErrorSummary)
                        <x-form-errors />
                    @endif
                    {{ $slot }}
                </div>
                <x-policy-links class="mt-6 justify-center text-sm text-slate-600" link-class="hover:text-teal-800 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-teal-700" />
            </div>
        </section>
    </main>
</body>
</html>
