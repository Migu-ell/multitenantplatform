@extends('layouts.app')

@section('title', 'Add Tenant')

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
<div class="max-w-2xl bg-white shadow rounded-lg p-6">
    <form method="POST" action="{{ route('admin.tenants.store') }}">
        @csrf

        <div class="grid grid-cols-1 gap-4">
            <div>
                <label class="block text-sm font-medium text-gray-700">Shop Name</label>
                <input type="text" name="shop_name" value="{{ old('shop_name') }}"
                    class="mt-1 block w-full rounded-md border-gray-300 shadow-sm focus:border-blue-500 focus:ring-blue-500">
                @error('shop_name')<p class="text-red-500 text-xs mt-1">{{ $message }}</p>@enderror
            </div>

            <div>
                <label class="block text-sm font-medium text-gray-700">Owner Name</label>
                <input type="text" name="owner_name" value="{{ old('owner_name') }}"
                    class="mt-1 block w-full rounded-md border-gray-300 shadow-sm focus:border-blue-500 focus:ring-blue-500">
                @error('owner_name')<p class="text-red-500 text-xs mt-1">{{ $message }}</p>@enderror
            </div>

            <div>
                <label class="block text-sm font-medium text-gray-700">Email</label>
                <input type="email" name="email" value="{{ old('email') }}"
                    class="mt-1 block w-full rounded-md border-gray-300 shadow-sm focus:border-blue-500 focus:ring-blue-500">
                @error('email')<p class="text-red-500 text-xs mt-1">{{ $message }}</p>@enderror
            </div>

            <div>
                <label class="block text-sm font-medium text-gray-700">Phone Number</label>
                <input type="text" name="phone_number" value="{{ old('phone_number') }}"
                    class="mt-1 block w-full rounded-md border-gray-300 shadow-sm focus:border-blue-500 focus:ring-blue-500">
            </div>

            <div>
                <label class="block text-sm font-medium text-gray-700">Domain</label>
                <div class="flex mt-1">
                    <input type="text" name="domain" value="{{ old('domain') }}"
                        placeholder="cessnet"
                        class="block w-full rounded-md border-gray-300 shadow-sm focus:border-blue-500 focus:ring-blue-500">
                </div>
                <p class="text-xs text-gray-500 mt-1">e.g. type "cessnet" for cessnet.localhost</p>
                @error('domain')<p class="text-red-500 text-xs mt-1">{{ $message }}</p>@enderror
            </div>

            <div>
                <label class="block text-sm font-medium text-gray-700">Admin Password</label>
                <input type="password" name="admin_password"
                    class="mt-1 block w-full rounded-md border-gray-300 shadow-sm focus:border-blue-500 focus:ring-blue-500">
                @error('admin_password')<p class="text-red-500 text-xs mt-1">{{ $message }}</p>@enderror
            </div>
        </div>

        <div class="mt-6 flex gap-3">
            <button type="submit"
                class="px-4 py-2 bg-blue-600 text-white rounded-md text-sm hover:bg-blue-700">
                Create Tenant
            </button>
            <a href="{{ route('admin.tenants.index') }}"
                class="px-4 py-2 bg-gray-200 text-gray-700 rounded-md text-sm hover:bg-gray-300">
                Cancel
            </a>
        </div>
    </form>
</div>
@endsection