<?php

return [
    // Deliberately disabled on every deployment until one exact QA shop is named.
    'enabled' => (bool) env('HOSTED_CESSNET_QA_IMPORT_ENABLED', false),
    'tenant_id' => env('HOSTED_CESSNET_QA_TENANT_ID', ''),
    'domain' => env('HOSTED_CESSNET_QA_DOMAIN', ''),
    'snapshot_sha256' => env('HOSTED_CESSNET_QA_SNAPSHOT_SHA256', ''),
];
