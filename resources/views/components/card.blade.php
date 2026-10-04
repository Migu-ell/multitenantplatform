@props([
    'title' => null,
    'footer' => false,
])

<div {{ $attributes->merge(['class' => 'workspace-panel overflow-hidden']) }}>
    @if ($title)
        <div class="border-b border-slate-100 bg-white px-5 py-4">
            <h3 class="workspace-panel-title">{{ $title }}</h3>
        </div>
    @endif

    <div class="p-5">
        {{ $slot }}
    </div>

    @if ($footer)
        <div class="flex justify-end gap-3 border-t border-slate-100 bg-slate-50 px-5 py-4">
            {{ $footer }}
        </div>
    @endif
</div>
