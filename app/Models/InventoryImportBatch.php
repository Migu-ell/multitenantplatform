<?php

namespace App\Models;

use App\Enums\InventoryImportBatchStatus;
use App\Enums\InventoryImportDuplicateStrategy;
use App\Exceptions\Imports\InventoryImportWorkflowException;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class InventoryImportBatch extends TenantModel
{
    use HasUuids;

    protected $attributes = [
        'status' => 'uploaded',
        'duplicate_strategy' => 'fail',
        'total_rows' => 0,
        'valid_rows' => 0,
        'invalid_rows' => 0,
        'created_rows' => 0,
        'updated_rows' => 0,
        'skipped_rows' => 0,
        'existing_sku_count' => 0,
        'new_row_count' => 0,
        'version' => 0,
    ];

    protected $fillable = [
        'actor_id',
        'adapter',
        'adapter_version',
        'source_sha256',
        'idempotency_fingerprint',
        'source_disk',
        'source_path',
        'original_filename',
        'sheet_name',
        'delimiter',
        'mapping',
        'duplicate_strategy',
        'expires_at',
    ];

    protected $hidden = [
        'source_sha256',
        'idempotency_fingerprint',
        'source_disk',
        'source_path',
        'staged_sha256',
        'staged_disk',
        'staged_path',
        'original_filename',
        'confirmation_token',
        'dispatch_token',
        'report_disk',
        'report_path',
    ];

    protected function casts(): array
    {
        return [
            'status' => InventoryImportBatchStatus::class,
            'duplicate_strategy' => InventoryImportDuplicateStrategy::class,
            'mapping' => 'array',
            'inspection_metadata' => 'array',
            'report_metadata' => 'array',
            'total_rows' => 'integer',
            'valid_rows' => 'integer',
            'invalid_rows' => 'integer',
            'created_rows' => 'integer',
            'updated_rows' => 'integer',
            'skipped_rows' => 'integer',
            'existing_sku_count' => 'integer',
            'new_row_count' => 'integer',
            'version' => 'integer',
            'attempt_version' => 'integer',
            'dispatch_attempts' => 'integer',
            'expires_at' => 'immutable_datetime',
            'validated_at' => 'immutable_datetime',
            'queued_at' => 'immutable_datetime',
            'queue_dispatched_at' => 'immutable_datetime',
            'dispatch_last_attempt_at' => 'immutable_datetime',
            'dispatch_lease_expires_at' => 'immutable_datetime',
            'worker_acknowledged_at' => 'immutable_datetime',
            'validation_lease_expires_at' => 'immutable_datetime',
            'confirmed_at' => 'immutable_datetime',
            'import_started_at' => 'immutable_datetime',
            'completed_at' => 'immutable_datetime',
            'failed_at' => 'immutable_datetime',
        ];
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }

    public function confirmer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'confirmer_id');
    }

    public function stockLogs(): HasMany
    {
        return $this->hasMany(StockLog::class, 'inventory_import_batch_id');
    }

    /** @param array<string, mixed> $attributes */
    public function transitionTo(InventoryImportBatchStatus $next, array $attributes = []): void
    {
        $current = $this->status instanceof InventoryImportBatchStatus
            ? $this->status
            : InventoryImportBatchStatus::from((string) $this->status);

        $allowed = match ($current) {
            InventoryImportBatchStatus::Uploaded => [
                InventoryImportBatchStatus::Validating,
                InventoryImportBatchStatus::Failed,
                InventoryImportBatchStatus::Expired,
            ],
            InventoryImportBatchStatus::Validating => [
                InventoryImportBatchStatus::Ready,
                InventoryImportBatchStatus::Failed,
                InventoryImportBatchStatus::Expired,
            ],
            InventoryImportBatchStatus::Ready => [
                InventoryImportBatchStatus::Importing,
                InventoryImportBatchStatus::Failed,
                InventoryImportBatchStatus::Expired,
            ],
            InventoryImportBatchStatus::Importing => [
                InventoryImportBatchStatus::Completed,
                InventoryImportBatchStatus::Failed,
            ],
            InventoryImportBatchStatus::Completed,
            InventoryImportBatchStatus::Failed,
            InventoryImportBatchStatus::Expired => [],
        };

        if (! in_array($next, $allowed, true)) {
            throw InventoryImportWorkflowException::for('invalid_state');
        }

        $this->forceFill(['status' => $next, ...$attributes])->save();
    }

    public function isTerminal(): bool
    {
        return in_array($this->status, [
            InventoryImportBatchStatus::Completed,
            InventoryImportBatchStatus::Failed,
            InventoryImportBatchStatus::Expired,
        ], true);
    }
}
