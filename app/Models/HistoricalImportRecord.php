<?php

namespace App\Models;

class HistoricalImportRecord extends TenantModel
{
    protected $fillable = [
        'batch_id', 'kind', 'source_system', 'source_id',
        'payload_sha256', 'target_id', 'metadata',
    ];

    protected $hidden = ['payload_sha256', 'metadata'];

    protected function casts(): array
    {
        return ['metadata' => 'array'];
    }
}
