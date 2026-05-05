@extends('layouts.app')

@section('title', 'Super Admin Dashboard')

@section('sidebar')
    <a href="{{ route('admin.dashboard') }}"
       class="flex items-center px-3 py-2 rounded-md bg-gray-700 text-white text-sm">
        Dashboard
    </a>
    <a href="{{ route('admin.tenants.index') }}"
       class="flex items-center px-3 py-2 rounded-md text-gray-300 hover:bg-gray-700 text-sm">
        Tenants
    </a>
@endsection

@section('content')
<div class="grid grid-cols-1 md:grid-cols-3 gap-6">
    <div class="bg-white rounded-lg shadow p-6">
        <div class="text-sm text-gray-500">Total Tenants</div>
        <div class="text-3xl font-bold text-gray-800 mt-1">{{ $stats['total_tenants'] }}</div>
    </div>
    <div class="bg-white rounded-lg shadow p-6">
        <div class="text-sm text-gray-500">Active Tenants</div>
        <div class="text-3xl font-bold text-green-600 mt-1">{{ $stats['active_tenants'] }}</div>
    </div>
    <div class="bg-white rounded-lg shadow p-6">
        <div class="text-sm text-gray-500">Total Users</div>
        <div class="text-3xl font-bold text-blue-600 mt-1">{{ $stats['total_users'] }}</div>
    </div>
</div>
@endsection