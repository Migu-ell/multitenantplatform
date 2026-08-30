<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

final class TenantSchemaDeployment extends Model
{
    protected $primaryKey = 'tenant_id';

    protected $keyType = 'string';

    public $incrementing = false;

    protected $connection = 'central';

    protected $guarded = ['*'];

    protected function casts(): array
    {
        return [
            'run_generation' => 'integer',
            'verified_at' => 'immutable_datetime',
        ];
    }
}
