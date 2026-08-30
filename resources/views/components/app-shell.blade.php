@props([
    'central' => false,
    'hideHeader' => false,
    'showFooterProfile' => false,
    'header' => null,
    'mode' => 'standard',
])

@php
    $focusMode = $mode === 'focus';
@endphp

<div
    x-data="{
        sidebarOpen: false,
        desktop: window.matchMedia('(min-width: 1024px)').matches,
        drawerMode: @js($focusMode),
        navigationQuery: null,
        init() {
            this.navigationQuery = window.matchMedia('(min-width: 1024px)');
            this.desktop = this.navigationQuery.matches;
            this.navigationQuery.addEventListener('change', (event) => {
                this.desktop = event.matches;
                this.sidebarOpen = false;
            });
        },
        navigationIsModal() {
            return this.drawerMode || !this.desktop;
        },
        openNavigation() {
            this.sidebarOpen = true;
            this.$nextTick(() => this.$refs.sidebarClose?.focus());
        },
        closeNavigation(restoreFocus = true) {
            this.sidebarOpen = false;
            if (restoreFocus) {
                this.$nextTick(() => this.$refs.sidebarTrigger?.focus());
            }
        },
    }"
    @keydown.escape.window="if (sidebarOpen && navigationIsModal()) { $event.preventDefault(); closeNavigation(); }"
    class="min-h-dvh"
>
    <x-skip-link />

    <x-sidebar
        :central="$central"
        :show-footer-profile="$showFooterProfile"
        :drawer-only="$focusMode"
    />

    <div
        :inert="sidebarOpen && navigationIsModal()"
        @class([
            'min-h-dvh',
            'lg:pl-[264px]' => ! $focusMode,
        ])
    >
        @if ($hideHeader)
            <div @class(['lg:hidden' => ! $focusMode])>
                <x-header :central="$central" :compact="true" :drawer-only="$focusMode" />
            </div>
        @else
            <x-header :central="$central" :drawer-only="$focusMode" />
        @endif

        <main id="main-content" tabindex="-1" class="min-w-0 focus:outline-none">
            <div @class([
                'mx-auto w-full py-4',
                'content-gutter max-w-content sm:py-6 lg:py-8' => ! $focusMode,
                'px-4' => $focusMode,
            ])>
                @if ($header && trim((string) $header) !== '')
                    <div class="mb-6">
                        {{ $header }}
                    </div>
                @endif

                {{ $slot }}
            </div>
        </main>
    </div>

    <x-toast />
</div>
