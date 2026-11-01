<?php

return [
    'history' => [
        // Exposes retained result pages only; historical upload/confirmation routes are retired.
        'enabled' => (bool) env('HISTORICAL_IMPORTS_ENABLED', false),
        'max_file_bytes' => 10 * 1024 * 1024,
        'max_rows' => 10_000,
        'max_records' => 5_000,
        'max_columns' => 32,
        'max_cell_characters' => 4_096,
        'max_line_bytes' => 65_536,
        'batch_ttl_hours' => 24,
        'queue_threshold_records' => 200,
        'source_retention_hours' => 24,
        'xlsx' => [
            'max_zip_entries' => 1_024,
            'max_uncompressed_bytes' => 8 * 1024 * 1024,
            'max_compression_ratio' => 100,
            'max_worksheets' => 32,
            'max_loaded_cells' => 16_000,
        ],
    ],
    'inventory' => [
        'max_file_bytes' => (int) env('INVENTORY_IMPORT_MAX_FILE_BYTES', 10 * 1024 * 1024),
        'max_rows' => (int) env('INVENTORY_IMPORT_MAX_ROWS', 5_000),
        'max_columns' => 32,
        'max_cell_characters' => 4_096,
        'max_line_bytes' => 64 * 1024,
        'batch_ttl_hours' => (int) env('INVENTORY_IMPORT_BATCH_TTL_HOURS', 24),
        'validation_lease_seconds' => (int) env('INVENTORY_IMPORT_VALIDATION_LEASE_SECONDS', 120),
        'dispatch_lease_seconds' => (int) env('INVENTORY_IMPORT_DISPATCH_LEASE_SECONDS', 600),
        'source_retention_hours' => (int) env('INVENTORY_IMPORT_SOURCE_RETENTION_HOURS', 24),
        'staged_retention_hours' => (int) env('INVENTORY_IMPORT_STAGED_RETENTION_HOURS', 24),
        'report_retention_days' => (int) env('INVENTORY_IMPORT_REPORT_RETENTION_DAYS', 30),
        'lock_timeout_seconds' => (int) env('INVENTORY_IMPORT_LOCK_TIMEOUT_SECONDS', 10),
        'queue' => [
            'connection' => env('INVENTORY_IMPORT_QUEUE_CONNECTION', 'redis'),
            'queue' => env('INVENTORY_IMPORT_QUEUE', 'tenant'),
            'threshold_rows' => (int) env('INVENTORY_IMPORT_QUEUE_THRESHOLD_ROWS', 500),
        ],
        'text_encoding' => 'UTF-8',
        'decimal_separator' => '.',
        'xlsx' => [
            'max_zip_entries' => 1_024,
            'max_uncompressed_bytes' => (int) env('INVENTORY_IMPORT_XLSX_MAX_UNCOMPRESSED_BYTES', 64 * 1024 * 1024),
            'max_compression_ratio' => 100,
            'max_worksheets' => 32,
        ],
    ],
];
