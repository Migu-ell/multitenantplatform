<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class BackupArtifact extends Model
{
    protected $connection = 'central';

    protected $fillable = ['backup_run_id', 'kind', 'repository_snapshot_id', 'path', 'size_bytes', 'sha256'];

    public function backupRun(): BelongsTo
    {
        return $this->belongsTo(BackupRun::class);
    }
}
