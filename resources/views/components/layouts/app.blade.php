@props([
    'title' => null,
    'hideHeader' => false,
    'sidebarFooterProfile' => false,
    'fixedViewport' => false,
    'mode' => 'standard',
])

@include('layouts.app', [
    'title' => $title,
    'header' => $header ?? null,
    'hideHeader' => $hideHeader,
    'sidebarFooterProfile' => $sidebarFooterProfile,
    // Kept as a public compatibility prop. The shell deliberately uses document scrolling.
    'fixedViewport' => $fixedViewport,
    'mode' => $mode,
    'slot' => $slot,
])
