<!DOCTYPE html>
<html lang="en" class="h-full bg-gray-100">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>{{ config('app.name') }} - @yield('title', 'Dashboard')</title>
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body class="h-full" x-data="{ sidebarOpen: false }">

    <div class="min-h-full">
        {{-- Sidebar --}}
        <nav class="fixed inset-y-0 left-0 w-64 bg-gray-900 text-white flex flex-col">
            <div class="flex items-center justify-center h-16 bg-gray-800">
                <span class="text-xl font-bold text-white">
                    {{ config('app.name') }}
                </span>
            </div>

            <div class="flex-1 px-4 py-6 space-y-2">
                @yield('sidebar')
            </div>

            <div class="px-4 py-4 border-t border-gray-700">
                <div class="text-sm text-gray-400">{{ auth()->user()->name }}</div>
                <div class="text-xs text-gray-500">{{ auth()->user()->role }}</div>
                <form method="POST" action="{{ route('logout') }}" class="mt-2">
                    @csrf
                    <button type="submit"
                        class="text-sm text-red-400 hover:text-red-300">
                        Logout
                    </button>
                </form>
            </div>
        </nav>

        {{-- Main content --}}
        <div class="ml-64 flex flex-col min-h-screen">
            <header class="bg-white shadow">
                <div class="px-6 py-4">
                    <h1 class="text-2xl font-semibold text-gray-800">
                        @yield('title', 'Dashboard')
                    </h1>
                </div>
            </header>

            <main class="flex-1 p-6">
                @if(session('success'))
                    <div class="mb-4 px-4 py-3 bg-green-100 border border-green-400 text-green-800 rounded">
                        {{ session('success') }}
                    </div>
                @endif

                @if(session('error'))
                    <div class="mb-4 px-4 py-3 bg-red-100 border border-red-400 text-red-800 rounded">
                        {{ session('error') }}
                    </div>
                @endif

                @yield('content')
            </main>
        </div>
    </div>

    <script src="//unpkg.com/alpinejs" defer></script>
</body>
</html>