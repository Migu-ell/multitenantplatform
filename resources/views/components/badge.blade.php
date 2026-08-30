@props([
    'status' => 'default',
])

@php
$normalizedStatus = strtolower((string) $status);

$classes = match ($normalizedStatus) {
    'active', 'completed', 'verified' => 'status-success',
    'pending', 'low_stock' => 'status-warning',
    'in_progress',
    'claimed',
    'database_created',
    'migrated',
    'runtime_granted',
    'admin_created',
    'provisioning',
    'shop_admin' => 'status-info',
    'failed', 'suspended', 'out_of_stock', 'blocked' => 'status-danger',
    'inactive', 'released', 'cashier', 'technician', 'default' => 'status-neutral',
    default => 'status-neutral',
};
@endphp

<span {{ $attributes->class(['status-badge', $classes]) }}>
    {{ $slot }}
</span>
