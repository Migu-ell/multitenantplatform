<x-layouts.app title="Settings">
    <div class="page-shell max-w-4xl">
        <header>
            <h1 class="page-heading">Settings</h1>
            <p class="page-subheading">Review what can currently be managed in this shop workspace.</p>
        </header>

        <section class="surface-panel" aria-labelledby="settings-unavailable-title">
            <div class="p-5 sm:p-6 lg:p-8">
                <x-badge status="inactive">Unavailable</x-badge>
                <h2 id="settings-unavailable-title" class="mt-4 text-app-headline text-ink">
                    Shop preferences cannot be changed here yet
                </h2>
                <p class="mt-3 max-w-copy text-app-body text-ink-muted">
                    Editable shop preferences have not been implemented. Nothing on this page changes shop details, staff access, alerts, or repair behavior.
                </p>
                <p class="mt-3 max-w-copy text-app-body-sm text-ink-muted">
                    Existing configuration remains unchanged. Supported staff account changes are available from Staff.
                </p>
            </div>

            <div class="flex flex-col gap-3 border-t border-divider bg-surface-subtle px-5 py-4 sm:flex-row sm:items-center">
                <x-button href="{{ route('app.staff.index') }}" variant="primary" class="w-full sm:w-auto">
                    Manage staff
                </x-button>
                <x-button href="{{ route('app.dashboard') }}" variant="secondary" class="w-full sm:w-auto">
                    Back to dashboard
                </x-button>
            </div>
        </section>
    </div>
</x-layouts.app>
