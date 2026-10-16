@php($centralUrl = rtrim(config('app.url'), '/'))

<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>Review terms | {{ config('app.public_name', 'Multi Tenant Platform') }}</title>
    @vite(['resources/css/app.css', 'resources/js/app.js'])
    @if ($tenantContext)
        <meta name="theme-color" content="#047857">
        <meta name="magjp-pwa" content="tenant">
        <meta name="magjp-offline-owner-key" content="{{ $offlineDeviceOwnerKey }}">
        <meta name="magjp-central-landing-url" content="{{ route('landing') }}">
        <link rel="manifest" href="{{ url('/manifest.webmanifest') }}">
        <link rel="icon" href="{{ url('/icons/magjp.svg') }}" type="image/svg+xml">
    @endif
</head>
<body class="legal-gate-page antialiased">
    <main class="legal-gate-main">
        <div class="legal-gate-card" role="dialog" aria-modal="true" aria-labelledby="legal-gate-title" aria-describedby="legal-gate-description"
             x-data="{ trapActive: true }" x-trap.noreturn="trapActive"
             x-init="new MutationObserver(() => { const cleanup = document.getElementById('offline-logout-cleanup-blocked'); if (cleanup) { trapActive = false; $nextTick(() => cleanup.querySelector('button')?.focus()) } }).observe(document.body, { childList: true })">
            <div class="legal-gate-brand">
                <span class="legal-brand-mark"><x-lucide name="store" class="h-5 w-5" /></span>
                <span>{{ config('app.public_name', 'Multi Tenant Platform') }}</span>
            </div>

            <h1 id="legal-gate-title">Review the terms before continuing</h1>
            <p id="legal-gate-description" class="legal-gate-lead">Read the Terms and Conditions and Privacy Policy below before entering your shop workspace.</p>

            <p id="policy-scroll-help" class="legal-gate-scroll-help">Scroll within this panel to read both policies.</p>
            <div class="legal-gate-reader" tabindex="0" role="region" aria-label="Terms and Privacy Policy" aria-describedby="policy-scroll-help">
                <section aria-labelledby="inline-terms-title">
                    <h2 id="inline-terms-title" class="legal-gate-document-title">Terms and Conditions</h2>
                    <p class="legal-gate-document-meta">Version {{ $terms['version'] }} · Effective {{ $terms['effectiveDate'] }}</p>
                    <div class="legal-prose">{!! str_replace('id="', 'id="terms-', $terms['html']) !!}</div>
                </section>
                <section aria-labelledby="inline-privacy-title" class="legal-gate-privacy-section">
                    <h2 id="inline-privacy-title" class="legal-gate-document-title">Privacy Policy</h2>
                    <p class="legal-gate-document-meta">Version {{ $privacy['version'] }} · Effective {{ $privacy['effectiveDate'] }}</p>
                    <div class="legal-prose">{!! str_replace('id="', 'id="privacy-', $privacy['html']) !!}</div>
                </section>
            </div>

            @if ($errors->any())
                <div class="legal-gate-errors" role="alert" id="legal-gate-errors">
                    <p class="font-semibold">Please review the following before continuing:</p>
                    <ul>
                        @foreach ($errors->all() as $error)
                            <li>{{ $error }}</li>
                        @endforeach
                    </ul>
                </div>
            @endif

            <form method="POST" action="{{ route($acceptStoreRoute) }}" class="legal-gate-form">
                @csrf
                <input type="hidden" name="terms_version" value="{{ $terms['version'] }}">
                <label class="legal-gate-agreement" for="terms-accepted">
                    <input id="terms-accepted" type="checkbox" name="terms_accepted" value="1" required autofocus aria-describedby="legal-gate-privacy-note{{ $errors->any() ? ' legal-gate-errors' : '' }}" {{ old('terms_accepted') ? 'checked' : '' }}>
                    <span>I agree to the Terms and Conditions.</span>
                </label>
                <p id="legal-gate-privacy-note" class="legal-gate-privacy-note">The Privacy Notice is provided for your information. Agreeing to the terms does not constitute consent to take part in research.</p>
                <button type="submit" class="legal-gate-submit">Agree and continue</button>
            </form>

            <form method="POST" action="{{ route($logoutRoute) }}" class="legal-gate-signout" @if ($tenantContext) data-offline-logout @endif>
                @csrf
                <button type="submit">Sign out instead</button>
            </form>
        </div>
    </main>
</body>
</html>
