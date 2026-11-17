<?php

namespace App\Models;

use App\Actions\Tenancy\AssessTenantRuntimeReadiness;
use App\Enums\SubscriptionTier;
use App\Tenancy\CanonicalTenantDatabaseConfig;
use DomainException;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Stancl\Tenancy\Contracts\TenantWithDatabase;
use Stancl\Tenancy\Database\Concerns\HasDatabase;
use Stancl\Tenancy\Database\Concerns\HasDomains;
use Stancl\Tenancy\Database\Models\Tenant as BaseTenant;
use Stancl\Tenancy\DatabaseConfig;

class Tenant extends BaseTenant implements TenantWithDatabase
{
    use HasDatabase, HasDomains;
    use SoftDeletes;

    protected $connection = 'central';

    protected $attributes = ['subscription_tier' => 'starter'];

    protected $fillable = [
        'id',
        'shop_name',
        'owner_name',
        'email',
        'phone_number',
        'status',
        'business_address',
        'username',
        'subscription_tier',
        'requested_status',
        'provisioning_error',
        'provisioning_failed_at',
        'provisioned_at',
    ];

    protected $casts = [
        'data' => 'array',
        'subscription_tier' => SubscriptionTier::class,
        'provisioned_at' => 'datetime',
        'provisioning_failed_at' => 'datetime',
    ];

    protected $hidden = [
        'data',
        'administrator_email_change',
        'administrator_email_changes',
        'administrator_email_confirmation',
        'tenancy_db_connection',
        'tenancy_db_name',
        'tenancy_db_host',
        'tenancy_db_port',
        'tenancy_db_username',
        'tenancy_db_password',
        'tenancy_db_socket',
        'tenancy_db_charset',
        'tenancy_db_collation',
        'tenancy_db_url',
    ];

    public function allowsRepairs(): bool
    {
        return in_array($this->effectiveSubscriptionTier(), [SubscriptionTier::Plus, SubscriptionTier::Pro], true);
    }

    public function allowsAnalytics(): bool
    {
        return $this->effectiveSubscriptionTier() === SubscriptionTier::Pro;
    }

    public function effectiveSubscriptionTier(): SubscriptionTier
    {
        return $this->subscription_tier ?? SubscriptionTier::Starter;
    }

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
            'subscription_tier',
            'requested_status',
            'current_provisioning_attempt_id',
            'provisioning_error',
            'provisioning_failed_at',
            'provisioned_at',
            'deleted_at',
        ];
    }

    public function database(): DatabaseConfig
    {
        return app(CanonicalTenantDatabaseConfig::class, ['tenant' => $this]);
    }

    public function dataCopy(): HasOne
    {
        return $this->hasOne(TenantDataCopy::class);
    }

    public function storageGrants(): HasMany
    {
        return $this->hasMany(TenantStorageGrant::class);
    }

    public function extraStorageGigabytes(): int
    {
        return (int) $this->storageGrants()->sum('delta_gigabytes');
    }

    public function provisioningAttempts(): HasMany
    {
        return $this->hasMany(TenantProvisioningAttempt::class);
    }

    public function currentProvisioningAttempt(): BelongsTo
    {
        return $this->belongsTo(TenantProvisioningAttempt::class, 'current_provisioning_attempt_id');
    }

    public function runtimeDatabaseCredential(): HasOne
    {
        return $this->hasOne(TenantDatabaseCredential::class);
    }

    public function schemaDeployment(): HasOne
    {
        return $this->hasOne(TenantSchemaDeployment::class);
    }

    public function isReadyForActivation(): bool
    {
        return app(AssessTenantRuntimeReadiness::class)->canActivate($this);
    }

    public function activate(): void
    {
        if (! $this->isReadyForActivation()) {
            throw new DomainException('Tenant provisioning or verified data copy must complete before activation.');
        }

        $this->forceFill(['status' => 'active'])->save();
    }
}
