<x-layouts.app>
    <div class="max-w-7xl mx-auto">
        @php
            $isTechnician = auth()->user()->role === 'technician';
        @endphp
        <!-- Page Header -->
        <div class="mb-8 flex justify-between items-center">
            <div>
                <h1 class="text-3xl font-bold text-gray-900">Repair Jobs</h1>
                <p class="text-gray-600 mt-2">Track and manage repair jobs</p>
            </div>
            @if (! $isTechnician)
                <x-button href="{{ route('app.repair-jobs.create') }}" variant="primary">
                    <i class="fas fa-plus"></i> New Job
                </x-button>
            @endif
        </div>
        
        <!-- Status Filter -->
        <div class="mb-6 flex gap-2 flex-wrap">
            <a href="{{ route('app.repair-jobs.index') }}" 
               class="px-4 py-2 rounded-lg {{ !request('status') ? 'bg-green-600 text-white' : 'bg-gray-200 text-gray-900 hover:bg-gray-300' }}">
                All
            </a>
            <a href="{{ route('app.repair-jobs.index', ['status' => 'pending']) }}" 
               class="px-4 py-2 rounded-lg {{ request('status') === 'pending' ? 'bg-yellow-600 text-white' : 'bg-gray-200 text-gray-900 hover:bg-gray-300' }}">
                Pending
            </a>
            <a href="{{ route('app.repair-jobs.index', ['status' => 'in_progress']) }}" 
               class="px-4 py-2 rounded-lg {{ request('status') === 'in_progress' ? 'bg-blue-600 text-white' : 'bg-gray-200 text-gray-900 hover:bg-gray-300' }}">
                In Progress
            </a>
            <a href="{{ route('app.repair-jobs.index', ['status' => 'completed']) }}" 
               class="px-4 py-2 rounded-lg {{ request('status') === 'completed' ? 'bg-green-600 text-white' : 'bg-gray-200 text-gray-900 hover:bg-gray-300' }}">
                Completed
            </a>
            <a href="{{ route('app.repair-jobs.index', ['status' => 'released']) }}" 
               class="px-4 py-2 rounded-lg {{ request('status') === 'released' ? 'bg-purple-600 text-white' : 'bg-gray-200 text-gray-900 hover:bg-gray-300' }}">
                Released
            </a>
        </div>
        
        <!-- Jobs Table -->
        <x-card>
            <div class="overflow-x-auto">
                <table class="w-full text-sm">
                    <thead class="border-b border-gray-200">
                        <tr class="bg-gray-50">
                            <th class="text-left py-3 px-4 font-semibold text-gray-900">Job ID</th>
                            <th class="text-left py-3 px-4 font-semibold text-gray-900">Customer</th>
                            <th class="text-left py-3 px-4 font-semibold text-gray-900">Device</th>
                            <th class="text-left py-3 px-4 font-semibold text-gray-900">Description</th>
                            <th class="text-left py-3 px-4 font-semibold text-gray-900">Status</th>
                            <th class="text-left py-3 px-4 font-semibold text-gray-900">Date</th>
                            <th class="text-left py-3 px-4 font-semibold text-gray-900">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($repairJobs as $job)
                            <tr class="border-b border-gray-200 hover:bg-gray-50">
                                <td class="py-3 px-4 text-gray-900 font-mono text-xs">{{ $job->id }}</td>
                                <td class="py-3 px-4 text-gray-900">{{ $job->customer?->name ?? 'N/A' }}</td>
                                <td class="py-3 px-4 text-gray-600">{{ $job->device }}</td>
                                <td class="py-3 px-4 text-gray-600 text-xs">{{ Str::limit($job->issue_description ?? '', 40) }}</td>
                                <td class="py-3 px-4">
                                    <x-badge status="{{ $job->status }}">
                                        {{ ucfirst(str_replace('_', ' ', $job->status)) }}
                                    </x-badge>
                                </td>
                                <td class="py-3 px-4 text-gray-600">{{ $job->created_at->format('M d, Y') }}</td>
                                <td class="py-3 px-4">
                                    <div class="flex items-center gap-2">
                                        <a href="{{ route('app.repair-jobs.edit', $job->id) }}" 
                                           class="text-green-600 hover:text-green-900 text-sm font-medium">
                                            Edit
                                        </a>
                                        @if (! $isTechnician)
                                            <form action="{{ route('app.repair-jobs.destroy', $job->id) }}" 
                                                  method="POST" class="inline"
                                                  onsubmit="return confirm('Are you sure?')">
                                                @csrf
                                                @method('DELETE')
                                                <button type="submit" class="text-red-600 hover:text-red-900 text-sm font-medium">
                                                    Delete
                                                </button>
                                            </form>
                                        @endif
                                    </div>
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="7" class="py-8 text-center text-gray-500">
                                    No repair jobs found.
                                    @if (! $isTechnician)
                                        <a href="{{ route('app.repair-jobs.create') }}" class="text-green-600 hover:underline">Create one</a>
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
