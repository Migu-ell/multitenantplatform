<x-layouts.super-admin>
    <div class="mx-auto max-w-7xl space-y-6">
        <section class="workspace-hero workspace-hero-copy rounded-lg bg-slate-950 p-6 text-white">
            <p class="workspace-mobile-redundant text-xs font-semibold uppercase tracking-widest text-cyan-300">Super Admin Settings</p>
            <h1 class="mt-2 text-2xl font-semibold">Settings</h1>
            <p class="workspace-mobile-redundant mt-2 text-sm text-slate-300">Personalize your administration workspace.</p>
        </section>
        <x-form-errors />
        <section class="rounded-xl border border-slate-200 bg-white p-5 sm:p-6" aria-labelledby="admin-security-heading">
            <h2 id="admin-security-heading" class="text-lg font-semibold text-slate-950">Account security</h2>
            <p class="workspace-mobile-redundant mt-1 text-sm text-slate-600">Manage the password for your platform administrator account.</p>
            <div class="mt-4 flex flex-wrap gap-3">
                <a href="{{ route('admin.settings.password.edit') }}" class="btn-secondary">Change administrator password</a>
            </div>
        </section>
        <form method="POST" action="{{ route('admin.settings.appearance.update') }}" class="space-y-6">
            @csrf
            @method('PUT')
            <fieldset>
                <legend class="text-lg font-semibold text-slate-950">Workspace preset</legend>
                <div class="mt-4 grid gap-4 md:grid-cols-3">
                    @foreach ($presets as $key => $preset)
                        <label class="relative block cursor-pointer">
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
                                        <span class="flex gap-2"><span class="h-10 flex-1 rounded-md border border-slate-200 bg-white"></span><span class="h-10 flex-1 rounded-md border border-slate-200 bg-white"></span></span>
                                        <span class="block h-5 w-2/3 rounded-md border border-slate-200 bg-white"></span>
                                    </span>
                                </span>
                                <span class="flex items-start justify-between gap-3 p-4">
                                    <span><span class="block text-sm font-semibold text-slate-950">{{ $preset['name'] }}</span><span class="mt-1 block text-xs leading-5 text-slate-600">{{ $preset['description'] }}</span></span>
                                    <span class="appearance-check inline-flex h-5 w-5 shrink-0 items-center justify-center rounded-full border border-slate-400 text-transparent" aria-hidden="true"><i class="fas fa-check text-[10px]"></i></span>
                                </span>
                            </span>
                        </label>
                    @endforeach
                </div>
            </fieldset>
            <div class="flex flex-wrap items-center justify-between gap-4 border-t border-slate-200 pt-5">
                <p class="text-sm text-slate-600">Saved for your Super Admin account.</p>
                <button type="submit" class="btn-primary">Save appearance</button>
            </div>
        </form>
    </div>
</x-layouts.super-admin>
