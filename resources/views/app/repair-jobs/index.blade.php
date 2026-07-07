<x-layouts.app>
    <div class="page-shell">
        @php
            $isTechnician = auth()->user()->role === 'technician';
        @endphp
        <!-- Page Header -->
        <div class="mb-6 flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
            <div>
                <h1 class="page-heading">Repair Jobs</h1>
                <p class="page-subheading">Track and manage repair jobs</p>
            </div>
            @if (! $isTechnician)
                <x-button href="{{ route('app.repair-jobs.create') }}" variant="primary">
                    <i class="fas fa-plus"></i> New Job
                </x-button>
            @endif
        </div>
        
        <!-- Status Filter -->
        <div class="mb-6 flex flex-wrap gap-2 rounded-2xl border border-slate-700 bg-white p-2 shadow-sm">
            <a href="{{ route('app.repair-jobs.index') }}" 
               class="px-3 py-2 rounded-xl text-sm font-semibold {{ !request('status') ? 'bg-green-600 text-white' : 'text-slate-300 hover:bg-slate-800 hover:text-white' }}">
                All
            </a>
            <a href="{{ route('app.repair-jobs.index', ['status' => 'pending']) }}" 
               class="px-3 py-2 rounded-xl text-sm font-semibold {{ request('status') === 'pending' ? 'bg-amber-500 text-white' : 'text-slate-300 hover:bg-slate-800 hover:text-white' }}">
                Pending
            </a>
            <a href="{{ route('app.repair-jobs.index', ['status' => 'in_progress']) }}" 
               class="px-3 py-2 rounded-xl text-sm font-semibold {{ request('status') === 'in_progress' ? 'bg-green-600 text-white' : 'text-slate-300 hover:bg-slate-800 hover:text-white' }}">
                In Progress
            </a>
            <a href="{{ route('app.repair-jobs.index', ['status' => 'completed']) }}" 
               class="px-3 py-2 rounded-xl text-sm font-semibold {{ request('status') === 'completed' ? 'bg-emerald-600 text-white' : 'text-slate-300 hover:bg-slate-800 hover:text-white' }}">
                Completed
            </a>
            <a href="{{ route('app.repair-jobs.index', ['status' => 'released']) }}" 
               class="px-3 py-2 rounded-xl text-sm font-semibold {{ request('status') === 'released' ? 'bg-violet-600 text-white' : 'text-slate-300 hover:bg-slate-800 hover:text-white' }}">
                Released
            </a>
        </div>
        
        <!-- Jobs Table -->
        <x-card>
            <div class="overflow-x-auto">
                <table class="table-soft w-full">
                    <thead>
                        <tr>
                            <th>Job ID</th>
                            <th>Customer</th>
                            <th>Device</th>
                            <th>Description</th>
                            <th>Status</th>
                            <th>Date</th>
                            <th>Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($repairJobs as $job)
                            <tr>
                                <td class="font-mono text-xs text-slate-900">{{ $job->id }}</td>
                                <td class="text-slate-900">{{ $job->customer?->name ?? 'N/A' }}</td>
                                <td class="text-slate-600">{{ $job->device }}</td>
                                <td class="text-xs text-slate-600">{{ Str::limit($job->issue_description ?? '', 40) }}</td>
                                <td>
                                    <x-badge status="{{ $job->status }}">
                                        {{ ucfirst(str_replace('_', ' ', $job->status)) }}
                                    </x-badge>
                                </td>
                                <td class="text-slate-600">{{ $job->created_at->format('M d, Y') }}</td>
                                <td>
                                    <div class="flex items-center gap-2">
                                        <a href="{{ route('app.repair-jobs.edit', $job->id) }}" 
                                           class="text-cyan-300 hover:text-blue-800 text-sm font-medium">
                                            Edit
                                        </a>
                                        @if (! $isTechnician)
                                            <form action="{{ route('app.repair-jobs.destroy', $job->id) }}" 
                                                  method="POST" class="inline"
                                                  onsubmit="return confirm('Are you sure?')">
                                                @csrf
                                                @method('DELETE')
                                                <button type="submit" class="action-link-danger">
                                                    Delete
                                                </button>
                                            </form>
                                        @endif
                                    </div>
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="7" class="py-8 text-center text-cyan-300">
                                    No repair jobs found.
                                    @if (! $isTechnician)
                                        <a href="{{ route('app.repair-jobs.create') }}" class="text-cyan-300 hover:underline">Create one</a>
                                    @endif
                                </td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </x-card>
        
        <!-- Pagination -->
        @if ($repairJobs->hasPages())
            <div class="mt-6">
                {{ $repairJobs->links() }}
            </div>
        @endif
    </div>
</x-layouts.app>
