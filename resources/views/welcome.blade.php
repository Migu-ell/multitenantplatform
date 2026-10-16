@php
    $centralUrl = rtrim(config('app.url'), '/');
    $loginUrl = $centralUrl . '/admin/login';
    $registerUrl = $centralUrl . '/register';

    $features = [
        [
            'icon' => 'shield-check',
            'title' => 'Separate shop records',
            'description' => 'Each shop has its own inventory, sales, repair, and staff records.',
        ],
        [
            'icon' => 'users',
            'title' => 'Role-based access',
            'description' => 'Shop admins, cashiers, technicians, and platform admins have access to the tools for their role.',
        ],
        [
            'icon' => 'package',
            'title' => 'Stock monitoring',
            'description' => 'Check stock levels and record deliveries and stock adjustments.',
        ],
        [
            'icon' => 'bell-ring',
            'title' => 'Low-stock alerts',
            'description' => 'See which products have reached their reorder point.',
        ],
        [
            'icon' => 'trending-up',
            'title' => 'Forecasting and analytics',
            'description' => 'Review sales history and estimate product demand for the next seven days.',
        ],
        [
            'icon' => 'building-2',
            'title' => 'Repair jobs',
            'description' => 'Assign technicians and track repair status, parts, and labor charges.',
        ],
    ];

    $benefits = [
        'Review sales, stock, and repairs in one place.',
        'Check low-stock items before ordering supplies.',
        'Compare recent sales with demand forecasts.',
        'Give staff access to the tools they need for their work.',
    ];

    $steps = [
        ['Get shop access', 'The project team arranges evaluation accounts. A platform administrator creates each shop account.'],
        ['Add your products', 'Enter products, opening stock, and reorder points.'],
        ['Set up staff accounts', 'Assign shop admin, cashier, or technician roles.'],
        ['Record daily work', 'Record sales, update repairs, and review stock and reports.'],
    ];
@endphp

<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" class="scroll-smooth">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>Multi Tenant Platform | Computer Shop Management Platform</title>
    <link rel="icon" href="{{ url('/icons/magjp.svg') }}" type="image/svg+xml">
    <meta name="description" content="Manage computer shop inventory, sales, repairs, staff accounts, and demand forecasts with Multi Tenant Platform.">
    @vite(['resources/css/app.css', 'resources/js/app.js'])
    <style>[x-cloak]{display:none!important}</style>
</head>
<body class="bg-slate-50 text-slate-950 antialiased">
    <div class="min-h-screen overflow-hidden">
        <section class="relative isolate overflow-hidden bg-slate-950 text-white" x-data="{ open: false }">
            <div class="absolute inset-0 -z-10">
                <img src="{{ asset('images/cessnet-platform-hero.png') }}" alt="" class="h-full w-full object-cover object-center opacity-70">
                <div class="absolute inset-0 bg-[linear-gradient(90deg,rgba(2,6,23,0.96)_0%,rgba(2,6,23,0.9)_36%,rgba(2,6,23,0.56)_68%,rgba(2,6,23,0.35)_100%)]"></div>
                <div class="absolute inset-x-0 bottom-0 h-32 bg-gradient-to-t from-slate-50 to-transparent"></div>
            </div>

            <header class="mx-auto flex max-w-7xl items-center justify-between px-4 py-5 sm:px-6 lg:px-8">
                <a href="{{ url('/') }}" class="flex items-center gap-3 rounded-xl focus:outline-none focus:ring-4 focus:ring-teal-300/20">
                    <span class="flex h-10 w-10 items-center justify-center rounded-xl bg-white text-slate-950 shadow-sm">
                        <x-lucide name="store" class="h-5 w-5" />
                    </span>
                    <span>
                        <span class="block text-sm font-semibold leading-none tracking-tight">MTP</span>
                        <span class="mt-1 block text-xs font-medium text-slate-300">Multi Tenant Platform</span>
                    </span>
                </a>

                <nav class="hidden items-center gap-8 text-sm font-medium text-slate-200 lg:flex" aria-label="Primary navigation">
                    <a href="#features" class="transition hover:text-white">Features</a>
                    <a href="#benefits" class="transition hover:text-white">Benefits</a>
                    <a href="#pricing" class="transition hover:text-white">Evaluation access</a>
                </nav>

                <div class="hidden items-center gap-3 lg:flex">
                    <a href="{{ $loginUrl }}" class="inline-flex h-10 items-center justify-center rounded-xl border border-white/15 px-4 text-sm font-semibold text-white transition hover:bg-white/10 focus:outline-none focus:ring-4 focus:ring-teal-300/20">Admin login</a>
                    <a href="{{ $registerUrl }}" class="inline-flex h-10 items-center justify-center gap-2 rounded-xl bg-teal-300 px-4 text-sm font-semibold text-slate-950 shadow-sm transition hover:bg-teal-200 focus:outline-none focus:ring-4 focus:ring-teal-300/30">
                        Access information
                        <x-lucide name="arrow-right" class="h-4 w-4" />
                    </a>
                </div>

                <button type="button" @click="open = ! open" class="inline-flex h-10 w-10 items-center justify-center rounded-xl border border-white/15 text-white transition hover:bg-white/10 focus:outline-none focus:ring-4 focus:ring-teal-300/20 lg:hidden" aria-label="Toggle menu">
                    <x-lucide x-show="! open" name="menu" class="h-5 w-5" />
                    <x-lucide x-show="open" x-cloak name="x" class="h-5 w-5" />
                </button>
            </header>

            <div x-show="open" x-cloak x-transition class="mx-4 rounded-xl border border-white/10 bg-slate-950/95 p-3 shadow-xl lg:hidden">
                <div class="grid gap-1 text-sm font-semibold text-slate-200">
                    <a href="#features" @click="open = false" class="rounded-lg px-3 py-2 hover:bg-white/10">Features</a>
                    <a href="#benefits" @click="open = false" class="rounded-lg px-3 py-2 hover:bg-white/10">Benefits</a>
                    <a href="#pricing" @click="open = false" class="rounded-lg px-3 py-2 hover:bg-white/10">Evaluation access</a>
                    <div class="mt-2 grid grid-cols-2 gap-2">
                        <a href="{{ $loginUrl }}" class="inline-flex h-10 items-center justify-center rounded-xl border border-white/15 text-white">Admin login</a>
                        <a href="{{ $registerUrl }}" class="inline-flex h-10 items-center justify-center rounded-xl bg-teal-300 font-semibold text-slate-950">Access information</a>
                    </div>
                </div>
            </div>

            <div class="mx-auto grid max-w-7xl gap-12 px-4 pb-24 pt-20 sm:px-6 sm:pt-24 lg:grid-cols-[minmax(0,0.95fr)_minmax(360px,0.65fr)] lg:px-8 lg:pb-32 lg:pt-28">
                <div class="max-w-3xl">
                    <div class="inline-flex items-center gap-2 rounded-full border border-white/15 bg-white/10 px-3 py-1.5 text-xs font-semibold text-teal-100 shadow-sm backdrop-blur">
                        <span class="h-2 w-2 rounded-full bg-teal-300"></span>
                        Built for independent computer retail shops
                    </div>
                    <h1 class="mt-8 max-w-4xl text-4xl font-semibold leading-tight tracking-tight text-white sm:text-5xl lg:text-6xl">Computer Shop Operations Platform</h1>
                    <p class="mt-6 max-w-2xl text-base leading-7 text-slate-200 sm:text-lg">Manage stock, record sales, track repairs, and review demand forecasts for your computer shop.</p>
                    <div class="mt-8 flex flex-col gap-3 sm:flex-row">
                        <a href="{{ $registerUrl }}" class="inline-flex h-12 items-center justify-center gap-2 rounded-xl bg-teal-300 px-5 text-sm font-semibold text-slate-950 shadow-lg shadow-teal-950/20 transition hover:bg-teal-200 focus:outline-none focus:ring-4 focus:ring-teal-300/30">
                            Access information
                            <x-lucide name="arrow-right" class="h-4 w-4" />
                        </a>
                        <a href="{{ $loginUrl }}" class="inline-flex h-12 items-center justify-center gap-2 rounded-xl border border-white/15 bg-white/10 px-5 text-sm font-semibold text-white transition hover:bg-white/15 focus:outline-none focus:ring-4 focus:ring-teal-300/20">
                            <x-lucide name="log-in" class="h-4 w-4" />
                            Admin login
                        </a>
                    </div>
                    <dl class="mt-10 grid max-w-2xl grid-cols-3 gap-4 border-t border-white/10 pt-6 text-sm">
                        <div>
                            <dt class="text-slate-400">Shop records</dt>
                            <dd class="mt-1 font-semibold text-white">Kept separate</dd>
                        </div>
                        <div>
                            <dt class="text-slate-400">Staff access</dt>
                            <dd class="mt-1 font-semibold text-white">Assigned by role</dd>
                        </div>
                        <div>
                            <dt class="text-slate-400">Reports</dt>
                            <dd class="mt-1 font-semibold text-white">Sales and stock</dd>
                        </div>
                    </dl>
                </div>

                <aside class="self-end rounded-xl border border-white/10 bg-slate-950/70 p-5 shadow-2xl shadow-slate-950/40 backdrop-blur-md">
                    <div class="flex items-center justify-between gap-4">
                        <div>
                            <p class="text-xs font-semibold uppercase text-teal-200">Evaluation setup</p>
                            <p class="mt-1 text-lg font-semibold text-white">Two shops with sample data</p>
                        </div>
                        <span class="rounded-full bg-teal-300/15 px-3 py-1 text-xs font-semibold text-teal-100 ring-1 ring-teal-200/20">Sample data</span>
                    </div>
                    <p class="mt-4 text-sm leading-6 text-slate-300">Evaluators use sample records to try stock management, checkout, repair jobs, and reports.</p>
                    <div class="mt-5 grid grid-cols-2 gap-3 text-sm">
                        <div class="rounded-lg bg-white/10 p-3">
                            <p class="text-slate-400">Inventory</p>
                            <p class="mt-1 font-semibold text-white">Low-stock alerts</p>
                        </div>
                        <div class="rounded-lg bg-white/10 p-3">
                            <p class="text-slate-400">Planning</p>
                            <p class="mt-1 font-semibold text-white">Forecasting</p>
                        </div>
                    </div>
                </aside>
            </div>
        </section>

        <section class="border-y border-slate-200 bg-white">
            <div class="mx-auto grid max-w-7xl gap-4 px-4 py-6 sm:px-6 lg:grid-cols-[1fr_auto] lg:items-center lg:px-8">
                <p class="text-sm font-medium text-slate-600">This capstone evaluation uses <span class="font-semibold text-slate-950">sample shop records</span>. Please keep real customer information out of the evaluation accounts.</p>
                <div class="flex flex-wrap gap-2 text-xs font-semibold text-slate-700">
                    <span class="rounded-full bg-slate-100 px-3 py-1.5">Sales and stock records</span>
                    <span class="rounded-full bg-teal-50 px-3 py-1.5 text-teal-800">Staff permissions</span>
                    <span class="rounded-full bg-amber-50 px-3 py-1.5 text-amber-800">Inventory controls</span>
                </div>
            </div>
        </section>

        <main>
            <section id="features" class="mx-auto max-w-7xl px-4 py-20 sm:px-6 lg:px-8">
                <div class="max-w-2xl">
                    <p class="text-sm font-semibold uppercase text-teal-700">Core features</p>
                    <h2 class="mt-3 text-3xl font-semibold tracking-tight text-slate-950 sm:text-4xl">Tools for daily shop work.</h2>
                    <p class="mt-4 text-base leading-7 text-slate-600">Record transactions, check stock, manage repairs, and control staff access.</p>
                </div>

                <div class="mt-12 grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
                    @foreach ($features as $feature)
                        <article class="rounded-xl border border-slate-200 bg-white p-6 shadow-sm transition duration-200 hover:-translate-y-0.5 hover:border-teal-200 hover:shadow-md">
                            <div class="flex h-11 w-11 items-center justify-center rounded-xl bg-slate-950 text-teal-300">
                                <x-lucide :name="$feature['icon']" class="h-5 w-5" />
                            </div>
                            <h3 class="mt-5 text-base font-semibold text-slate-950">{{ $feature['title'] }}</h3>
                            <p class="mt-3 text-sm leading-6 text-slate-600">{{ $feature['description'] }}</p>
                        </article>
                    @endforeach
                </div>
            </section>

            <section id="benefits" class="bg-slate-950 py-20 text-white">
                <div class="mx-auto grid max-w-7xl gap-10 px-4 sm:px-6 lg:grid-cols-[0.9fr_1.1fr] lg:items-start lg:px-8">
                    <div>
                        <p class="text-sm font-semibold uppercase text-teal-300">Benefits</p>
                        <h2 class="mt-3 text-3xl font-semibold tracking-tight sm:text-4xl">Keep track of your shop.</h2>
                        <p class="mt-4 text-base leading-7 text-slate-300">Use sales and stock records to review daily work and plan purchases.</p>
                    </div>
                    <div class="grid gap-3 sm:grid-cols-2">
                        @foreach ($benefits as $benefit)
                            <div class="rounded-xl border border-white/10 bg-white/[0.06] p-5">
                                <x-lucide name="check" class="h-5 w-5 text-teal-300" />
                                <p class="mt-4 text-sm leading-6 text-slate-200">{{ $benefit }}</p>
                            </div>
                        @endforeach
                    </div>
                </div>
            </section>

            <section class="mx-auto max-w-7xl px-4 py-20 sm:px-6 lg:px-8">
                <div class="grid gap-12 lg:grid-cols-[0.85fr_1.15fr] lg:items-start">
                    <div>
                        <p class="text-sm font-semibold uppercase text-teal-700">How it works</p>
                        <h2 class="mt-3 text-3xl font-semibold tracking-tight text-slate-950 sm:text-4xl">Getting your shop ready.</h2>
                        <p class="mt-4 text-base leading-7 text-slate-600">Start with a shop account, then add products and staff.</p>
                    </div>
                    <div class="grid gap-4">
                        @foreach ($steps as $index => $step)
                            <div class="flex gap-4 rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
                                <div class="flex h-10 w-10 shrink-0 items-center justify-center rounded-xl bg-teal-50 text-sm font-semibold text-teal-800 ring-1 ring-teal-100">{{ $index + 1 }}</div>
                                <div>
                                    <h3 class="font-semibold text-slate-950">{{ $step[0] }}</h3>
                                    <p class="mt-2 text-sm leading-6 text-slate-600">{{ $step[1] }}</p>
                                </div>
                            </div>
                        @endforeach
                    </div>
                </div>
            </section>

            <section id="pricing" class="mx-auto max-w-7xl px-4 pb-20 sm:px-6 lg:px-8">
                <div class="overflow-hidden rounded-xl bg-slate-950 shadow-xl shadow-slate-200">
                    <div class="grid gap-8 p-6 text-white sm:p-8 lg:grid-cols-[1fr_auto] lg:items-center lg:p-10">
                        <div>
                            <p class="text-sm font-semibold uppercase text-teal-300">Capstone evaluation</p>
                            <h2 class="mt-3 text-3xl font-semibold tracking-tight">Access the evaluation.</h2>
                            <p class="mt-4 max-w-2xl text-sm leading-6 text-slate-300">The MTP team provides evaluation accounts and shop login links. Shop registration is currently handled by a platform administrator.</p>
                        </div>
                        <div class="flex flex-col gap-3 sm:flex-row lg:flex-col">
                            <a href="{{ $registerUrl }}" class="inline-flex h-12 items-center justify-center gap-2 rounded-xl bg-teal-300 px-5 text-sm font-semibold text-slate-950 transition hover:bg-teal-200 focus:outline-none focus:ring-4 focus:ring-teal-300/30">
                                Access information
                                <x-lucide name="arrow-right" class="h-4 w-4" />
                            </a>
                            <a href="{{ $loginUrl }}" class="inline-flex h-12 items-center justify-center rounded-xl border border-white/15 px-5 text-sm font-semibold text-white transition hover:bg-white/10 focus:outline-none focus:ring-4 focus:ring-teal-300/20">Platform admin login</a>
                        </div>
                    </div>
                </div>
            </section>
        </main>

        <footer class="border-t border-slate-200 bg-white">
            <div class="mx-auto grid max-w-7xl gap-8 px-4 py-10 sm:px-6 md:grid-cols-[1.2fr_0.8fr_0.8fr] lg:px-8">
                <div>
                    <div class="flex items-center gap-3">
                        <span class="flex h-10 w-10 items-center justify-center rounded-xl bg-slate-950 text-teal-300"><x-lucide name="store" class="h-5 w-5" /></span>
                        <div>
                            <p class="font-semibold text-slate-950">Multi Tenant Platform</p>
                            <p class="text-sm text-slate-500">Computer shop management</p>
                        </div>
                    </div>
                    <p class="mt-4 max-w-md text-sm leading-6 text-slate-600">Manage inventory, sales, repairs, and staff accounts.</p>
                </div>
                <div>
                    <p class="text-sm font-semibold text-slate-950">Quick links</p>
                    <div class="mt-4 grid gap-2 text-sm text-slate-600">
                        <a href="#features" class="hover:text-slate-950">Features</a>
                        <a href="#benefits" class="hover:text-slate-950">Benefits</a>
                        <a href="{{ $registerUrl }}" class="hover:text-slate-950">Access information</a>
                        <a href="{{ $loginUrl }}" class="hover:text-slate-950">Admin login</a>
                    </div>
                </div>
                <div>
                    <p class="text-sm font-semibold text-slate-950">Contact</p>
                    <div class="mt-4 grid gap-2 text-sm text-slate-600">
                        <span>For evaluation access and support, contact the MTP team.</span>
                        <a href="mailto:23-30094@g.batstate-u.edu.ph" class="break-all hover:text-slate-950">23-30094@g.batstate-u.edu.ph</a>
                    </div>
                    <x-policy-links class="mt-5 text-sm text-slate-600" link-class="hover:text-teal-800 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-teal-700" />
                </div>
            </div>
            <div class="border-t border-slate-100 py-5 text-center text-xs text-slate-500">&copy; {{ date('Y') }} Multi Tenant Platform. All rights reserved.</div>
        </footer>
    </div>
</body>
</html>
