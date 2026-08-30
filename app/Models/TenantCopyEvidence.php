<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use LogicException;

final class TenantCopyEvidence extends Model
{
    protected $table = 'tenant_cutover_evidences';

    protected $keyType = 'string';

    public $incrementing = false;

    public $timestamps = false;

    protected $connection = 'central';

    protected $guarded = ['*'];

    protected $hidden = ['evidence', 'digest'];

    protected static function booted(): void
    {
        self::updating(fn (): never => throw new LogicException('Cutover evidence cannot be changed.'));
        self::deleting(fn (): never => throw new LogicException('Cutover evidence cannot be deleted.'));
    }

    protected function casts(): array
    {
        return [
            'run_generation' => 'integer',
            'credential_generation' => 'integer',
            'evidence_version' => 'integer',
            'evidence' => 'array',
            'created_at' => 'immutable_datetime',
        ];
    }
}
