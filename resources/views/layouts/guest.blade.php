<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>{{ config('app.name', 'MAGJP') }}</title>
    <meta name="description" content="Secure access to the MAGJP retail service operations platform.">
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body class="bg-canvas text-ink antialiased">
    <a href="#main-content" class="skip-link min-h-control">Skip to main content</a>

    <main id="main-content" tabindex="-1" class="flex min-h-[100dvh] items-center justify-center px-4 py-10 sm:px-6">
        <div class="w-full max-w-md">
            <a href="{{ url('/') }}" class="mx-auto mb-8 flex min-h-control w-fit items-center gap-3 rounded-control">
                <x-application-logo class="h-11 w-11 text-sidebar" />
                <span>
                    <span class="block font-bold leading-tight tracking-tight text-ink">MAGJP</span>
                    <span class="block text-xs leading-tight text-ink-muted">Retail service operations</span>
                </span>
            </a>

            <section class="rounded-surface border border-divider bg-surface p-6 sm:p-8" aria-label="Secure access">
                {{ $slot }}
            </section>
        </div>
    </main>
</body>
</html>
