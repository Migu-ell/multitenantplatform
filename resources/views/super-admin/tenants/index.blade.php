@extends('layouts.app')

@section('title', 'Manage Tenants')

@section('sidebar')
    <a href="{{ route('admin.dashboard') }}"
       class="flex items-center px-3 py-2 rounded-md text-gray-300 hover:bg-gray-700 text-sm">
        Dashboard
    </a>
    <a href="{{ route('admin.tenants.index') }}"
       class="flex items-center px-3 py-2 rounded-md bg-gray-700 text-white text-sm">
        Tenants
    </a>
@endsection

@section('content')
<div class="mb-4 flex justify-between items-center">
    <h2 class="text-lg font-semibold text-gray-700">All Tenants</h2>
    <a href="{{ route('admin.tenants.create') }}"
       class="px-4 py-2 bg-blue-600 text-white rounded-md text-sm hover:bg-blue-700">
        + Add Tenant
    </a>
</div>

<div class="bg-white shadow rounded-lg overflow-hidden">
    <table class="min-w-full divide-y divide-gray-200">
        <thead class="bg-gray-50">
            <tr>
                <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase">Shop</th>
                <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase">Owner</th>
                <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase">Email</th>
                <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase">Status</th>
                <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase">Actions</th>
            </tr>
        </thead>
        <tbody class="divide-y divide-gray-200">
            @forelse($tenants as $tenant)
            <tr>
                <td class="px-6 py-4 text-sm text-gray-900">{{ $tenant->shop_name }}</td>
                <td class="px-6 py-4 text-sm text-gray-600">{{ $tenant->owner_name }}</td>
                <td class="px-6 py-4 text-sm text-gray-600">{{ $tenant->email }}</td>
                <td class="px-6 py-4">
                    <span class="px-2 py-1 text-xs rounded-full
                        {{ $tenant->status === 'active' ? 'bg-green-100 text-green-800' : 'bg-red-100 text-red-800' }}">
                        {{ $tenant->status }}
                    </span>
                </td>
                <td class="px-6 py-4 text-sm space-x-2">
                    <a href="{{ route('admin.tenants.show', $tenant) }}"
                       class="text-blue-600 hover:underline">View</a>
                    <a href="{{ route('admin.tenants.edit', $tenant) }}"
                       class="text-yellow-600 hover:underline">Edit</a>
                    <form method="POST" action="{{ route('admin.tenants.destroy', $tenant) }}"
                          class="inline"
                          onsubmit="return confirm('Delete this tenant?')">
                        @csrf @method('DELETE')
                        <button type="submit" class="text-red-600 hover:underline">Delete</button>
                    </form>
                </td>
            </tr>
            @empty
            <tr>
                <td colspan="5" class="px-6 py-4 text-center text-gray-500">No tenants yet.</td>
            </tr>
            @endforelse
        </tbody>
    </table>
    <div class="px-6 py-4">{{ $tenants->links() }}</div>
</div>
@endsection