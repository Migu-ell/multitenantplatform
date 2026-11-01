@props(['options', 'selected'])

<form method="GET" action="{{ route('app.dashboard') }}" class="workspace-period-control">
    <label for="summary-month" class="text-xs font-medium text-slate-300">Reporting month</label>
    <select id="summary-month" name="month" onchange="this.form.submit()" class="min-h-11 min-w-48 max-w-full rounded-lg border border-white/20 bg-slate-900 pl-3 pr-10 py-2 text-sm font-semibold text-white focus:border-cyan-300 focus:outline-none focus:ring-2 focus:ring-cyan-300">
        @unless (collect($options)->contains('value', $selected))
            <option value="{{ $selected }}" selected>{{ $selected }}</option>
        @endunless
        @foreach ($options as $option)
            <option value="{{ $option['value'] }}" @selected($selected === $option['value'])>{{ $option['label'] }}</option>
        @endforeach
    </select>
</form>
