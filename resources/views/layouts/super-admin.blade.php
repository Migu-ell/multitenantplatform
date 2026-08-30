@php
    $title = $title ?? null;
    $header = $header ?? null;
    $hideHeader = (bool) ($hideHeader ?? false);
    $sidebarFooterProfile = (bool) ($sidebarFooterProfile ?? true);
    $fixedViewport = (bool) ($fixedViewport ?? false);
    $pageTitle = trim(strip_tags((string) $title));
    $documentTitle = $pageTitle !== ''
        ? $pageTitle.' · MAGJP'
        : 'MAGJP · Platform administration';
@endphp

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>{{ $documentTitle }}</title>
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body class="app-document bg-canvas text-ink antialiased">
    <x-app-shell
        :central="true"
        :hide-header="$hideHeader"
        :show-footer-profile="$sidebarFooterProfile"
        :header="$header"
    >
        {{ $slot }}
    </x-app-shell>
</body>
</html>
