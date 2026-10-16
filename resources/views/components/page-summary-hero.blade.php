@props(['page', 'eyebrow', 'title', 'description', 'stats' => [], 'month' => null, 'managed' => false])

@php
    $summaryUrl = route('app.page-summary', array_filter(['page' => $page, 'month' => $month]));
    $summaryOptions = ['summaryEndpoint' => $summaryUrl, 'initialSummary' => $stats];
@endphp

<div data-page-summary="{{ $page }}" class="shrink-0" @unless ($managed) x-data="shopDashboardPoller(@js($summaryOptions))" @endunless>
    <x-records-hero :eyebrow="$eyebrow" :title="$title" :description="$description" :stats="$stats" :live="true">
        <x-slot:actions>
            <span role="status" class="mr-1 text-xs text-slate-300" x-text="statusText">Auto-refresh on · Updated just now</span>
            <button type="button" @click="manualRefresh()" :disabled="isFetching || stopped" class="inline-flex min-h-11 items-center justify-center rounded-lg border border-white/20 px-3 py-2 text-sm font-semibold text-white hover:bg-white/10 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-cyan-300 disabled:opacity-50">Refresh now</button>
            {{ $actions ?? '' }}
        </x-slot:actions>
    </x-records-hero>
    <p class="sr-only" aria-live="polite" aria-atomic="true" x-text="announcement"></p>
</div>
