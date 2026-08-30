<x-layouts.super-admin title="Platform settings">
    <div class="page-shell">
        <header class="border-b border-divider pb-5">
            <h1 class="page-heading">Platform settings</h1>
            <p class="page-subheading">Review whether central platform configuration is available in MAGJP.</p>
        </header>

        <section class="rounded-surface border border-divider bg-surface p-5 sm:p-6" aria-labelledby="settings-unavailable-heading">
            <div class="max-w-copy">
                <x-badge status="inactive">Unavailable</x-badge>
                <h2 id="settings-unavailable-heading" class="mt-4 text-app-headline text-ink">No editable platform settings</h2>
                <p class="mt-2 text-app-body text-ink-muted">
                    MAGJP does not currently expose central configuration controls. No platform setting can be changed from this page.
                </p>
                <p class="mt-2 text-app-body-sm text-ink-muted">
                    Tenant lifecycle actions remain available from Tenant management.
                </p>
            </div>

            <div class="mt-6 flex flex-wrap gap-3 border-t border-divider pt-5">
                <x-button href="{{ route('admin.dashboard') }}" variant="secondary">
                    Return to overview
                </x-button>
                <x-button href="{{ route('admin.tenants.index') }}">
                    Manage tenants
                </x-button>
            </div>
        </section>
    </div>
</x-layouts.super-admin>
