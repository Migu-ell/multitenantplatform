@props(['eyebrow', 'title', 'description', 'stats' => []])

<section class="shrink-0 rounded-2xl bg-slate-950 px-4 py-4 text-white shadow-sm ring-1 ring-slate-200/80 sm:px-5 lg:px-6 lg:py-5">
    <div class="grid gap-4 lg:grid-cols-[minmax(0,1fr)_minmax(16rem,20rem)] lg:items-center lg:gap-6">
        <div class="min-w-0">
            <p class="text-xs font-semibold uppercase tracking-[0.18em] text-cyan-200">{{ $eyebrow }}</p>
            <h1 class="mt-2 text-xl font-semibold text-white sm:text-2xl">{{ $title }}</h1>
            <p class="mt-1 max-w-2xl text-sm text-slate-200">{{ $description }}</p>
            <div class="mt-4 flex flex-wrap items-center gap-2">{{ $actions }}</div>
        </div>

        <div class="grid grid-cols-2 gap-2 sm:gap-3">
            @foreach ($stats as $stat)
                <div class="flex min-h-20 min-w-0 flex-col justify-center rounded-xl bg-white/[0.06] px-3 py-3 ring-1 ring-white/10 sm:px-4">
                    <p class="text-xs font-semibold uppercase leading-4 text-cyan-300">{{ $stat['label'] }}</p>
                    <p class="mt-1.5 truncate text-xl font-semibold leading-6 tabular-nums text-white" title="{{ $stat['value'] }}">{{ $stat['value'] }}</p>
                </div>
            @endforeach
        </div>
    </div>
</section>
