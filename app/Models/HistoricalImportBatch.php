<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;

class HistoricalImportBatch extends TenantModel
{
    use HasUuids;

    protected $attributes = [
        'status' => 'uploaded', 'include_inventory' => false, 'version' => 0,
        'source_rows' => 0, 'record_count' => 0, 'created_count' => 0, 'skipped_count' => 0,
    ];

    protected $fillable = [
        'actor_id', 'kind', 'format', 'source_system', 'timezone', 'status',
        'include_inventory', 'source_sha256', 'source_path', 'original_filename',
        'expires_at',
    ];

    protected $hidden = ['source_sha256', 'source_path', 'staged_sha256', 'staged_path', 'confirmation_token', 'dispatch_token'];

    protected function casts(): array
    {
        return [
            'include_inventory' => 'boolean', 'mapping' => 'array', 'preview' => 'array',
            'expires_at' => 'immutable_datetime', 'confirmed_at' => 'immutable_datetime',
            'completed_at' => 'immutable_datetime', 'dispatch_lease_expires_at' => 'immutable_datetime',
        ];
    }
}
