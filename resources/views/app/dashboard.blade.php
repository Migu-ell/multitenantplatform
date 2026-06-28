<x-layouts.app>
    <div class="max-w-7xl mx-auto">
        @php
            $role = auth()->user()->role;
        @endphp
        <!-- Page Header -->
        <div class="mb-8 flex flex-col gap-4 md:flex-row md:items-center md:justify-between">
            <div>
                <h1 class="text-3xl font-bold text-gray-900">Dashboard</h1>
                <p class="text-gray-600 mt-2">Welcome back, {{ auth()->user()->name }}!</p>
            </div>
            @if (in_array($role, ['shop_admin', 'cashier'], true))
                <form method="GET" class="flex items-center gap-2">
                    <label for="month" class="text-sm text-gray-600">Month</label>
                    <select id="month" name="month" onchange="this.form.submit()"
                            class="px-3 py-2 border border-gray-300 rounded-lg text-sm focus:outline-none focus:ring-2 focus:ring-green-500">
                        @foreach ($monthOptions as $option)
                            <option value="{{ $option['value'] }}" @selected($option['value'] === $selectedMonth)>
                                {{ $option['label'] }}
                            </option>
                        @endforeach
                    </select>
                </form>
            @endif
        </div>
        
        <!-- Stats Grid -->
        @if ($role === 'shop_admin')
            <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-5 gap-6 mb-8">
                <x-stat-card 
                    :label="$todaySalesLabel ?? 'Today\'s Sales'"
                    value="₱{{ number_format($todaySales ?? 0, 2) }}"
                    color="green"
                    icon='<svg class="w-6 h-6" fill="currentColor" viewBox="0 0 24 24"><path d="M12 8c-1.657 0-3 .895-3 2s1.343 2 3 2 3 .895 3 2-1.343 2-3 2m0-8c1.11 0 2.08.402 2.599 1M12 8V7m0 1v8m0 0v1m0-1c-1.11 0-2.08-.402-2.599-1M21 12a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>'
                />
                
                <x-stat-card 
                    label="Total Products"
                    value="{{ $totalProducts ?? 0 }}"
                    color="blue"
                    icon='<svg class="w-6 h-6" fill="currentColor" viewBox="0 0 24 24"><path d="M20 7l-8-4-8 4m0 0l8 4m-8-4v10l8 4m0-10l8 4m-8-4v10M8 5.5v10M16 5.5v10"/></svg>'
                />
                
                <x-stat-card 
                    label="Low Stock"
                    value="{{ $lowStockCount ?? 0 }}"
                    color="red"
                    icon='<svg class="w-6 h-6" fill="currentColor" viewBox="0 0 24 24"><path d="M12 8v4m0 4v.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>'
                />
                
                <x-stat-card 
                    label="Pending Repairs"
                    value="{{ $pendingRepairs ?? 0 }}"
                    color="yellow"
                    icon='<svg class="w-6 h-6" fill="currentColor" viewBox="0 0 24 24"><path d="M13 10V3L4 14h7v7l9-11h-7z"/></svg>'
                />
                
                <x-stat-card 
                    label="Total Customers"
                    value="{{ $totalCustomers ?? 0 }}"
                    color="purple"
                    icon='<svg class="w-6 h-6" fill="currentColor" viewBox="0 0 24 24"><path d="M12 4.354a4 4 0 110 5.292M15 10H9m6 0a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>'
                />
            </div>
        @endif

        @if ($role === 'cashier')
            <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-6 mb-8">
                <x-stat-card 
                    :label="$todaySalesLabel ?? 'Today\'s Sales'"
                    value="₱{{ number_format($todaySales ?? 0, 2) }}"
                    color="green"
                    icon='<svg class="w-6 h-6" fill="currentColor" viewBox="0 0 24 24"><path d="M12 8c-1.657 0-3 .895-3 2s1.343 2 3 2 3 .895 3 2-1.343 2-3 2m0-8c1.11 0 2.08.402 2.599 1M12 8V7m0 1v8m0 0v1m0-1c-1.11 0-2.08-.402-2.599-1M21 12a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>'
                />
                <x-stat-card 
                    label="Total Sales"
                    value="₱{{ number_format($cashierTotalSales ?? 0, 2) }}"
                    color="blue"
                    icon='<svg class="w-6 h-6" fill="currentColor" viewBox="0 0 24 24"><path d="M4 4h16v4H4V4zm0 6h16v10H4V10z"/></svg>'
                />
                <x-stat-card 
                    label="Transactions"
                    value="{{ $cashierTransactionCount ?? 0 }}"
                    color="yellow"
                    icon='<svg class="w-6 h-6" fill="currentColor" viewBox="0 0 24 24"><path d="M5 3h14a2 2 0 012 2v14a2 2 0 01-2 2H5a2 2 0 01-2-2V5a2 2 0 012-2zm0 4h14M7 11h4m-4 4h10"/></svg>'
                />
            </div>
        @endif

        @if ($role === 'technician')
            <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-6 mb-8">
                <x-stat-card 
                    label="Assigned Repairs"
                    value="{{ $technicianAssignedRepairs ?? 0 }}"
                    color="blue"
                    icon='<svg class="w-6 h-6" fill="currentColor" viewBox="0 0 24 24"><path d="M13 10V3L4 14h7v7l9-11h-7z"/></svg>'
                />
                <x-stat-card 
                    label="In Progress"
                    value="{{ $technicianInProgressRepairs ?? 0 }}"
                    color="yellow"
                    icon='<svg class="w-6 h-6" fill="currentColor" viewBox="0 0 24 24"><path d="M12 6v6l4 2"/></svg>'
                />
                <x-stat-card 
                    label="Completed / Released"
                    value="{{ $technicianCompletedRepairs ?? 0 }}"
                    color="green"
                    icon='<svg class="w-6 h-6" fill="currentColor" viewBox="0 0 24 24"><path d="M5 13l4 4L19 7"/></svg>'
                />
            </div>
        @endif
        
        <!-- Sales Chart -->
        @if (in_array($role, ['shop_admin', 'cashier'], true))
            <x-card title="Sales Trend - {{ $selectedMonthLabel ?? '' }}" class="lg:col-span-2">
                <div style="position: relative; height: 400px;">
                    <canvas id="salesChart"></canvas>
                </div>
            </x-card>
        @endif
        
        <!-- Quick Actions -->
        @if ($role === 'shop_admin')
            <div class="mt-8 grid grid-cols-1 md:grid-cols-3 gap-6">
                <x-card>
                    <div class="text-center">
                        <div class="text-4xl mb-4">📦</div>
                        <h3 class="font-semibold text-gray-900 mb-2">Manage Products</h3>
                        <p class="text-sm text-gray-600 mb-4">Add, edit, or remove products</p>
                        <x-button href="{{ route('app.products.index') }}" variant="secondary" size="sm">
                            Go to Products
                        </x-button>
                    </div>
                </x-card>
                
                <x-card>
                    <div class="text-center">
                        <div class="text-4xl mb-4">👥</div>
                        <h3 class="font-semibold text-gray-900 mb-2">Customer Records</h3>
                        <p class="text-sm text-gray-600 mb-4">View and manage customers</p>
                        <x-button href="{{ route('app.customers.index') }}" variant="secondary" size="sm">
                            Go to Customers
                        </x-button>
                    </div>
                </x-card>
                
                <x-card>
                    <div class="text-center">
                        <div class="text-4xl mb-4">🔧</div>
                        <h3 class="font-semibold text-gray-900 mb-2">Repair Jobs</h3>
                        <p class="text-sm text-gray-600 mb-4">Track and manage repairs</p>
                        <x-button href="{{ route('app.repair-jobs.index') }}" variant="secondary" size="sm">
                            Go to Repair Jobs
                        </x-button>
                    </div>
                </x-card>
            </div>
        @endif
    </div>
    
    @if (in_array($role, ['shop_admin', 'cashier'], true))
        <script>
            document.addEventListener('DOMContentLoaded', function() {
                const ctx = document.getElementById('salesChart').getContext('2d');
                
                const labels = @json($salesChartDays ?? []);
                const data = @json($salesChartData ?? []);
                
                new Chart(ctx, {
                    type: 'line',
                    data: {
                        labels: labels,
                        datasets: [{
                            label: 'Daily Sales (₱)',
                            data: data,
                            borderColor: '#16a34a',
                            backgroundColor: 'rgba(22, 163, 74, 0.1)',
                            borderWidth: 2,
                            fill: true,
                            tension: 0.4,
                            pointBackgroundColor: '#16a34a',
                            pointBorderColor: '#fff',
                            pointBorderWidth: 2,
                            pointRadius: 4,
                            pointHoverRadius: 6
                        }]
                    },
                    options: {
                        responsive: true,
                        maintainAspectRatio: false,
                        plugins: {
                            legend: {
                                display: true,
                                labels: {
                                    usePointStyle: true,
                                    padding: 15
                                }
                            }
                        },
                        scales: {
                            y: {
                                beginAtZero: true,
                                ticks: {
                                    callback: function(value) {
                                        return '₱' + value.toLocaleString();
                                    }
                                }
                            }
                        }
                    }
                });
            });
        </script>
    @endif
</x-layouts.app>
