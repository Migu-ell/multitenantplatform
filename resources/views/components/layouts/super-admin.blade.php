@props([
    'title' => null,
    'hideHeader' => false,
    'sidebarFooterProfile' => true,
    'fixedViewport' => false,
])

@include('layouts.super-admin', [
    'title' => $title,
    'header' => $header ?? null,
    'hideHeader' => $hideHeader,
    'sidebarFooterProfile' => $sidebarFooterProfile,
    // Kept as a public compatibility prop. The shell deliberately uses document scrolling.
    'fixedViewport' => $fixedViewport,
    'slot' => $slot,
])
