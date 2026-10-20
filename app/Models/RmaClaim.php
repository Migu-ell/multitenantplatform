<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Schema;

class RmaClaim extends TenantModel
{
    protected $fillable = [
        'sale_item_id', 'created_by', 'resolved_by', 'quantity', 'reason', 'status',
        'claimant_name', 'claimant_contact', 'serial_number', 'intake_notes',
        'warranty_verification_notes', 'warranty_verified_at', 'submission_uuid', 'submission_payload_hash',
        'refund_amount', 'replacement_product_id', 'replacement_name', 'resolution_notes', 'resolved_at',
        'released_at', 'released_by',
        'manufacturer_status', 'manufacturer_name', 'manufacturer_reference',
        'manufacturer_notes', 'manufacturer_sent_at', 'manufacturer_decided_at',
    ];

    protected $attributes = ['manufacturer_status' => 'not_sent'];

    protected $hidden = ['submission_payload_hash'];

    private ?string $originDatabase = null;

    private bool $appendingIntakeNote = false;

    protected static function booted(): void
    {
        $remember = static function (RmaClaim $claim): void {
            $claim->originDatabase = $claim->getConnection()->getDatabaseName();
        };
        static::retrieved($remember);
        static::created($remember);
        static::updating(static function (RmaClaim $claim): void {
            $resolutionFields = ['status', 'resolved_by', 'resolved_at', 'refund_amount', 'replacement_product_id', 'replacement_name', 'resolution_notes'];
            $releaseFields = ['released_at', 'released_by'];
            $releaseDirty = array_intersect(array_keys($claim->getDirty()), $releaseFields);
            $resolvingReplacement = $claim->getOriginal('status') === 'pending'
                && $claim->status === 'replaced';
            if ($releaseDirty !== [] && (
                ! $resolvingReplacement
                || $claim->getOriginal('released_at') !== null
                || count($releaseDirty) !== 2
                || $claim->released_at === null
                || $claim->released_by === null
            )) {
                throw new \LogicException('A replacement can be released only once.');
            }
            $allowed = $claim->getOriginal('status') === 'pending'
                ? [...$resolutionFields, ...($resolvingReplacement ? $releaseFields : []), ...($claim->appendingIntakeNote ? ['intake_notes'] : []), 'updated_at']
                : [];
            if (array_diff(array_keys($claim->getDirty()), $allowed) !== []) {
                throw new \LogicException('Resolved claims and claim intake details cannot be edited.');
            }
        });
        static::deleting(fn () => throw new \LogicException('Warranty claim records cannot be deleted.'));
    }

    public function belongsToCurrentTenant(): bool
    {
        return tenancy()->initialized && $this->originDatabase !== null
            && $this->originDatabase === $this->getConnection()->getDatabaseName();
    }

    public static function intakeReady(): bool
    {
        return tenancy()->initialized && Schema::connection('tenant')->hasColumn('rma_claims', 'submission_uuid');
    }

    public static function releaseReady(): bool
    {
        return self::intakeReady()
            && Schema::connection('tenant')->hasColumn('rma_claims', 'released_at')
            && Schema::connection('tenant')->hasColumn('rma_claims', 'released_by');
    }

    public function appendIntakeNote(string $combinedNotes): void
    {
        if ($this->status !== 'pending'
            || ($this->intake_notes !== null && $this->intake_notes !== ''
                && ! str_starts_with($combinedNotes, $this->intake_notes."\n"))) {
            throw new \LogicException('Pending claim notes can only be appended.');
        }
        $this->appendingIntakeNote = true;
        try {
            $this->update(['intake_notes' => $combinedNotes]);
        } finally {
            $this->appendingIntakeNote = false;
        }
    }

    protected function casts(): array
    {
        return [
            'quantity' => 'integer', 'resolved_at' => 'datetime',
            'warranty_verified_at' => 'datetime', 'released_at' => 'datetime',
            'manufacturer_sent_at' => 'datetime', 'manufacturer_decided_at' => 'datetime',
        ];
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(SaleItem::class, 'sale_item_id');
    }

    public function resolver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'resolved_by');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function releaser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'released_by');
    }
}
