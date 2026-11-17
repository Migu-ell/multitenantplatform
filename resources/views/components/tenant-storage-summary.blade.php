@props(['tier' => null, 'usage', 'extraGigabytes' => 0])

@php
    $tier ??= \App\Enums\SubscriptionTier::Starter;
    $storage = new \App\ValueObjects\TenantStorageAllowance($tier, $extraGigabytes);
    $allowance = $storage->bytes();
    $available = $usage['available'] && $usage['bytes'] !== null;
    $used = $available ? (int) $usage['bytes'] : null;
    $percentage = $available && $allowance ? $used / $allowance * 100 : null;
    $usedLabel = $available ? number_format($used / 1_000_000, 2).' MB' : 'Unavailable';
@endphp

<section {{ $attributes->class(['rounded-xl border border-slate-200 bg-white p-5 sm:p-7']) }} aria-labelledby="tenant-storage-heading">
    <div class="flex flex-wrap items-start justify-between gap-3">
        <div>
            <h2 id="tenant-storage-heading" class="text-lg font-semibold text-slate-950">Plan &amp; storage</h2>
        </div>
        <span class="inline-flex rounded-full bg-slate-100 px-3 py-1 text-sm font-semibold text-slate-800">{{ $tier->label() }}</span>
    </div>
    @if ($tier)
        <p class="mt-3 text-sm text-slate-700"><strong>Included features:</strong> {{ $tier->featuresDescription() }}.</p>
    @endif
    <details class="mt-2">
        <summary class="w-fit cursor-pointer py-2 text-sm font-semibold text-teal-800 underline underline-offset-4 focus-visible:outline focus-visible:outline-2 focus-visible:outline-teal-700">Compare plan features</summary>
        <dl class="mt-1 space-y-2 text-sm">
            @foreach (\App\Enums\SubscriptionTier::cases() as $plan)
                <div class="grid grid-cols-[4rem_1fr] gap-2"><dt class="font-semibold text-slate-900">{{ $plan->label() }}</dt><dd class="text-slate-700">{{ $plan->featuresDescription() }}.</dd></div>
            @endforeach
        </dl>
    </details>
    <dl class="mt-5 grid grid-cols-2 gap-4 lg:grid-cols-4">
        <div>
            <dt class="text-sm text-slate-600">Total storage</dt>
            <dd class="mt-1 text-xl font-semibold tabular-nums text-slate-950">{{ $storage->label() }}</dd>
        </div>
        <div>
            <dt class="text-sm text-slate-600">Estimated storage use</dt>
            <dd class="mt-1 text-xl font-semibold tabular-nums text-slate-950">{{ $usedLabel }}</dd>
        </div>
        <div>
            <dt class="text-sm text-slate-600">Plan storage</dt>
            <dd class="mt-1 font-medium tabular-nums text-slate-950">{{ $tier?->databaseAllowanceLabel() ?? 'Not assigned' }}</dd>
        </div>
        <div>
            <dt class="text-sm text-slate-600">Extra storage</dt>
            <dd class="mt-1 font-medium tabular-nums text-slate-950">{{ $extraGigabytes }} GB</dd>
        </div>
    </dl>
    @if ($percentage !== null)
        <div class="mt-4 h-3 overflow-hidden rounded-full bg-slate-200" role="meter" aria-label="Storage used"
             aria-valuemin="0" aria-valuemax="100" aria-valuenow="{{ round(min(100, $percentage), 2) }}"
             aria-valuetext="{{ $usedLabel }} of {{ $storage->label() }}, {{ number_format($percentage, 1) }} percent used">
            <div @class(['h-full rounded-full', 'bg-teal-600' => $percentage < 80, 'bg-amber-600' => $percentage >= 80])
                 style="width: {{ min(100, max(0, $percentage)) }}%"></div>
        </div>
        <p class="mt-2 text-sm tabular-nums text-slate-600">{{ number_format($percentage, 1) }}% of total storage used</p>
        @if ($percentage >= 80)
            <p role="status" class="mt-3 rounded-lg border border-amber-200 bg-amber-50 p-3 text-sm text-amber-900">
                {{ $percentage >= 100 ? 'Storage has reached its total allowance.' : 'Storage is approaching its total allowance.' }}
                Contact the platform administrator to review storage. Sales and offline sync remain available.
            </p>
        @endif
    @elseif (! $available)
        <p class="mt-4 text-sm text-slate-600">Storage usage could not be measured. Reload this page to try again, or contact the platform administrator.</p>
    @endif
    @if ($available && $usage['measured_at'])
        <p class="mt-3 text-sm text-slate-600">Last checked <time datetime="{{ $usage['measured_at']->toIso8601String() }}">{{ $usage['measured_at']->timezone('Asia/Manila')->format('M j, Y H:i') }} (Manila)</time>.</p>
    @endif
    {{ $slot }}
</section>
