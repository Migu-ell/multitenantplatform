<x-layouts.app>
    <div class="max-w-6xl mx-auto space-y-6">
        <div class="rounded-3xl bg-white p-8 shadow-lg ring-1 ring-slate-200">
            <div class="flex flex-col gap-4 md:flex-row md:items-center md:justify-between">
                <div>
                    <p class="text-sm uppercase tracking-[0.3em] text-cyan-500">Settings</p>
                    <h1 class="text-3xl font-semibold text-slate-900">Shop Preferences</h1>
                    <p class="mt-2 text-slate-500">Manage the core settings for your computer parts store and workflow.</p>
                </div>
                <a href="{{ route('app.dashboard') }}" class="inline-flex items-center gap-2 rounded-3xl bg-[#2563EB] px-5 py-3 text-sm font-semibold text-white shadow-lg hover:bg-[#1D4ED8]">
                    <i class="fas fa-arrow-left"></i>
                    Back to dashboard
                </a>
            </div>
        </div>

        <div class="rounded-3xl bg-white p-6 shadow-lg ring-1 ring-slate-200">
            <h2 class="text-lg font-semibold text-slate-900">Coming Soon</h2>
            <p class="mt-3 text-slate-600">This settings area will let you configure shop details, notification preferences, user access, and repair workflows.</p>
            <div class="mt-6 grid gap-4 md:grid-cols-2">
                <div class="rounded-3xl border border-slate-200 bg-slate-50 p-5">
                    <p class="text-sm font-semibold text-slate-900">Profile</p>
                    <p class="mt-2 text-sm text-slate-500">Update store name, contact info, and brand theme.</p>
                </div>
                <div class="rounded-3xl border border-slate-200 bg-slate-50 p-5">
                    <p class="text-sm font-semibold text-slate-900">Notifications</p>
                    <p class="mt-2 text-sm text-slate-500">Control alerts for low stock, sales milestones, and repair updates.</p>
                </div>
                <div class="rounded-3xl border border-slate-200 bg-slate-50 p-5">
                    <p class="text-sm font-semibold text-slate-900">Users</p>
                    <p class="mt-2 text-sm text-slate-500">Manage cashier and technician access rights.</p>
                </div>
                <div class="rounded-3xl border border-slate-200 bg-slate-50 p-5">
                    <p class="text-sm font-semibold text-slate-900">Repair Workflow</p>
                    <p class="mt-2 text-sm text-slate-500">Customize job statuses and service categories.</p>
                </div>
            </div>
        </div>
    </div>
</x-layouts.app>
