<x-layouts.app>
    <div class="mx-auto max-w-4xl">
        <div class="mb-8">
            <a href="{{ route('app.repair-jobs.index') }}" class="mb-4 inline-flex min-h-11 items-center gap-2 text-sm font-medium text-teal-700 hover:text-teal-900">
                <i class="fas fa-arrow-left"></i> Back to Repair Jobs
            </a>
            <h1 class="text-3xl font-bold text-gray-900">Repair job #{{ $repairJob->id }}</h1>
            <p class="mt-2 text-sm text-slate-600">{{ $repairJob->status === 'completed' ? 'This repair is marked completed and is locked.' : 'Repair details. Progress can be changed from Update.' }}</p>
        </div>
        <x-card>
            <dl class="grid gap-6 sm:grid-cols-2">
                <div><dt class="text-sm text-slate-500">Status</dt><dd class="mt-1 font-medium text-slate-900">{{ ['pending' => 'Pending', 'in_progress' => 'In progress', 'released' => 'For release', 'completed' => 'Completed'][$repairJob->status] ?? $repairJob->status }}</dd></div>
                <div><dt class="text-sm text-slate-500">Customer</dt><dd class="mt-1 font-medium text-slate-900">{{ $repairJob->customer?->name ?? 'N/A' }}</dd></div>
                <div><dt class="text-sm text-slate-500">Device</dt><dd class="mt-1 font-medium text-slate-900">{{ $repairJob->device }}</dd></div>
                <div><dt class="text-sm text-slate-500">Technician</dt><dd class="mt-1 font-medium text-slate-900">{{ $repairJob->technician?->name ?? 'Unassigned' }}</dd></div>
                <div><dt class="text-sm text-slate-500">Reported issue</dt><dd class="mt-1 whitespace-pre-wrap text-slate-900">{{ $repairJob->issue_description ?: 'Not recorded' }}</dd></div>
                <div><dt class="text-sm text-slate-500">Saved technician notes</dt><dd class="mt-1 whitespace-pre-wrap text-slate-900">{{ $repairJob->technician_notes ?: 'No notes recorded' }}</dd></div>
                <div><dt class="text-sm text-slate-500">Estimated cost</dt><dd class="mt-1 text-slate-900">{{ $repairJob->estimated_cost !== null ? '₱'.number_format($repairJob->estimated_cost, 2) : 'Not recorded' }}</dd></div>
            </dl>
        </x-card>
    </div>
</x-layouts.app>
