<?php

return [
    'start' => env('DEMO_SALES_START', '2026-04-01'),
    'end' => env('DEMO_SALES_END', now()->toDateString()),
    'recent_start' => env('DEMO_RECENT_START', now()->subDays(29)->toDateString()),
    'recent_end' => env('DEMO_RECENT_END', now()->toDateString()),
    'print_text_daily_min' => (int) env('DEMO_PRINT_TEXT_DAILY_MIN', 20),
    'print_text_daily_max' => (int) env('DEMO_PRINT_TEXT_DAILY_MAX', 40),
    'print_text_low_min' => (int) env('DEMO_PRINT_TEXT_LOW_MIN', 8),
    'print_text_low_max' => (int) env('DEMO_PRINT_TEXT_LOW_MAX', 12),
    'print_text_low_days' => (int) env('DEMO_PRINT_TEXT_LOW_DAYS', 2),
    'recent_xerox_units' => (int) env('DEMO_RECENT_XEROX_UNITS', 1000),
    'recent_hardware_units' => (int) env('DEMO_RECENT_HARDWARE_UNITS', 60),
    'hardware_boost_start' => env('DEMO_HARDWARE_BOOST_START', '2026-01-01'),
    'hardware_boost_end' => env('DEMO_HARDWARE_BOOST_END', '2026-05-01'),
    'hardware_boost_units' => (int) env('DEMO_HARDWARE_BOOST_UNITS', 100),
];
