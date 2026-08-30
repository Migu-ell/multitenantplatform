@props([
    'message' => session('success'),
])

@if (is_string($message) && trim($message) !== '')
    <div
        x-data="{ toastOpen: true }"
        x-cloak
        x-show="toastOpen"
        x-transition.opacity.duration.175ms
        @keydown.escape.window="toastOpen = false"
        role="status"
        aria-live="polite"
        aria-atomic="true"
        class="fixed inset-x-4 bottom-4 z-toast ml-auto max-w-sm rounded-surface bg-surface p-4 text-ink shadow-overlay sm:inset-x-auto sm:bottom-6 sm:right-6 sm:w-full"
    >
        <div class="flex items-start gap-3">
            <span class="mt-0.5 flex h-8 w-8 shrink-0 items-center justify-center rounded-pill bg-success-soft text-success">
                <x-lucide name="circle-check" class="h-5 w-5" />
            </span>

            <div class="min-w-0 flex-1">
                <p class="text-app-label text-ink">Update complete</p>
                <p class="mt-1 text-app-body-sm text-ink-muted">{{ $message }}</p>
            </div>

            <button
                type="button"
                @click="toastOpen = false"
                class="btn-icon -mr-2 -mt-2 shrink-0"
                aria-label="Dismiss notification"
            >
                <x-lucide name="x" class="h-5 w-5" />
            </button>
        </div>
    </div>
@endif
