@props(['eyebrow', 'title', 'description', 'stats' => [], 'live' => false, 'scope' => null, 'mobileTitle' => null])

<section class="workspace-hero shrink-0 rounded-2xl bg-slate-950 px-4 py-4 text-white shadow-sm ring-1 ring-slate-200/80 sm:px-5 lg:px-6 lg:py-5" @if ($scope) data-summary-scope="monthly" @endif>
    <div class="workspace-hero-grid grid gap-4 xl:grid-cols-[minmax(0,1fr)_minmax(20rem,30rem)] lg:items-center lg:gap-6">
        <div class="workspace-hero-copy min-w-0">
            <p class="workspace-mobile-redundant text-xs font-semibold uppercase tracking-[0.18em] text-cyan-200">{{ $eyebrow }}</p>
            <h1 class="mt-2 text-xl font-semibold text-white sm:text-2xl">@if ($mobileTitle && $mobileTitle !== $title)<span class="workspace-desktop-copy">{{ $title }}</span><span class="workspace-mobile-copy">{{ $mobileTitle }}</span>@else{{ $title }}@endif</h1>
            <p class="workspace-mobile-redundant mt-1 max-w-2xl text-sm text-slate-200">{{ $description }}</p>
            <div class="workspace-hero-actions mt-4 flex flex-wrap items-center gap-2">{{ $actions ?? '' }}</div>
        </div>

        <div>
        @if ($scope)<p class="workspace-summary-scope mb-3 text-sm font-semibold text-slate-200">{{ $scope }}</p>@endif
        <div class="workspace-hero-stats grid grid-cols-2 gap-2 sm:gap-3">
            @foreach ($stats as $stat)
                @php
                    $displayLabel = match ($stat['label']) {
                        'Sales This Month' => 'Transactions this month',
                        'Sales Today' => 'Transactions today',
                        'Sales Value Today', 'Revenue Today' => 'Revenue today',
                        default => $stat['label'],
                    };
                @endphp
                <div class="workspace-hero-stat flex min-h-20 min-w-0 flex-col justify-center rounded-xl bg-white/[0.06] px-3 py-3 ring-1 ring-white/10 sm:px-4 {{ count($stats) % 2 !== 0 && $loop->last ? 'col-span-2' : '' }}">
                    <p class="text-xs font-semibold uppercase leading-4 text-cyan-300" @if ($live) x-text="summaryLabel(pageSummary[{{ $loop->index }}]?.label ?? @js($stat['label']))" @endif>{{ $displayLabel }}</p>
                    <p class="mt-1.5 truncate text-xl font-semibold leading-6 tabular-nums text-white" title="{{ $stat['value'] }}" @if ($live) x-text="pageSummary[{{ $loop->index }}]?.value ?? @js($stat['value'])" :title="pageSummary[{{ $loop->index }}]?.value ?? @js($stat['value'])" @endif>{{ $stat['value'] }}</p>
                    @if (isset($stat['description']))
                        <p class="workspace-mobile-redundant mt-1.5 text-xs leading-4 text-slate-300" @if ($live) x-text="pageSummary[{{ $loop->index }}]?.description ?? @js($stat['description'])" @endif>{{ $stat['description'] }}</p>
                    @endif
                </div>
            @endforeach
        </div>
        </div>
    </div>
</section>
