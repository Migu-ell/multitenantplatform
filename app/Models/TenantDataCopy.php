<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TenantDataCopy extends Model
{
    protected $connection = 'central';

    protected $fillable = [
        'tenant_id',
        'run_uuid',
        'target_database',
        'schema_version',
        'status',
        'attempt',
        'current_table',
        'last_source_id',
        'progress',
        'source_counts',
        'target_counts',
        'source_checksums',
        'target_checksums',
        'started_at',
        'verified_at',
        'completed_at',
        'failed_at',
        'error',
    ];

    protected function casts(): array
    {
        return [
            'attempt' => 'integer',
            'last_source_id' => 'integer',
            'progress' => 'array',
            'source_counts' => 'array',
            'target_counts' => 'array',
            'source_checksums' => 'array',
            'target_checksums' => 'array',
            'started_at' => 'datetime',
            'verified_at' => 'datetime',
            'completed_at' => 'datetime',
            'failed_at' => 'datetime',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }
}
