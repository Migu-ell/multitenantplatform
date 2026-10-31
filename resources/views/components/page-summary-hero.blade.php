@props(['page', 'eyebrow', 'title', 'description', 'stats' => [], 'month' => null, 'managed' => false])

@php
    $summaryUrl = route('app.page-summary', array_filter(['page' => $page, 'month' => $month]));
    $summaryOptions = ['summaryEndpoint' => $summaryUrl, 'initialSummary' => $stats];
    $mobileTitle = match ($page) {
        'dashboard' => 'Dashboard', 'products' => 'Inventory', 'sales' => 'Sales',
        'repairs' => 'Repairs', 'warranty' => 'Warranty & RMA',
        default => $title,
    };
@endphp

<div data-page-summary="{{ $page }}" class="shrink-0" @unless ($managed) x-data="shopDashboardPoller(@js($summaryOptions))" @endunless>
    <x-records-hero :eyebrow="$eyebrow" :title="$title" :mobile-title="$mobileTitle" :description="$description" :stats="$stats" :live="true" :scope="$page === 'dashboard' && $month ? 'Monthly performance' : null">
        <x-slot:actions>
            {{ $actions ?? '' }}
            <div class="workspace-refresh-status inline-flex min-w-0 max-w-full self-end items-center gap-2">
                <button type="button" @click="manualRefresh()" :disabled="isFetching || stopped" :aria-busy="isFetching.toString()" aria-label="Refresh now" title="Refresh now" :aria-label="isFetching ? 'Updating' : 'Refresh now'" class="workspace-summary-refresh inline-flex h-11 w-11 shrink-0 self-end items-center justify-center rounded-lg border border-white/20 text-white hover:bg-white/10 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-cyan-300 disabled:opacity-50"><x-lucide name="refresh-cw" class="h-4 w-4" aria-hidden="true" /></button>
                <span class="update-health min-w-0 text-xs text-slate-300" :data-state="visualState"><span class="workspace-desktop-copy" x-text="statusText">Updated just now</span><span class="workspace-mobile-copy" x-text="mobileStatusText">Updated just now</span></span>
            </div>
        </x-slot:actions>
    </x-records-hero>
    <p class="sr-only" aria-live="polite" aria-atomic="true" x-text="announcement"></p>
</div>
