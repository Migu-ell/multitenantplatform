@php
    $centralUrl = rtrim(config('app.url'), '/');
    $loginUrl = $centralUrl . '/admin/login';
    $registerUrl = $centralUrl . '/register';

    $features = [
        [
            'icon' => 'shield-check',
            'title' => 'Secure tenant isolation',
            'description' => 'Every shop runs in its own protected workspace, keeping inventory, sales, and staff data separated by tenant.',
        ],
        [
            'icon' => 'users',
            'title' => 'Role-based access',
            'description' => 'Owners, shop admins, cashiers, technicians, and platform admins see only the tools their role needs.',
        ],
        [
            'icon' => 'package',
            'title' => 'Real-time inventory',
            'description' => 'Monitor product quantities, movement, and reorder levels before stock gaps interrupt daily sales.',
        ],
        [
            'icon' => 'bell-ring',
            'title' => 'ROP alerts',
            'description' => 'Automated reorder point alerts help teams act early on fast-moving computer parts and accessories.',
        ],
        [
            'icon' => 'trending-up',
            'title' => 'Forecasting and analytics',
            'description' => 'Turn sales history into clear demand signals for smarter purchasing and branch planning.',
        ],
        [
            'icon' => 'building-2',
            'title' => 'Branch-ready operations',
            'description' => 'Give growing computer shops one operational system that can scale from a single counter to multiple branches.',
        ],
    ];

    $benefits = [
        'Spend less time checking spreadsheets and more time serving customers.',
        'Reduce stockouts with clearer visibility into low-stock and fast-moving items.',
        'Make purchasing decisions from sales data instead of guesswork.',
        'Keep staff workflows simple with dashboards tailored to each role.',
    ];

    $steps = [
        ['Register your shop', 'Create a tenant request with your shop details and primary owner account.'],
        ['Set up operations', 'Add products, reorder thresholds, staff roles, and branch details.'],
        ['Invite your team', 'Give cashiers and technicians focused workspaces with the right permissions.'],
        ['Manage with confidence', 'Track sales, inventory, repair jobs, and analytics from one reliable system.'],
    ];
@endphp

<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" class="scroll-smooth">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>CESSNET Cloud Operations | Computer Shop Management Platform</title>
    <meta name="description" content="A multi-tenant cloud platform for computer retail shops to manage inventory, sales, staff roles, repairs, and analytics from one secure workspace.">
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
                        <span class="block text-sm font-semibold leading-none tracking-tight">CESSNET</span>
                        <span class="mt-1 block text-xs font-medium text-slate-300">Cloud Operations</span>
                    </span>
                </a>

                <nav class="hidden items-center gap-8 text-sm font-medium text-slate-200 lg:flex" aria-label="Primary navigation">
                    <a href="#features" class="transition hover:text-white">Features</a>
                    <a href="#benefits" class="transition hover:text-white">Benefits</a>
                    <a href="#pricing" class="transition hover:text-white">Pricing/Contact</a>
                </nav>

                <div class="hidden items-center gap-3 lg:flex">
                    <a href="{{ $loginUrl }}" class="inline-flex h-10 items-center justify-center rounded-xl border border-white/15 px-4 text-sm font-semibold text-white transition hover:bg-white/10 focus:outline-none focus:ring-4 focus:ring-teal-300/20">Login</a>
                    <a href="{{ $registerUrl }}" class="inline-flex h-10 items-center justify-center gap-2 rounded-xl bg-teal-300 px-4 text-sm font-semibold text-slate-950 shadow-sm transition hover:bg-teal-200 focus:outline-none focus:ring-4 focus:ring-teal-300/30">
                        Get Started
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
                    <a href="#pricing" @click="open = false" class="rounded-lg px-3 py-2 hover:bg-white/10">Pricing/Contact</a>
                    <div class="mt-2 grid grid-cols-2 gap-2">
                        <a href="{{ $loginUrl }}" class="inline-flex h-10 items-center justify-center rounded-xl border border-white/15 text-white">Login</a>
                        <a href="{{ $registerUrl }}" class="inline-flex h-10 items-center justify-center rounded-xl bg-teal-300 font-semibold text-slate-950">Register</a>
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
                    <p class="mt-6 max-w-2xl text-base leading-7 text-slate-200 sm:text-lg">Run inventory, sales, repairs, staff access, and demand forecasting from one secure cloud workspace designed for growing computer retail teams.</p>
                    <div class="mt-8 flex flex-col gap-3 sm:flex-row">
                        <a href="{{ $registerUrl }}" class="inline-flex h-12 items-center justify-center gap-2 rounded-xl bg-teal-300 px-5 text-sm font-semibold text-slate-950 shadow-lg shadow-teal-950/20 transition hover:bg-teal-200 focus:outline-none focus:ring-4 focus:ring-teal-300/30">
                            Register Your Shop
                            <x-lucide name="arrow-right" class="h-4 w-4" />
                        </a>
                        <a href="{{ $loginUrl }}" class="inline-flex h-12 items-center justify-center gap-2 rounded-xl border border-white/15 bg-white/10 px-5 text-sm font-semibold text-white transition hover:bg-white/15 focus:outline-none focus:ring-4 focus:ring-teal-300/20">
                            <x-lucide name="log-in" class="h-4 w-4" />
                            Login
                        </a>
                    </div>
                    <dl class="mt-10 grid max-w-2xl grid-cols-3 gap-4 border-t border-white/10 pt-6 text-sm">
                        <div>
                            <dt class="text-slate-400">Architecture</dt>
                            <dd class="mt-1 font-semibold text-white">Multi-tenant</dd>
                        </div>
                        <div>
                            <dt class="text-slate-400">Access</dt>
                            <dd class="mt-1 font-semibold text-white">RBAC ready</dd>
                        </div>
                        <div>
                            <dt class="text-slate-400">Quality focus</dt>
                            <dd class="mt-1 font-semibold text-white">SERVQUAL</dd>
                        </div>
                    </dl>
                </div>

                <aside class="self-end rounded-xl border border-white/10 bg-slate-950/70 p-5 shadow-2xl shadow-slate-950/40 backdrop-blur-md">
                    <div class="flex items-center justify-between gap-4">
                        <div>
                            <p class="text-xs font-semibold uppercase text-teal-200">Pilot partner</p>
                            <p class="mt-1 text-lg font-semibold text-white">Cessnet Computers</p>
                        </div>
                        <span class="rounded-full bg-teal-300/15 px-3 py-1 text-xs font-semibold text-teal-100 ring-1 ring-teal-200/20">Case study</span>
                    </div>
                    <p class="mt-4 text-sm leading-6 text-slate-300">Validated around practical shop workflows: stock monitoring, cashier sales, technician repair queues, and admin visibility.</p>
                    <div class="mt-5 grid grid-cols-2 gap-3 text-sm">
                        <div class="rounded-lg bg-white/10 p-3">
                            <p class="text-slate-400">Inventory</p>
                            <p class="mt-1 font-semibold text-white">ROP alerts</p>
                        </div>
                        <div class="rounded-lg bg-white/10 p-3">
                            <p class="text-slate-400">Decisions</p>
                            <p class="mt-1 font-semibold text-white">Forecasting</p>
                        </div>
                    </div>
                </aside>
            </div>
        </section>

        <section class="border-y border-slate-200 bg-white">
            <div class="mx-auto grid max-w-7xl gap-4 px-4 py-6 sm:px-6 lg:grid-cols-[1fr_auto] lg:items-center lg:px-8">
                <p class="text-sm font-medium text-slate-600">Trusted pilot workflow with <span class="font-semibold text-slate-950">Cessnet Computers</span>, focused on reliability, responsiveness, usability, and secure tenant operations.</p>
                <div class="flex flex-wrap gap-2 text-xs font-semibold text-slate-700">
                    <span class="rounded-full bg-slate-100 px-3 py-1.5">ISO/IEC 25010 aligned</span>
                    <span class="rounded-full bg-teal-50 px-3 py-1.5 text-teal-800">Role-aware dashboards</span>
                    <span class="rounded-full bg-amber-50 px-3 py-1.5 text-amber-800">Inventory controls</span>
                </div>
            </div>
        </section>

        <main>
            <section id="features" class="mx-auto max-w-7xl px-4 py-20 sm:px-6 lg:px-8">
                <div class="max-w-2xl">
                    <p class="text-sm font-semibold uppercase text-teal-700">Core features</p>
                    <h2 class="mt-3 text-3xl font-semibold tracking-tight text-slate-950 sm:text-4xl">Everything a computer shop needs, organized by the way teams actually work.</h2>
                    <p class="mt-4 text-base leading-7 text-slate-600">The platform keeps daily operations clear for staff while giving owners and admins the control they need to scale safely.</p>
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
                        <h2 class="mt-3 text-3xl font-semibold tracking-tight sm:text-4xl">Modernize operations without adding complexity.</h2>
                        <p class="mt-4 text-base leading-7 text-slate-300">Designed for small-to-medium computer retail shops that need structure, not another hard-to-maintain spreadsheet.</p>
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
                        <h2 class="mt-3 text-3xl font-semibold tracking-tight text-slate-950 sm:text-4xl">A clear path from sign-up to daily operations.</h2>
                        <p class="mt-4 text-base leading-7 text-slate-600">Progressive setup keeps onboarding understandable, so shop owners can start with essentials and expand as the team grows.</p>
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
                            <p class="text-sm font-semibold uppercase text-teal-300">Ready to modernize?</p>
                            <h2 class="mt-3 text-3xl font-semibold tracking-tight">Register your computer shop and start with the workflows that matter most.</h2>
                            <p class="mt-4 max-w-2xl text-sm leading-6 text-slate-300">Existing tenants can continue directly to login. New shops can submit registration details for platform review and setup.</p>
                        </div>
                        <div class="flex flex-col gap-3 sm:flex-row lg:flex-col">
                            <a href="{{ $registerUrl }}" class="inline-flex h-12 items-center justify-center gap-2 rounded-xl bg-teal-300 px-5 text-sm font-semibold text-slate-950 transition hover:bg-teal-200 focus:outline-none focus:ring-4 focus:ring-teal-300/30">
                                Register Your Shop
                                <x-lucide name="arrow-right" class="h-4 w-4" />
                            </a>
                            <a href="{{ $loginUrl }}" class="inline-flex h-12 items-center justify-center rounded-xl border border-white/15 px-5 text-sm font-semibold text-white transition hover:bg-white/10 focus:outline-none focus:ring-4 focus:ring-teal-300/20">Login to your tenant</a>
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
                            <p class="font-semibold text-slate-950">CESSNET Cloud Operations</p>
                            <p class="text-sm text-slate-500">Multi-tenant computer retail management</p>
                        </div>
                    </div>
                    <p class="mt-4 max-w-md text-sm leading-6 text-slate-600">A cloud-based platform for inventory control, sales workflows, repair visibility, and role-aware operations.</p>
                </div>
                <div>
                    <p class="text-sm font-semibold text-slate-950">Quick links</p>
                    <div class="mt-4 grid gap-2 text-sm text-slate-600">
                        <a href="#features" class="hover:text-slate-950">Features</a>
                        <a href="#benefits" class="hover:text-slate-950">Benefits</a>
                        <a href="{{ $registerUrl }}" class="hover:text-slate-950">Register</a>
                        <a href="{{ $loginUrl }}" class="hover:text-slate-950">Login</a>
                    </div>
                </div>
                <div>
                    <p class="text-sm font-semibold text-slate-950">Contact</p>
                    <div class="mt-4 grid gap-2 text-sm text-slate-600">
                        <span>For shop onboarding and platform inquiries.</span>
                        <a href="mailto:support@cessnet.local" class="hover:text-slate-950">support@cessnet.local</a>
                    </div>
                </div>
            </div>
            <div class="border-t border-slate-100 py-5 text-center text-xs text-slate-500">&copy; {{ date('Y') }} CESSNET Cloud Operations. All rights reserved.</div>
        </footer>
    </div>
</body>
</html>
