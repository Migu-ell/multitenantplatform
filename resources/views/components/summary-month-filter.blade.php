@props(['options', 'selected'])

<form method="GET" action="{{ route('app.dashboard') }}" class="inline-flex">
    <label for="summary-month" class="sr-only">Summary month</label>
    <select id="summary-month" name="month" onchange="this.form.submit()" class="min-h-11 rounded-lg border border-white/20 bg-slate-900 px-3 py-2 text-sm font-semibold text-white focus:border-cyan-300 focus:outline-none focus:ring-2 focus:ring-cyan-300">
        @unless (collect($options)->contains('value', $selected))
            <option value="{{ $selected }}" selected>{{ $selected }}</option>
        @endunless
        @foreach ($options as $option)
            <option value="{{ $option['value'] }}" @selected($selected === $option['value'])>{{ $option['label'] }}</option>
        @endforeach
    </select>
</form>
