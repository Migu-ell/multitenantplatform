@php
    $statusLabel = ucfirst(str_replace('_', ' ', (string) $state));
    $statusClasses = match ($state) {
        'failed' => 'status-danger',
        'pending', 'provisioning' => 'status-info',
        default => 'status-neutral',
    };
@endphp

<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <meta name="robots" content="noindex, nofollow">
        <title>{{ $title }} | Multi Tenant Platform</title>
        @vite(['resources/css/app.css'])
    </head>
    <body class="app-document bg-canvas text-ink antialiased">
        <main class="flex min-h-dvh items-center justify-center px-4 py-10 sm:px-6" aria-labelledby="workspace-status-title">
            <section class="w-full max-w-xl overflow-hidden rounded-surface border border-divider bg-surface">
                <div class="border-b border-divider bg-surface-subtle px-5 py-4 sm:px-6">
                    <p class="text-app-label text-ink">Multi Tenant Platform</p>
                    @if ($shopName)
                        <p class="mt-1 break-words text-app-body-sm text-ink-muted">{{ $shopName }}</p>
                    @endif
                </div>

                <div class="px-5 py-6 sm:px-6 sm:py-8">
                    <span class="status-badge {{ $statusClasses }}">
                        {{ $statusLabel }}
                    </span>

                    <h1 id="workspace-status-title" class="mt-4 text-app-headline text-ink sm:text-app-display">
                        {{ $title }}
                    </h1>
                    <p class="mt-3 max-w-copy text-app-body text-ink-muted">
                        {{ $message }}
                    </p>

                    <div class="mt-6 rounded-control bg-surface-subtle px-4 py-3">
                        <p class="text-app-body-sm text-ink-muted">
                            Use Check again to see the latest shop status. Contact the platform administrator if you need help.
                        </p>
                    </div>

                    <form method="GET" action="{{ url()->current() }}" class="mt-6">
                        <button type="submit" class="btn-primary">
                            Check again
                        </button>
                    </form>
                </div>
            </section>
        </main>
    </body>
</html>
