<?php

namespace App\Models;

use App\Enums\ProvisioningAttemptState;
use App\Enums\ProvisioningErrorCode;
use App\Enums\ProvisioningStage;
use App\Enums\ProvisioningWorkflow;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;
use InvalidArgumentException;
use LogicException;

class TenantProvisioningAttempt extends Model
{
    use HasUuids;

    protected $connection = 'central';

    protected $attributes = [
        'run_generation' => 1,
        'execution_count' => 0,
        'workflow' => 'provisioning',
        'state' => 'pending',
        'stage' => 'pending',
    ];

    protected $guarded = ['*'];

    protected $hidden = [
        'admin_password_hash',
    ];

    protected static function booted(): void
    {
        static::updating(function (self $attempt): void {
            foreach (['id', 'tenant_id', 'attempt_number', 'workflow'] as $immutableAttribute) {
                if ($attempt->isDirty($immutableAttribute)) {
                    throw new LogicException("Provisioning attempt {$immutableAttribute} cannot be changed.");
                }
            }

            if ($attempt->isDirty('desired_status')
                && in_array(
                    $attempt->getRawOriginal('state'),
                    [ProvisioningAttemptState::Succeeded->value, ProvisioningAttemptState::Failed->value],
                    true,
                )
            ) {
                $isFailedAttemptRepair = $attempt->getRawOriginal('state') === ProvisioningAttemptState::Failed->value
                    && $attempt->state === ProvisioningAttemptState::Pending
                    && (int) $attempt->run_generation === (int) $attempt->getRawOriginal('run_generation') + 1;

                if (! $isFailedAttemptRepair) {
                    throw new LogicException('Completed provisioning attempt intent cannot be changed.');
                }
            }
        });
    }

    protected function casts(): array
    {
        return [
            'attempt_number' => 'integer',
            'run_generation' => 'integer',
            'execution_count' => 'integer',
            'workflow' => ProvisioningWorkflow::class,
            'state' => ProvisioningAttemptState::class,
            'stage' => ProvisioningStage::class,
            'error_code' => ProvisioningErrorCode::class,
            'admin_password_hash' => 'encrypted',
            'claimed_at' => 'datetime',
            'database_created_at' => 'datetime',
            'migrated_at' => 'datetime',
            'runtime_granted_at' => 'datetime',
            'admin_created_at' => 'datetime',
            'data_copied_at' => 'datetime',
            'verified_at' => 'datetime',
            'completed_at' => 'datetime',
            'failed_at' => 'datetime',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public static function startForTenant(
        Tenant $tenant,
        int $attemptNumber,
        string $desiredStatus,
        string $adminPasswordHash,
        ProvisioningWorkflow $workflow = ProvisioningWorkflow::Provisioning,
        ?string $attemptId = null,
    ): self {
        if ($attemptNumber < 1) {
            throw new InvalidArgumentException('Provisioning attempt number must be positive.');
        }

        if (! in_array($desiredStatus, ['active', 'inactive'], true)) {
            throw new InvalidArgumentException('Provisioning desired status is invalid.');
        }

        if ((password_get_info($adminPasswordHash)['algoName'] ?? 'unknown') === 'unknown') {
            throw new InvalidArgumentException('Provisioning administrator password must be a recognized password hash.');
        }

        if ($attemptId !== null && ! Str::isUuid($attemptId)) {
            throw new InvalidArgumentException('Provisioning attempt identifier must be a UUID.');
        }

        $attempt = new self;
        $attempt->forceFill([
            ...($attemptId === null ? [] : ['id' => $attemptId]),
            'tenant_id' => $tenant->getTenantKey(),
            'attempt_number' => $attemptNumber,
            'workflow' => $workflow,
            'desired_status' => $desiredStatus,
            'admin_password_hash' => $adminPasswordHash,
        ])->save();

        return $attempt;
    }
}
