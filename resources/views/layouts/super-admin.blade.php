<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>{{ $title ?? 'CESSNET - Super Admin' }}</title>
    @vite(['resources/css/app.css', 'resources/js/app.js'])
    <script defer src="https://cdn.jsdelivr.net/npm/alpinejs@3.x.x/dist/cdn.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
</head>
<body class="bg-gray-50">
    <div x-data="{ sidebarOpen: false }">
        <x-sidebar />
        
        <div class="lg:ml-64 flex flex-col min-h-screen">
            <x-header />
            
            <main class="flex-1 overflow-auto">
                <div class="p-4 md:p-8">
                    {{ $slot }}
                </div>
            </main>
        </div>
    </div>
</body>
</html>
