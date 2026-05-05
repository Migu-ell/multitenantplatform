@extends('layouts.app')

@section('title', 'Shop Dashboard')

@section('sidebar')
    <a href="/dashboard"
       class="flex items-center px-3 py-2 rounded-md bg-gray-700 text-white text-sm">
        Dashboard
    </a>
    @if(auth()->user()->role === 'shop_admin')
    <a href="/products"
       class="flex items-center px-3 py-2 rounded-md text-gray-300 hover:bg-gray-700 text-sm">
        Products
    </a>
    <a href="/customers"
       class="flex items-center px-3 py-2 rounded-md text-gray-300 hover:bg-gray-700 text-sm">
        Customers
    </a>
    @endif
    @if(in_array(auth()->user()->role, ['shop_admin', 'cashier']))
    <a href="/sales"
       class="flex items-center px-3 py-2 rounded-md text-gray-300 hover:bg-gray-700 text-sm">
        Sales
    </a>
    @endif
    @if(in_array(auth()->user()->role, ['shop_admin', 'technician']))
    <a href="/repair-jobs"
       class="flex items-center px-3 py-2 rounded-md text-gray-300 hover:bg-gray-700 text-sm">
        Repair Jobs
    </a>
    @endif
@endsection

@section('content')
<div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-4 gap-6">
    <div class="bg-white rounded-lg shadow p-6">
        <div class="text-sm text-gray-500">Total Products</div>
        <div class="text-3xl font-bold text-gray-800 mt-1">{{ $stats['total_products'] }}</div>
    </div>
    <div class="bg-white rounded-lg shadow p-6">
        <div class="text-sm text-gray-500">Low Stock Items</div>
        <div class="text-3xl font-bold text-red-600 mt-1">{{ $stats['low_stock'] }}</div>
    </div>
    <div class="bg-white rounded-lg shadow p-6">
        <div class="text-sm text-gray-500">Total Customers</div>
        <div class="text-3xl font-bold text-blue-600 mt-1">{{ $stats['total_customers'] }}</div>
    </div>
    <div class="bg-white rounded-lg shadow p-6">
        <div class="text-sm text-gray-500">Today's Sales</div>
        <div class="text-3xl font-bold text-green-600 mt-1">
            ₱{{ number_format($stats['todays_sales'], 2) }}
        </div>
    </div>
    <div class="bg-white rounded-lg shadow p-6">
        <div class="text-sm text-gray-500">Pending Repairs</div>
        <div class="text-3xl font-bold text-yellow-600 mt-1">{{ $stats['pending_repairs'] }}</div>
    </div>
</div>
@endsection