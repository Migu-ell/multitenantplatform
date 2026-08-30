<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

class TenantDataCopy extends Model
{
    protected $connection = 'central';

    protected $guarded = ['*'];

    protected static function booted(): void
    {
        static::updating(function (self $copy): void {
            foreach ([
                'tenant_id',
                'run_uuid',
                'provisioning_attempt_id',
                'target_database',
                'schema_version',
                'source_admin_user_id',
            ] as $attribute) {
                if ($copy->isDirty($attribute)) {
                    throw new LogicException("Tenant copy {$attribute} cannot be changed.");
                }
            }

            if ($copy->getRawOriginal('cutover_evidence_id') !== null
                && $copy->isDirty('cutover_evidence_id')
            ) {
                $previous = TenantCopyEvidence::query()
                    ->find($copy->getRawOriginal('cutover_evidence_id'));
                $next = TenantCopyEvidence::query()->find($copy->cutover_evidence_id);

                if ($copy->status === 'completed'
                    || ! $previous instanceof TenantCopyEvidence
                    || ! $next instanceof TenantCopyEvidence
                    || (int) $next->run_generation !== (int) $copy->run_generation
                    || (int) $next->run_generation <= (int) $previous->run_generation
                ) {
                    throw new LogicException('Tenant copy evidence can only advance with its run generation.');
                }
            }

            foreach (['source_counts', 'source_checksums'] as $baselineAttribute) {
                if ($copy->getRawOriginal($baselineAttribute) !== null
                    && $copy->isDirty($baselineAttribute)
                ) {
                    throw new LogicException("Tenant copy {$baselineAttribute} baseline cannot be changed.");
                }
            }

            if ($copy->isDirty('run_generation')
                && (int) $copy->run_generation !== (int) $copy->getRawOriginal('run_generation') + 1
            ) {
                throw new LogicException('Tenant copy run generation must advance by one.');
            }

            if ($copy->getRawOriginal('status') === 'completed'
                && $copy->isDirty('status')
            ) {
                throw new LogicException('Completed tenant copy cannot be reopened.');
            }
        });
    }

    protected function casts(): array
    {
        return [
            'attempt' => 'integer',
            'run_generation' => 'integer',
            'source_admin_user_id' => 'integer',
            'verified_credential_generation' => 'integer',
            'target_reset_required' => 'boolean',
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

    public function provisioningAttempt(): BelongsTo
    {
        return $this->belongsTo(TenantProvisioningAttempt::class, 'provisioning_attempt_id');
    }

    public function cutoverEvidence(): BelongsTo
    {
        return $this->belongsTo(TenantCopyEvidence::class, 'cutover_evidence_id');
    }
}
