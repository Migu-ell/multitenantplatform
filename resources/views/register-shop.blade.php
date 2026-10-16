@php
    $centralUrl = rtrim(config('app.url'), '/');
    $loginUrl = $centralUrl . '/admin/login';
@endphp

<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>Evaluation access | Multi Tenant Platform</title>
    <link rel="icon" href="{{ url('/icons/magjp.svg') }}" type="image/svg+xml">
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body class="bg-slate-50 text-slate-950 antialiased">
    <div class="min-h-screen">
        <header class="border-b border-slate-200 bg-white/90 backdrop-blur">
            <div class="mx-auto flex max-w-7xl items-center justify-between px-4 py-4 sm:px-6 lg:px-8">
                <a href="{{ url('/') }}" class="flex items-center gap-3 rounded-xl focus:outline-none focus:ring-4 focus:ring-teal-500/10">
                    <span class="flex h-10 w-10 items-center justify-center rounded-xl bg-slate-950 text-teal-300"><x-lucide name="store" class="h-5 w-5" /></span>
                    <span>
                        <span class="block text-sm font-semibold leading-none tracking-tight">MTP</span>
                        <span class="mt-1 block text-xs font-medium text-slate-500">Multi Tenant Platform</span>
                    </span>
                </a>
                <a href="{{ $loginUrl }}" class="inline-flex h-10 items-center justify-center gap-2 rounded-xl border border-slate-200 bg-white px-4 text-sm font-semibold text-slate-700 shadow-sm transition hover:bg-slate-50 focus:outline-none focus:ring-4 focus:ring-teal-500/10">
                    <x-lucide name="log-in" class="h-4 w-4" />
                    Admin login
                </a>
            </div>
        </header>

        <main class="mx-auto grid max-w-7xl gap-8 px-4 py-10 sm:px-6 lg:grid-cols-[0.85fr_1.15fr] lg:px-8 lg:py-14">
            <section class="rounded-xl bg-slate-950 p-6 text-white shadow-xl shadow-slate-200 lg:p-8">
                <p class="text-sm font-semibold uppercase text-teal-300">Shop access</p>
                <h1 class="mt-4 text-3xl font-semibold tracking-tight sm:text-4xl">Get an evaluation account.</h1>
                <p class="mt-4 text-sm leading-6 text-slate-300">The MTP team arranges evaluation access. A platform administrator sets up each shop and its administrator account.</p>

                <div class="mt-8 space-y-4">
                    @foreach ([
                        ['shield-check', 'Separate shop records', 'Each shop has its own inventory, sales, repair, and staff records.'],
                        ['users', 'Shop administrator account', 'The shop owner receives an account to manage products and staff.'],
                        ['package', 'Products and staff', 'Add products, opening stock, reorder points, and staff accounts once the shop is ready.'],
                    ] as $item)
                        <div class="flex gap-4 rounded-xl border border-white/10 bg-white/[0.06] p-4">
                            <span class="flex h-10 w-10 shrink-0 items-center justify-center rounded-xl bg-teal-300/15 text-teal-200"><x-lucide :name="$item[0]" class="h-5 w-5" /></span>
                            <div>
                                <h2 class="text-sm font-semibold text-white">{{ $item[1] }}</h2>
                                <p class="mt-1 text-sm leading-6 text-slate-300">{{ $item[2] }}</p>
                            </div>
                        </div>
                    @endforeach
                </div>
            </section>

            <section class="rounded-xl border border-slate-200 bg-white p-6 shadow-sm lg:p-8">
                <div class="max-w-2xl">
                    <h2 class="text-2xl font-semibold tracking-tight text-slate-950">Request access</h2>
                    <p class="mt-2 text-sm leading-6 text-slate-600">Contact the MTP team at <a href="mailto:23-30094@g.batstate-u.edu.ph" class="break-all font-semibold text-teal-700 hover:text-teal-800">23-30094@g.batstate-u.edu.ph</a> for evaluation access.</p>
                </div>

                @if (session('status'))
                    <div class="mt-6 rounded-xl border border-amber-200 bg-amber-50 p-4 text-sm text-amber-900">
                        {{ session('status') }}
                    </div>
                @endif

                @if ($errors->any())
                    <div class="mt-6 rounded-xl border border-red-200 bg-red-50 p-4 text-sm text-red-800">
                        <p class="font-semibold">Please review the highlighted fields.</p>
                        <ul class="mt-2 list-disc space-y-1 pl-5">
                            @foreach ($errors->all() as $error)
                                <li>{{ $error }}</li>
                            @endforeach
                        </ul>
                    </div>
                @endif

                <div class="mt-8 rounded-xl border border-amber-200 bg-amber-50 p-5 text-sm text-amber-950">
                    <p class="font-semibold">Shop accounts are created by a platform administrator.</p>
                    <p class="mt-2 leading-6">You cannot register directly on this page. Once your account is ready, the team will provide your shop's login link.</p>
                </div>
                <x-policy-links class="mt-6 text-sm text-slate-600" link-class="hover:text-teal-800 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-teal-700" />
            </section>
        </main>
    </div>
</body>
</html>
