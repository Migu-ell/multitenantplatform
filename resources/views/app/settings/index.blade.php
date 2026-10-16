<x-layouts.app title="Shop settings - Multi Tenant Platform">
    <div class="mx-auto max-w-6xl space-y-8">
        <header class="flex flex-wrap items-start justify-between gap-4">
            <div>
                <h1 class="text-2xl font-semibold text-slate-950">Shop settings</h1>
                <p class="mt-2 text-sm text-slate-600">Manage your shop workspace and printed quotations.</p>
            </div>
            <a href="{{ route('app.dashboard') }}" class="btn-secondary">
                <i class="fas fa-arrow-left text-xs" aria-hidden="true"></i>
                Dashboard
            </a>
        </header>

        @if (session('success'))
            <div role="status" class="rounded-lg border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm font-medium text-emerald-900">
                {{ session('success') }}
            </div>
        @endif

        <section class="rounded-xl border border-slate-200 bg-white p-5" aria-labelledby="account-security-heading">
            <h2 id="account-security-heading" class="text-lg font-semibold text-slate-950">Account security</h2>
            <p class="mt-1 text-sm text-slate-600">Verification codes go to the shop administrator email.</p>
            <div class="mt-4 flex flex-wrap gap-3">
                <a href="{{ route('password.change') }}" class="btn-secondary">Change administrator password</a>
                <a href="{{ route('app.staff.index') }}" class="btn-secondary">Manage staff and reset passwords</a>
            </div>
        </section>

        <h2 class="text-lg font-semibold text-slate-950">Appearance</h2>
        <form method="POST" action="{{ route('app.settings.appearance.update') }}" class="space-y-6">
            @csrf
            @method('PUT')

            <fieldset>
                <legend class="text-base font-semibold text-slate-950">Workspace preset</legend>
                <p class="mt-1 text-sm text-slate-600">The current look is preserved until you save another preset.</p>

                <div class="mt-5 grid gap-4 md:grid-cols-2 xl:grid-cols-3">
                    @foreach ($presets as $key => $preset)
                        <label class="group relative block cursor-pointer">
                            <input type="radio" name="theme" value="{{ $key }}" class="peer sr-only" @checked(old('theme', $selectedTheme) === $key)>
                            <span class="block h-full overflow-hidden rounded-lg border border-slate-200 bg-white shadow-sm transition hover:border-slate-400 peer-checked:border-teal-700 peer-checked:ring-2 peer-checked:ring-teal-700 peer-focus-visible:outline peer-focus-visible:outline-2 peer-focus-visible:outline-offset-4 peer-focus-visible:outline-teal-700">
                                <span class="flex h-36 border-b border-slate-200" aria-hidden="true" style="background-color: {{ $preset['canvas'] }}">
                                    <span class="flex w-16 flex-col gap-2 p-3" style="background-color: {{ $preset['sidebar'] }}">
                                        <span class="h-3 w-3 rounded-sm" style="background-color: {{ $preset['accent'] }}"></span>
                                        <span class="mt-3 h-1.5 w-9 rounded-full bg-white/70"></span>
                                        <span class="h-1.5 w-7 rounded-full bg-white/30"></span>
                                        <span class="h-1.5 w-8 rounded-full bg-white/30"></span>
                                    </span>
                                    <span class="flex-1 space-y-3 p-4">
                                        <span class="block h-6 w-full rounded-md" style="background-color: {{ $preset['sidebar'] }}"></span>
                                        <span class="flex gap-2">
                                            <span class="h-10 flex-1 rounded-md border border-slate-200 bg-white"></span>
                                            <span class="h-10 flex-1 rounded-md border border-slate-200 bg-white"></span>
                                        </span>
                                        <span class="block h-5 w-2/3 rounded-md border border-slate-200 bg-white"></span>
                                    </span>
                                </span>
                                <span class="flex items-start justify-between gap-3 p-4">
                                    <span>
                                        <span class="block text-sm font-semibold text-slate-950">{{ $preset['name'] }}</span>
                                        <span class="mt-1 block text-xs leading-5 text-slate-600">{{ $preset['description'] }}</span>
                                    </span>
                                    <span class="appearance-check inline-flex h-5 w-5 shrink-0 items-center justify-center rounded-full border border-slate-400 text-transparent" aria-hidden="true">
                                        <i class="fas fa-check text-[10px]"></i>
                                    </span>
                                </span>
                            </span>
                        </label>
                    @endforeach
                </div>
            </fieldset>

            <div class="rounded-xl border border-slate-200 bg-white p-5">
                <h2 class="text-base font-semibold text-slate-950">Printed quotations</h2>
                <label for="quotation_platform_credit" class="mt-4 flex cursor-pointer items-start gap-3 text-sm text-slate-700">
                    <input id="quotation_platform_credit" name="quotation_platform_credit" type="checkbox" value="1" @checked(old('quotation_platform_credit', $quotationPlatformCredit)) class="mt-1 rounded border-slate-300 text-emerald-700 focus:ring-emerald-600">
                    <span>Show “Prepared with MTP” at the bottom of printed quotations.<span class="mt-1 block text-xs text-slate-500">Optional. Your shop name remains the main heading.</span></span>
                </label>
            </div>

            @error('theme')
                <p class="text-sm font-medium text-red-700" role="alert">{{ $message }}</p>
            @enderror

            <div class="flex items-center justify-between gap-4 border-t border-slate-200 pt-5">
                <p class="text-xs text-slate-500">Visible to your shop admin, cashiers, and technicians.</p>
                <button type="submit" class="btn-primary shrink-0">Save settings</button>
            </div>
        </form>


    </div>
</x-layouts.app>
