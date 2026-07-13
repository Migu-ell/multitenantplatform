@php
    $centralUrl = rtrim(config('app.url'), '/');
    $loginUrl = $centralUrl . '/login';
@endphp

<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>Register Your Shop | CESSNET Cloud Operations</title>
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body class="bg-slate-50 text-slate-950 antialiased">
    <div class="min-h-screen">
        <header class="border-b border-slate-200 bg-white/90 backdrop-blur">
            <div class="mx-auto flex max-w-7xl items-center justify-between px-4 py-4 sm:px-6 lg:px-8">
                <a href="{{ url('/') }}" class="flex items-center gap-3 rounded-xl focus:outline-none focus:ring-4 focus:ring-teal-500/10">
                    <span class="flex h-10 w-10 items-center justify-center rounded-xl bg-slate-950 text-teal-300"><x-lucide name="store" class="h-5 w-5" /></span>
                    <span>
                        <span class="block text-sm font-semibold leading-none tracking-tight">CESSNET</span>
                        <span class="mt-1 block text-xs font-medium text-slate-500">Cloud Operations</span>
                    </span>
                </a>
                <a href="{{ $loginUrl }}" class="inline-flex h-10 items-center justify-center gap-2 rounded-xl border border-slate-200 bg-white px-4 text-sm font-semibold text-slate-700 shadow-sm transition hover:bg-slate-50 focus:outline-none focus:ring-4 focus:ring-teal-500/10">
                    <x-lucide name="log-in" class="h-4 w-4" />
                    Login
                </a>
            </div>
        </header>

        <main class="mx-auto grid max-w-7xl gap-8 px-4 py-10 sm:px-6 lg:grid-cols-[0.85fr_1.15fr] lg:px-8 lg:py-14">
            <section class="rounded-xl bg-slate-950 p-6 text-white shadow-xl shadow-slate-200 lg:p-8">
                <p class="text-sm font-semibold uppercase text-teal-300">Tenant registration</p>
                <h1 class="mt-4 text-3xl font-semibold tracking-tight sm:text-4xl">Start your computer shop workspace.</h1>
                <p class="mt-4 text-sm leading-6 text-slate-300">Submit your shop details and create the owner account. New tenant requests stay pending until the platform admin reviews and activates them.</p>

                <div class="mt-8 space-y-4">
                    @foreach ([
                        ['shield-check', 'Secure tenant workspace', 'Your shop data is prepared in an isolated tenant environment.'],
                        ['users', 'Owner account included', 'The primary owner is created as the shop admin for activation.'],
                        ['package', 'Inventory-ready setup', 'Add products, staff, ROP alerts, and sales workflows after approval.'],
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
                    <h2 class="text-2xl font-semibold tracking-tight text-slate-950">Shop registration details</h2>
                    <p class="mt-2 text-sm leading-6 text-slate-600">Use accurate information so the platform admin can verify and activate your tenant workspace.</p>
                </div>

                @if (session('success'))
                    <div class="mt-6 rounded-xl border border-teal-200 bg-teal-50 p-4 text-sm text-teal-900">
                        {{ session('success') }}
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

                <form method="POST" action="{{ url('/register') }}" class="mt-8 grid gap-5">
                    @csrf
                    <div class="grid gap-5 md:grid-cols-2">
                        <label class="grid gap-2 text-sm font-semibold text-slate-700">
                            Shop name
                            <input name="shop_name" value="{{ old('shop_name') }}" required class="form-control" placeholder="Cessnet Computers">
                        </label>
                        <label class="grid gap-2 text-sm font-semibold text-slate-700">
                            Owner name
                            <input name="owner_name" value="{{ old('owner_name') }}" required class="form-control" placeholder="Full name">
                        </label>
                    </div>

                    <div class="grid gap-5 md:grid-cols-2">
                        <label class="grid gap-2 text-sm font-semibold text-slate-700">
                            Email address
                            <input type="email" name="email" value="{{ old('email') }}" required class="form-control" placeholder="owner@example.com">
                        </label>
                        <label class="grid gap-2 text-sm font-semibold text-slate-700">
                            Contact number
                            <input name="phone_number" value="{{ old('phone_number') }}" class="form-control" placeholder="+63 9XX XXX XXXX">
                        </label>
                    </div>

                    <label class="grid gap-2 text-sm font-semibold text-slate-700">
                        Business address
                        <input name="business_address" value="{{ old('business_address') }}" class="form-control" placeholder="Street, city, province">
                    </label>

                    <div class="grid gap-5 md:grid-cols-2">
                        <label class="grid gap-2 text-sm font-semibold text-slate-700">
                            Password
                            <input type="password" name="password" required class="form-control" placeholder="Minimum 8 characters">
                        </label>
                        <label class="grid gap-2 text-sm font-semibold text-slate-700">
                            Confirm password
                            <input type="password" name="password_confirmation" required class="form-control" placeholder="Repeat password">
                        </label>
                    </div>

                    <label class="grid gap-2 text-sm font-semibold text-slate-700">
                        Notes for platform admin
                        <textarea name="message" rows="4" class="form-control" placeholder="Tell us about your branches, product categories, or rollout target.">{{ old('message') }}</textarea>
                    </label>

                    <div class="flex flex-col gap-3 border-t border-slate-100 pt-5 sm:flex-row sm:items-center sm:justify-between">
                        <p class="text-xs leading-5 text-slate-500">By submitting, your tenant request will be queued for platform admin review.</p>
                        <button type="submit" class="inline-flex h-11 items-center justify-center gap-2 rounded-xl bg-slate-950 px-5 text-sm font-semibold text-white shadow-sm transition hover:bg-slate-800 focus:outline-none focus:ring-4 focus:ring-slate-300">
                            Submit Registration
                            <x-lucide name="arrow-right" class="h-4 w-4" />
                        </button>
                    </div>
                </form>
            </section>
        </main>
    </div>
</body>
</html>