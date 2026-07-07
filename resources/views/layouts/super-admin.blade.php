@props([
    'hideHeader' => true,
    'sidebarFooterProfile' => true,
    'fixedViewport' => false,
])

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
<body class="bg-slate-50 {{ $fixedViewport ? 'overflow-hidden' : 'min-h-screen' }}">
    <div x-data="{ sidebarOpen: false, toastOpen: @js(session()->has('success')), toastMessage: @js(session('success')), toastType: @js(session('success') ? 'success' : null) }" class="min-h-screen">
        <x-sidebar :show-footer-profile="$sidebarFooterProfile" />
        
        <div class="flex h-screen min-h-0 flex-col lg:ml-72">
            @unless ($hideHeader)
                <x-header />
            @endunless
            
            <main class="min-h-0 flex-1 {{ $fixedViewport ? 'overflow-hidden' : 'overflow-auto' }}">
                <div class="{{ $fixedViewport ? 'h-full min-h-0' : '' }} p-3 sm:p-4 lg:p-5">
                    {{ $slot }}
                </div>
            </main>
        </div>

        <template x-if="toastOpen">
            <div x-show="toastOpen" x-transition class="fixed bottom-5 right-5 z-50 max-w-sm rounded-2xl border border-slate-200 bg-white px-5 py-4 shadow-xl">
                <div class="flex items-start gap-3">
                    <div class="mt-1 text-blue-600">
                        <i class="fas fa-check-circle"></i>
                    </div>
                    <div>
                        <p class="text-sm font-semibold text-slate-900">Success</p>
                        <p class="mt-1 text-sm text-slate-600" x-text="toastMessage"></p>
                    </div>
                    <button type="button" @click="toastOpen = false" class="ml-auto text-slate-400 hover:text-slate-700">
                        <i class="fas fa-times"></i>
                    </button>
                </div>
            </div>
        </template>
    </div>
</body>
</html>
