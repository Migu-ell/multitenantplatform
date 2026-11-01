@props([
    'name',
    'show' => false,
    'maxWidth' => '2xl',
    'label' => null,
    'labelledby' => null,
    'focusable' => false,
    'closeOnBackdrop' => true,
    'showClose' => true,
])

@php
$maxWidthClass = match ($maxWidth) {
    'sm' => 'sm:max-w-sm',
    'md' => 'sm:max-w-md',
    'lg' => 'sm:max-w-lg',
    'xl' => 'sm:max-w-xl',
    default => 'sm:max-w-2xl',
};
$safeName = preg_replace('/[^A-Za-z0-9\-_:.]/', '-', (string) $name);
$dialogId = "modal-{$safeName}";
$resolvedLabelledby = $labelledby ?: $attributes->get('aria-labelledby');
$resolvedLabel = $label
    ?: $attributes->get('aria-label')
    ?: \Illuminate\Support\Str::headline(str_replace(['-', '_'], ' ', (string) $name));
@endphp

<div
    x-data="{
        show: @js((bool) $show),
        opener: null,
        hasProvidedClose: false,
        triggerOpen() {
            if (this.show) return;
            this.opener = document.activeElement instanceof HTMLElement ? document.activeElement : null;
            this.show = true;
            this.$nextTick(() => this.focusInitial());
        },
        triggerClose(restoreFocus = true) {
            if (! this.show) return;
            this.show = false;

            if (restoreFocus) {
                this.$nextTick(() => {
                    if (this.opener?.isConnected && typeof this.opener.focus === 'function') {
                        this.opener.focus({ preventScroll: true });
                    }
                });
            }
        },
        focusInitial() {
            const preferred = @js((bool) $focusable)
                ? '[autofocus], input:not([type=hidden]):not(:disabled), select:not(:disabled), textarea:not(:disabled)'
                : '[autofocus], [data-modal-primary]';
            const target = this.$refs.panel.querySelector(preferred)
                || this.$refs.panel.querySelector('a[href], button:not(:disabled):not([data-modal-close]), input:not([type=hidden]):not(:disabled), select:not(:disabled), textarea:not(:disabled), [tabindex]:not([tabindex=&quot;-1&quot;])')
                || this.$refs.panel.querySelector('[data-modal-close]')
                || this.$refs.panel;
            target.focus({ preventScroll: true });
        },
        prepareProvidedClose() {
            const candidates = [...this.$refs.panel.querySelectorAll('button[aria-label]')]
                .filter((button) => button !== this.$refs.fallbackClose)
                .filter((button) => /^close\b/i.test(button.getAttribute('aria-label') || ''));
            this.hasProvidedClose = candidates.length > 0;
            candidates.forEach((button) => {
                button.style.minWidth = 'var(--magjp-control-size)';
                button.style.minHeight = 'var(--magjp-control-size)';
            });
        },
    }"
    x-init="
        prepareProvidedClose();
        if (show) $nextTick(() => focusInitial());
    "
    x-on:open-modal.window="if ($event.detail === @js($name)) triggerOpen()"
    x-on:close-modal.window="if ($event.detail === @js($name)) triggerClose()"
    x-on:close.stop="triggerClose()"
    x-on:keydown.escape.window="
        if (show) {
            $event.preventDefault();
            $event.stopPropagation();
            triggerClose();
        }
    "
    x-show="show"
    x-cloak
    style="display: {{ $show ? 'block' : 'none' }};"
    {{ $attributes
        ->except(['aria-label', 'aria-labelledby'])
        ->class(['fixed inset-0 z-modal overflow-y-auto']) }}
>
    <div
        x-show="show"
        class="fixed inset-0 z-backdrop bg-sidebar/60 transition-opacity duration-state"
        aria-hidden="true"
        x-on:click="if (@js((bool) $closeOnBackdrop)) triggerClose()"
        x-transition:enter="ease-out"
        x-transition:enter-start="opacity-0"
        x-transition:enter-end="opacity-100"
        x-transition:leave="ease-in"
        x-transition:leave-start="opacity-100"
        x-transition:leave-end="opacity-0"
    ></div>

    <div class="workspace-modal-positioner relative z-modal flex min-h-full items-center justify-center px-4 py-16 sm:px-6">
        <section
            id="{{ $dialogId }}"
            x-ref="panel"
            x-show="show"
            x-trap.inert.noscroll="show"
            role="dialog"
            aria-modal="true"
            @if ($resolvedLabelledby) aria-labelledby="{{ $resolvedLabelledby }}" @else aria-label="{{ $resolvedLabel }}" @endif
            tabindex="-1"
            class="workspace-modal-panel relative w-full {{ $maxWidthClass }} rounded-overlay bg-surface text-ink shadow-overlay transition duration-state"
            x-on:click.stop
            x-transition:enter="ease-out"
            x-transition:enter-start="translate-y-2 opacity-0"
            x-transition:enter-end="translate-y-0 opacity-100"
            x-transition:leave="ease-in"
            x-transition:leave-start="translate-y-0 opacity-100"
            x-transition:leave-end="translate-y-2 opacity-0"
        >
            @if ($showClose)
                <button
                    x-ref="fallbackClose"
                    x-show="! hasProvidedClose"
                    type="button"
                    class="btn-icon absolute right-2 top-2 z-base bg-surface"
                    data-modal-close
                    x-on:click="triggerClose()"
                    aria-label="Close {{ $resolvedLabel }}"
                >
                    <x-lucide name="x" class="h-5 w-5" />
                </button>
            @endif

            {{ $slot }}
        </section>
    </div>
</div>
