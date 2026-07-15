<?php

namespace App\Models;

use DomainException;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Stancl\Tenancy\Contracts\TenantWithDatabase;
use Stancl\Tenancy\Database\Concerns\HasDatabase;
use Stancl\Tenancy\Database\Concerns\HasDomains;
use Stancl\Tenancy\Database\Models\Tenant as BaseTenant;

class Tenant extends BaseTenant implements TenantWithDatabase
{
    use HasDatabase, HasDomains;

    protected $connection = 'central';

    protected $fillable = [
        'id',
        'shop_name',
        'owner_name',
        'email',
        'phone_number',
        'status',
        'business_address',
        'username',
        'requested_status',
        'provisioning_error',
        'provisioning_failed_at',
        'provisioned_at',
    ];

    protected $casts = [
        'data' => 'array',
        'provisioned_at' => 'datetime',
        'provisioning_failed_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::updating(function (Tenant $tenant): void {
            if ($tenant->isDirty('status') && $tenant->status === 'active' && ! $tenant->isReadyForActivation()) {
                throw new DomainException('Tenant provisioning or verified data copy must complete before activation.');
            }
        });
    }

    public static function getCustomColumns(): array
    {
        return [
            'id',
            'shop_name',
            'owner_name',
            'email',
            'phone_number',
            'status',
            'business_address',
            'username',
            'requested_status',
            'provisioning_error',
            'provisioning_failed_at',
            'provisioned_at',
        ];
    }

    public function dataCopy(): HasOne
    {
        return $this->hasOne(TenantDataCopy::class);
    }

    public function isReadyForActivation(): bool
    {
        if ($this->provisioned_at !== null) {
            return true;
        }

        $copy = $this->dataCopy()->first();

        return $copy !== null
            && $copy->status === 'completed'
            && $copy->verified_at !== null
            && $copy->completed_at !== null
            && $copy->source_counts === $copy->target_counts
            && $copy->source_checksums === $copy->target_checksums
            && hash_equals($this->database()->getName(), (string) $copy->target_database);
    }

    public function activate(): void
    {
        if (! $this->isReadyForActivation()) {
            throw new DomainException('Tenant provisioning or verified data copy must complete before activation.');
        }

        $this->forceFill(['status' => 'active'])->save();
    }
}
