<aside x-cloak :class="sidebarOpen ? 'translate-x-0' : '-translate-x-full lg:translate-x-0'" 
    class="fixed lg:fixed inset-y-0 left-0 w-64 bg-[#f7f7f2] text-slate-900 border-r border-slate-200 transition-transform duration-300 z-50">
    <div class="h-full flex flex-col overflow-y-auto">
        <!-- Logo -->
        <div class="px-6 py-6 border-b border-slate-200">
            <h2 class="text-xl font-bold tracking-tight text-slate-900">CESSNET</h2>
            <p class="text-xs text-slate-500">Task Management System</p>
        </div>
        
        <!-- Navigation -->
        @php
            $linkBase = 'group flex items-center gap-3 px-4 py-2 rounded-xl text-sm font-medium transition-colors';
            $linkInactive = 'text-slate-600 hover:text-slate-900 hover:bg-white';
            $linkActive = 'bg-green-600 text-white shadow-sm';
        @endphp
        <nav class="flex-1 px-3 py-6 space-y-2">
            @if (auth()->user()->role === 'super_admin')
                <!-- Super Admin Navigation -->
                <a href="{{ route('admin.dashboard') }}" 
                   class="{{ $linkBase }} {{ request()->routeIs('admin.dashboard') ? $linkActive : $linkInactive }}">
                    <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 12l2-3m0 0l7-4 7 4M5 9v10a1 1 0 001 1h12a1 1 0 001-1V9M9 21h6a2 2 0 002-2V9l-7-4-7 4v10a2 2 0 002 2z" />
                    </svg>
                    <span>Dashboard</span>
                </a>
                
                <a href="{{ route('admin.tenants.index') }}" 
                   class="{{ $linkBase }} {{ request()->routeIs('admin.tenants.*') ? $linkActive : $linkInactive }}">
                    <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 4.354a4 4 0 110 5.292M15 10H9m6 0a9 9 0 11-18 0 9 9 0 0118 0z" />
                    </svg>
                    <span>Tenants</span>
                </a>
            @else
                <!-- Tenant Roles Navigation -->
                @if (auth()->user()->role === 'shop_admin')
                    <!-- Shop Admin Menu -->
                    <a href="{{ route('app.dashboard') }}" 
                       class="{{ $linkBase }} {{ request()->routeIs('app.dashboard') ? $linkActive : $linkInactive }}">
                        <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 12l2-3m0 0l7-4 7 4M5 9v10a1 1 0 001 1h12a1 1 0 001-1V9M9 21h6a2 2 0 002-2V9l-7-4-7 4v10a2 2 0 002 2z" />
                        </svg>
                        <span>Dashboard</span>
                    </a>
                    
                    <a href="{{ route('app.products.index') }}" 
                       class="{{ $linkBase }} {{ request()->routeIs('app.products.*') ? $linkActive : $linkInactive }}">
                        <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M20 7l-8-4-8 4m0 0l8 4m-8-4v10l8 4m0-10l8 4m-8-4v10M8 5.5v10M16 5.5v10" />
                        </svg>
                        <span>Products</span>
                    </a>
                    
                    <a href="{{ route('app.customers.index') }}" 
                       class="{{ $linkBase }} {{ request()->routeIs('app.customers.*') ? $linkActive : $linkInactive }}">
                        <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 4.354a4 4 0 110 5.292M15 10H9m6 0a9 9 0 11-18 0 9 9 0 0118 0z" />
                        </svg>
                        <span>Customers</span>
                    </a>
                    
                    <a href="{{ route('app.sales.index') }}" 
                       class="{{ $linkBase }} {{ request()->routeIs('app.sales.*') ? $linkActive : $linkInactive }}">
                        <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8c-1.657 0-3 .895-3 2s1.343 2 3 2 3 .895 3 2-1.343 2-3 2m0-8c1.11 0 2.08.402 2.599 1M12 8V7m0 1v8m0 0v1m0-1c-1.11 0-2.08-.402-2.599-1M21 12a9 9 0 11-18 0 9 9 0 0118 0z" />
                        </svg>
                        <span>Sales</span>
                    </a>

                    <a href="{{ route('app.analytics.index') }}" 
                       class="{{ $linkBase }} {{ request()->routeIs('app.analytics.*') ? $linkActive : $linkInactive }}">
                        <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 3v18h18M7 15l3-3 4 4 5-6" />
                        </svg>
                        <span>Analytics</span>
                    </a>
                    
                    <a href="{{ route('app.repair-jobs.index') }}" 
                       class="{{ $linkBase }} {{ request()->routeIs('app.repair-jobs.*') ? $linkActive : $linkInactive }}">
                        <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 10V3L4 14h7v7l9-11h-7z" />
                        </svg>
                        <span>Repair Jobs</span>
                    </a>
                    
                    @if (Route::has('app.staff.index'))
                        <a href="{{ route('app.staff.index') }}" 
                           class="{{ $linkBase }} {{ request()->routeIs('app.staff.*') ? $linkActive : $linkInactive }}">
                            <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17 20h5v-2a3 3 0 00-5.856-1.487M15 10a3 3 0 11-6 0 3 0 016 0zM12 14a8 8 0 00-8 8v2h16v-2a8 8 0 00-8-8z" />
                            </svg>
                            <span>Staff</span>
                        </a>
                    @endif
                @elseif (auth()->user()->role === 'cashier')
                    <!-- Cashier Menu -->
                    <a href="{{ route('app.dashboard') }}" 
                       class="{{ $linkBase }} {{ request()->routeIs('app.dashboard') ? $linkActive : $linkInactive }}">
                        <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 12l2-3m0 0l7-4 7 4M5 9v10a1 1 0 001 1h12a1 1 0 001-1V9M9 21h6a2 2 0 002-2V9l-7-4-7 4v10a2 2 0 002 2z" />
                        </svg>
                        <span>Dashboard</span>
                    </a>
                    
                    <a href="{{ route('app.sales.create') }}" 
                       class="{{ $linkBase }} {{ request()->routeIs('app.sales.create') ? $linkActive : $linkInactive }}">
                        <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8c-1.657 0-3 .895-3 2s1.343 2 3 2 3 .895 3 2-1.343 2-3 2m0-8c1.11 0 2.08.402 2.599 1M12 8V7m0 1v8m0 0v1m0-1c-1.11 0-2.08-.402-2.599-1M21 12a9 9 0 11-18 0 9 9 0 0118 0z" />
                        </svg>
                        <span>POS</span>
                    </a>
                    
                    <a href="{{ route('app.sales.index') }}" 
                       class="{{ $linkBase }} {{ request()->routeIs('app.sales.index') ? $linkActive : $linkInactive }}">
                        <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 19v-6a2 2 0 00-2-2H5a2 2 0 00-2 2v6a2 2 0 002 2h2a2 2 0 002-2zm0 0V9a2 2 0 012-2h2a2 2 0 012 2v10m-6 0a2 2 0 002 2h2a2 2 0 002-2m0 0V5a2 2 0 012-2h2a2 2 0 012 2v14a2 2 0 01-2 2h-2a2 2 0 01-2-2z" />
                        </svg>
                        <span>Sales</span>
                    </a>
                @elseif (auth()->user()->role === 'technician')
                    <!-- Technician Menu -->
                    <a href="{{ route('app.dashboard') }}" 
                       class="{{ $linkBase }} {{ request()->routeIs('app.dashboard') ? $linkActive : $linkInactive }}">
                        <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 12l2-3m0 0l7-4 7 4M5 9v10a1 1 0 001 1h12a1 1 0 001-1V9M9 21h6a2 2 0 002-2V9l-7-4-7 4v10a2 2 0 002 2z" />
                        </svg>
                        <span>Dashboard</span>
                    </a>
                    
                    <a href="{{ route('app.repair-jobs.index') }}" 
                       class="{{ $linkBase }} {{ request()->routeIs('app.repair-jobs.*') ? $linkActive : $linkInactive }}">
                        <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 10V3L4 14h7v7l9-11h-7z" />
                        </svg>
                        <span>Repair Jobs</span>
                    </a>
                @endif
            @endif
        </nav>
        
        <!-- Footer -->
        <div class="px-3 py-4 border-t border-slate-200 space-y-2">
            <a href="#" class="{{ $linkBase }} {{ $linkInactive }}">
                <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M10.325 4.317c.426-1.756 2.924-1.756 3.35 0a1.724 1.724 0 002.573 1.066c1.543-.94 3.31.826 2.37 2.37a1.724 1.724 0 001.065 2.572c1.756.426 1.756 2.924 0 3.35a1.724 1.724 0 00-1.066 2.573c.94 1.543-.826 3.31-2.37 2.37a1.724 1.724 0 00-2.572 1.065c-.426 1.756-2.924 1.756-3.35 0a1.724 1.724 0 00-2.573-1.066c-1.543.94-3.31-.826-2.37-2.37a1.724 1.724 0 00-1.065-2.572c-1.756-.426-1.756-2.924 0-3.35a1.724 1.724 0 001.066-2.573c-.94-1.543.826-3.31 2.37-2.37.996.608 2.296.07 2.572-1.065z" />
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z" />
                </svg>
                <span>Settings</span>
            </a>
        </div>
    </div>
</aside>

<!-- Overlay for mobile -->
<div @click="sidebarOpen = false" 
     x-cloak
     :class="sidebarOpen ? 'visible' : 'invisible'"
     class="fixed inset-0 bg-black bg-opacity-50 lg:hidden z-40 transition-opacity duration-300">
</div>
