<x-layouts.app>
    <div class="max-w-7xl mx-auto">
        <!-- Page Header -->
        <div class="mb-8">
            <h1 class="text-3xl font-bold text-gray-900">Dashboard</h1>
            <p class="text-gray-600 mt-2">Welcome back, {{ auth()->user()->name }}!</p>
        </div>
        
        <!-- Stats Grid -->
        <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-5 gap-6 mb-8">
            <x-stat-card 
                label="Today's Sales"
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
        
        <!-- Sales Chart -->
        <x-card title="30-Day Sales Trend" class="lg:col-span-2">
            <div style="position: relative; height: 400px;">
                <canvas id="salesChart"></canvas>
            </div>
        </x-card>
        
        <!-- Quick Actions -->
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
    </div>
    
    <script>
        document.addEventListener('DOMContentLoaded', function() {
            const ctx = document.getElementById('salesChart').getContext('2d');
            
            // Sample 30-day data - replace with actual data from controller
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
</x-layouts.app>
