@php
    $title = $title ?? null;
    $header = $header ?? null;
    $hideHeader = (bool) ($hideHeader ?? false);
    $sidebarFooterProfile = (bool) ($sidebarFooterProfile ?? false);
    $fixedViewport = (bool) ($fixedViewport ?? false);
    $requestedMode = $mode ?? 'standard';
    $mode = in_array($requestedMode, ['standard', 'focus'], true)
        ? $requestedMode
        : 'standard';
    $tenantName = function_exists('tenancy') && tenancy()->initialized
        ? (string) tenant('shop_name')
        : null;
    $pageTitle = trim(strip_tags((string) $title));
    $documentTitle = $pageTitle !== ''
        ? $pageTitle.' · MAGJP'
        : 'MAGJP'.($tenantName ? ' · '.$tenantName : '');
@endphp

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <meta name="theme-color" content="#047857">
    <meta name="magjp-pwa" content="tenant">
    <meta name="magjp-central-landing-url" content="{{ route('landing') }}">
    <link rel="manifest" href="{{ url('/manifest.webmanifest') }}">
    <link rel="icon" href="{{ url('/icons/magjp.svg') }}" type="image/svg+xml">
    <title>{{ $documentTitle }}</title>
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body class="app-document bg-canvas text-ink antialiased">
    <x-app-shell
        :central="false"
        :hide-header="$hideHeader"
        :show-footer-profile="$sidebarFooterProfile"
        :header="$header"
        :mode="$mode"
    >
        {{ $slot }}
    </x-app-shell>
</body>
</html>
