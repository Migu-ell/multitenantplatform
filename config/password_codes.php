<?php

return [
    'store' => env('PASSWORD_CODE_CACHE_STORE', 'redis'),
    'ttl_minutes' => 10,
    'max_attempts' => 5,
    'resend_seconds' => 60,
    'forgot_resend_seconds' => 600,
    'hourly_limit' => 10,
    'lock_seconds' => 120,
    'lock_wait_seconds' => 3,
];
