<header class="bg-white border-b border-gray-200 sticky top-0 z-40">
    <div class="px-6 py-4 flex items-center justify-between">
        <div class="flex items-center gap-3">
            <button @click="sidebarOpen = !sidebarOpen" class="lg:hidden text-gray-600 hover:text-gray-900">
                <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 6h16M4 12h16M4 18h16" />
                </svg>
            </button>
            <!-- <h1 class="text-xl font-bold text-gray-900">CESSNET</h1> -->
        </div>
        
        <div class="flex items-center gap-6">
            <span class="text-sm text-gray-600">
                @if (auth()->user()->role === 'super_admin')
                    Super Admin
                @else
                    {{ ucfirst(str_replace('_', ' ', auth()->user()->role)) }} - {{ tenant('shop_name') ?? 'N/A' }}
                @endif
            </span>
            
            <div class="flex items-center gap-3 pl-6 border-l border-gray-200">
                <span class="text-sm text-gray-600">{{ auth()->user()->name }}</span>
                <form method="POST" action="{{ route('logout') }}" class="inline">
                    @csrf
                    <button type="submit" class="text-sm text-gray-600 hover:text-gray-900 font-medium">
                        Logout
                    </button>
                </form>
            </div>
        </div>
    </div>
</header>
