@props([
    'title' => null,
    'hideHeader' => true,
    'sidebarFooterProfile' => true,
    'fixedViewport' => false,
])

@include('layouts.super-admin', [
    'title' => $title,
    'slot' => $slot,
    'hideHeader' => $hideHeader,
    'sidebarFooterProfile' => $sidebarFooterProfile,
    'fixedViewport' => $fixedViewport,
])
