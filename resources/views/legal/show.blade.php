@php
    $isTerms = str_contains(strtolower($policy['title']), 'terms');
    $otherUrl = $isTerms ? '/privacy' : '/terms';
    $otherLabel = $isTerms ? 'Privacy Notice' : 'Terms and Conditions';
@endphp

<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $policy['title'] }} | {{ config('app.public_name', 'Multi Tenant Platform') }}</title>
    <link rel="icon" href="{{ url('/icons/magjp.svg') }}" type="image/svg+xml">
    <meta name="description" content="{{ $policy['title'] }} for Multi Tenant Platform. {{ $policy['isDraft'] ? 'Review this draft and its publication status.' : 'Read the current policy.' }}">
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body class="legal-page bg-slate-50 text-slate-950 antialiased">
    <a class="legal-skip" href="#policy-content">Skip to policy</a>

    <header class="legal-header">
        <div class="legal-header-inner">
            <a href="{{ $returnPath }}" class="legal-brand" aria-label="Multi Tenant Platform home">
                <span class="legal-brand-mark"><x-lucide name="store" class="h-5 w-5" /></span>
                <span class="legal-brand-name">{{ config('app.public_name', 'Multi Tenant Platform') }}</span>
            </a>
            <x-policy-links class="legal-header-links" link-class="legal-header-link" />
        </div>
    </header>

    <main id="policy-content" tabindex="-1" class="legal-container">
        <div class="legal-topline">
            <a class="legal-back" href="{{ $returnPath }}"><x-lucide name="arrow-right" class="inline-block h-4 w-4 rotate-180 align-[-0.15em]" /> {{ $returnPath === '/login' ? 'Return to login' : ($returnPath === '/admin/dashboard' || $returnPath === '/dashboard' ? 'Return to dashboard' : 'Return home') }}</a>
        </div>

        <div class="legal-intro">
            <div>
                <h1>{{ $policy['title'] }}</h1>
                <p class="legal-intro-description">For the Multi Tenant Platform evaluation.</p>
            </div>
            @if ($policy['isDraft'])
                <span class="legal-draft-pill">Draft</span>
            @endif
        </div>

        <dl class="legal-meta">
            <div><dt>Version</dt><dd>{{ $policy['version'] }}</dd></div>
            <div><dt>Effective date</dt><dd>{{ $policy['effectiveDate'] }}</dd></div>
            <div><dt>Last updated</dt><dd>{{ $policy['lastUpdated'] }}</dd></div>
        </dl>

        @if ($policy['isDraft'])
            <div class="legal-draft-notice" role="note">
                <x-lucide name="circle-help" class="h-5 w-5 shrink-0" />
                <div>
                    <p class="font-semibold">This policy is a draft.</p>
                    <p>Some operating details are still being confirmed. Review the full text before relying on it for evaluation access.</p>
                </div>
            </div>
        @endif

        <div class="legal-layout">
            <aside class="legal-toc" aria-label="On this page">
                <p class="legal-toc-title">On this page</p>
                <nav aria-label="Policy sections">
                    @foreach ($policy['contents'] as $section)
                        <a href="#{{ $section['id'] }}">{{ $section['title'] }}</a>
                    @endforeach
                </nav>
            </aside>

            <div class="legal-reading-column">
                <details class="legal-mobile-toc">
                    <summary>On this page</summary>
                    <nav aria-label="Policy sections">
                        @foreach ($policy['contents'] as $section)
                            <a href="#{{ $section['id'] }}">{{ $section['title'] }}</a>
                        @endforeach
                    </nav>
                </details>

                <article class="legal-prose" aria-label="{{ $policy['title'] }}">
                    {!! $policy['html'] !!}
                </article>

                <div class="legal-afterword">
                    <p>Looking for the {{ $otherLabel }}?</p>
                    <a href="{{ $otherUrl }}">Read {{ $otherLabel }} <x-lucide name="arrow-right" class="inline-block h-4 w-4 align-[-0.15em]" /></a>
                </div>
            </div>
        </div>
    </main>

    <footer class="legal-footer">
        <div class="legal-footer-inner">
            <span>© {{ date('Y') }} {{ config('app.public_name', 'Multi Tenant Platform') }}</span>
            <x-policy-links link-class="legal-footer-link" />
        </div>
    </footer>
</body>
</html>
