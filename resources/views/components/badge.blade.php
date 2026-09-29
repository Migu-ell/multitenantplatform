@props([
    'status' => 'default', // active, inactive, pending, in_progress, completed, released, suspended
])

@php
$classes = match($status) {
    'active' => 'bg-green-100 text-green-800',
    'inactive' => 'bg-gray-100 text-gray-800',
    'pending' => 'bg-yellow-100 text-yellow-800',
    'in_progress' => 'bg-blue-100 text-blue-800',
    'completed' => 'bg-green-100 text-green-800',
    'released' => 'bg-purple-100 text-purple-800',
    'suspended' => 'bg-red-100 text-red-800',
    'shop_admin' => 'bg-blue-100 text-blue-800',
    'cashier' => 'bg-green-100 text-green-800',
    'technician' => 'bg-orange-100 text-orange-800',
    default => 'bg-gray-100 text-gray-800',
};
@endphp

<span {{ $attributes->class("inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-medium {$classes}") }}>
    {{ $slot }}
</span>
