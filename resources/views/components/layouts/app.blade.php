@props([
    'title' => null,
    'hideHeader' => false,
    'sidebarFooterProfile' => false,
    'fixedViewport' => false,
    'mode' => 'standard',
])

@include('layouts.app', [
    'title' => $title,
    'slot' => $slot,
    'hideHeader' => $hideHeader,
    'sidebarFooterProfile' => $sidebarFooterProfile,
    'fixedViewport' => $fixedViewport,
    'mode' => $mode,
])
