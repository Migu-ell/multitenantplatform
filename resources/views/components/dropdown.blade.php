@props([
    'align' => 'right',
    'width' => '48',
    'contentClasses' => 'py-1 bg-surface',
    'id' => null,
])

@php
$alignmentClasses = match ($align) {
    'left' => 'ltr:origin-top-left rtl:origin-top-right start-0',
    'top' => 'origin-top',
    default => 'ltr:origin-top-right rtl:origin-top-left end-0',
};

$widthClass = match ($width) {
    '48' => 'w-48',
    default => $width,
};

$dropdownId = $id ?: 'dropdown-'.\Illuminate\Support\Str::uuid();
@endphp

<div
    {{ $attributes->class(['relative inline-flex']) }}
    x-data="{
        open: false,
        triggerElement() {
            return this.$refs.trigger.querySelector('button, a[href], [role=button]')
                || this.$refs.trigger.firstElementChild;
        },
        menuItems() {
            return [...this.$refs.menu.querySelectorAll('[role=menuitem], a[href], button:not(:disabled)')]
                .filter((item) => item.offsetParent !== null);
        },
        syncTrigger(expanded) {
            const trigger = this.triggerElement();
            if (! trigger) return;
            if (trigger.tagName === 'BUTTON' && ! trigger.hasAttribute('type')) {
                trigger.setAttribute('type', 'button');
            }
            trigger.setAttribute('aria-haspopup', 'true');
            trigger.setAttribute('aria-controls', @js($dropdownId));
            trigger.setAttribute('aria-expanded', expanded ? 'true' : 'false');
        },
        openMenu(focusFirst = false) {
            const trigger = this.triggerElement();
            if (trigger?.disabled || trigger?.getAttribute('aria-disabled') === 'true') return;
            this.open = true;
            if (focusFirst) {
                this.$nextTick(() => this.menuItems()[0]?.focus());
            }
        },
        closeMenu(restoreFocus = false) {
            if (! this.open) return;
            this.open = false;
            if (restoreFocus) {
                this.$nextTick(() => this.triggerElement()?.focus({ preventScroll: true }));
            }
        },
        toggleMenu() {
            this.open ? this.closeMenu(true) : this.openMenu(false);
        },
        onTriggerKeydown(event) {
            if (event.key === 'ArrowDown') {
                event.preventDefault();
                this.openMenu(true);
            } else if (event.key === 'ArrowUp') {
                event.preventDefault();
                this.openMenu(false);
                this.$nextTick(() => this.menuItems().at(-1)?.focus());
            }
        },
        onMenuKeydown(event) {
            const items = this.menuItems();
            const current = items.indexOf(document.activeElement);

            if (event.key === 'Escape') {
                event.preventDefault();
                event.stopPropagation();
                this.closeMenu(true);
            } else if (event.key === 'ArrowDown') {
                event.preventDefault();
                items[(current + 1) % items.length]?.focus();
            } else if (event.key === 'ArrowUp') {
                event.preventDefault();
                items[(current - 1 + items.length) % items.length]?.focus();
            } else if (event.key === 'Home') {
                event.preventDefault();
                items[0]?.focus();
            } else if (event.key === 'End') {
                event.preventDefault();
                items.at(-1)?.focus();
            }
        },
    }"
    x-init="syncTrigger(open)"
    x-effect="syncTrigger(open)"
    x-on:click.outside="closeMenu(false)"
    x-on:close.stop="closeMenu(true)"
>
    <div
        x-ref="trigger"
        class="inline-flex [&>a]:min-h-control [&>a]:min-w-control [&>button]:min-h-control [&>button]:min-w-control"
        x-on:click="toggleMenu()"
        x-on:keydown="onTriggerKeydown($event)"
    >
        {{ $trigger }}
    </div>

    <div
        id="{{ $dropdownId }}"
        x-ref="menu"
        x-show="open"
        x-cloak
        class="absolute z-dropdown mt-2 {{ $widthClass }} {{ $alignmentClasses }} rounded-control bg-surface shadow-floating"
        style="display: none;"
        x-on:click="closeMenu(false)"
        x-on:keydown="onMenuKeydown($event)"
        x-transition:enter="ease-out duration-state"
        x-transition:enter-start="translate-y-1 opacity-0"
        x-transition:enter-end="translate-y-0 opacity-100"
        x-transition:leave="ease-in duration-state"
        x-transition:leave-start="translate-y-0 opacity-100"
        x-transition:leave-end="translate-y-1 opacity-0"
    >
        <div class="rounded-control ring-1 ring-divider {{ $contentClasses }}">
            {{ $content }}
        </div>
    </div>
</div>
