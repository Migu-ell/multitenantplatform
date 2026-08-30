<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

final class BackupRun extends Model
{
    protected $connection = 'central';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = ['id', 'kind', 'state', 'manifest_sha256', 'started_at', 'finished_at'];

    protected $casts = ['started_at' => 'datetime', 'finished_at' => 'datetime'];

    public function artifacts(): HasMany
    {
        return $this->hasMany(BackupArtifact::class);
    }
}
