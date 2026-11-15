<?php

namespace App\Actions\Sales;

use App\Actions\Inventory\DeliveryLedger;
use App\Models\Product;
use App\Models\RmaClaim;
use App\Models\SaleItem;
use App\Models\StockLog;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

final class ProcessRmaClaimAction
{
    private const RETIRED_INTAKE_FIELDS = [
        'claimant_name', 'claimant_contact', 'serial_number',
        'intake_notes', 'warranty_verification_notes',
    ];

    public function create(array $data, User $actor): RmaClaim
    {
        Gate::forUser($actor)->authorize('create', RmaClaim::class);

        if (! in_array($data['warranty_verified'] ?? null, [true, 1, '1'], true)) {
            throw ValidationException::withMessages(['warranty_verified' => 'Confirm that the shop checked the purchase and supplier warranty before filing this claim.']);
        }

        if (! RmaClaim::intakeReady()) {
            $this->rejectRetiredIntake($data);

            return $this->createLegacy($data, $actor);
        }

        $submissionUuid = Str::lower(trim((string) ($data['submission_uuid'] ?? '')));
        if (! Str::isUuid($submissionUuid)) {
            throw ValidationException::withMessages(['submission_uuid' => 'A valid claim submission ID is required.']);
        }
        $existing = RmaClaim::where('submission_uuid', $submissionUuid)->first();
        if ($existing === null) {
            $this->rejectRetiredIntake($data);
        }

        $quantity = (int) ($data['quantity'] ?? 0);
        // Keep the original key order and null slots so already saved submissions
        // retain their hashes. Retired values are read only to verify an old retry.
        $intake = [
            'sale_item_id' => (int) ($data['sale_item_id'] ?? 0),
            'quantity' => $quantity,
            'reason' => trim((string) ($data['reason'] ?? '')),
            'claimant_name' => self::optionalText($data['claimant_name'] ?? null),
            'claimant_contact' => self::optionalText($data['claimant_contact'] ?? null),
            'serial_number' => self::optionalText($data['serial_number'] ?? null),
            'intake_notes' => self::optionalText($data['intake_notes'] ?? null),
            'warranty_verification_notes' => self::optionalText($data['warranty_verification_notes'] ?? null),
        ];
        if ($intake['reason'] === '') {
            throw ValidationException::withMessages(['reason' => 'Describe the reported issue.']);
        }
        $payloadHash = hash('sha256', json_encode(
            ['actor_id' => (int) $actor->id, ...$intake],
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
        ));

        if ($existing !== null) {
            return $this->replaySubmission($existing, $actor, $payloadHash);
        }

        try {
            return DB::connection('tenant')->transaction(function () use ($intake, $actor, $submissionUuid, $payloadHash): RmaClaim {
                $item = SaleItem::with('sale')->whereKey($intake['sale_item_id'])->lockForUpdate()->firstOrFail();
                if ($existing = RmaClaim::where('submission_uuid', $submissionUuid)->first()) {
                    return $this->replaySubmission($existing, $actor, $payloadHash);
                }
                $quantity = $intake['quantity'];
                $claimed = RmaClaim::where('sale_item_id', $item->id)->where('status', '!=', 'rejected')->sum('quantity');
                if ($quantity < 1 || $quantity > (int) $item->quantity - (int) $claimed) {
                    throw ValidationException::withMessages(['quantity' => 'The quantity exceeds the units still available for a warranty claim.']);
                }

                return RmaClaim::create([
                    'sale_item_id' => $item->id, 'created_by' => $actor->id,
                    'quantity' => $quantity, 'reason' => $intake['reason'], 'status' => 'pending',
                    'warranty_verified_at' => now(),
                    'submission_uuid' => $submissionUuid, 'submission_payload_hash' => $payloadHash,
                ]);
            }, 3);
        } catch (UniqueConstraintViolationException $exception) {
            if ($existing = RmaClaim::where('submission_uuid', $submissionUuid)->first()) {
                return $this->replaySubmission($existing, $actor, $payloadHash);
            }

            throw $exception;
        }
    }

    public function resolve(RmaClaim $claim, array $data, User $actor): RmaClaim
    {
        Gate::forUser($actor)->authorize('update', $claim);

        return DB::connection('tenant')->transaction(function () use ($claim, $data, $actor): RmaClaim {
            $item = SaleItem::with('sale')->whereKey($claim->sale_item_id)->lockForUpdate()->firstOrFail();
            $locked = RmaClaim::whereKey($claim->id)->lockForUpdate()->firstOrFail();
            if ($locked->status !== 'pending') {
                throw ValidationException::withMessages(['decision' => 'This claim is already resolved. No second refund or replacement was recorded.']);
            }
            $decision = $data['decision'];
            if (! in_array($decision, ['rejected', 'refunded', 'replaced'], true)) {
                throw ValidationException::withMessages(['decision' => 'Choose reject, refund or replacement.']);
            }
            $changes = ['status' => $decision, 'resolved_by' => $actor->id, 'resolved_at' => now(), 'resolution_notes' => trim($data['resolution_notes'])];
            if ($decision === 'refunded') {
                $refund = self::cents($data['refund_amount'] ?? '0');
                if ($refund <= 0 || $refund > $this->maximumRefundCents($item, $locked->quantity)) {
                    throw ValidationException::withMessages(['refund_amount' => 'The refund must be within the amount paid for these units after discount.']);
                }
                $changes['refund_amount'] = self::money($refund);
            }
            if ($decision === 'replaced') {
                $source = $data['replacement_source'] ?? (isset($data['replacement_product_id']) ? 'shop_stock' : null);
                if (! in_array($source, ['shop_stock', 'manufacturer'], true)) {
                    throw ValidationException::withMessages(['replacement_source' => 'Choose where the handed-over replacement came from.']);
                }
                if ($source === 'shop_stock') {
                    $replacement = Product::whereKey($data['replacement_product_id'] ?? null)->lockForUpdate()->first();
                    if ($replacement === null || ! $replacement->is_active || $replacement->is_draft || ! $replacement->tracks_stock || $replacement->stock < $locked->quantity) {
                        throw ValidationException::withMessages(['replacement_product_id' => 'Choose an active stocked product with enough units for the replacement.']);
                    }
                    $oldStock = (int) $replacement->stock;
                    app(DeliveryLedger::class)->ensureOpening($replacement);
                    $replacement->update(['stock' => $oldStock - $locked->quantity]);
                    $log = StockLog::create([
                        'product_id' => $replacement->id, 'action_by' => $actor->id,
                        'old_stock' => $oldStock, 'new_stock' => $replacement->stock, 'qty_changed' => -$locked->quantity,
                        'action_type' => 'warranty_replacement', 'note' => 'RMA #'.$locked->id.' for receipt #'.$item->sale_id,
                    ]);
                    app(DeliveryLedger::class)->consume($replacement, $log, $data['delivery_allocations'] ?? null, now(), true);
                    $changes += ['replacement_product_id' => $replacement->id, 'replacement_name' => $replacement->name];
                } else {
                    if (isset($data['replacement_product_id'])) {
                        throw ValidationException::withMessages(['replacement_product_id' => 'A manufacturer replacement must not use shop stock.']);
                    }
                    $changes += ['replacement_product_id' => null, 'replacement_name' => 'Provided by manufacturer'];
                }
                if (RmaClaim::releaseReady()) {
                    $changes += ['released_at' => now(), 'released_by' => $actor->id];
                }
            }
            $locked->update($changes);

            return $locked->fresh();
        });
    }

    public function appendPendingNote(RmaClaim $claim, string $note, User $actor): RmaClaim
    {
        Gate::forUser($actor)->authorize('update', $claim);
        if (! RmaClaim::intakeReady()) {
            throw new ConflictHttpException('Claim notes are unavailable until the shop schema is updated.');
        }
        $note = trim($note);
        if ($note === '' || mb_strlen($note) > 500) {
            throw ValidationException::withMessages(['note' => 'Enter a note of up to 500 characters.']);
        }

        return DB::connection('tenant')->transaction(function () use ($claim, $note, $actor): RmaClaim {
            $locked = RmaClaim::whereKey($claim->id)->lockForUpdate()->firstOrFail();
            if ($locked->status !== 'pending') {
                throw ValidationException::withMessages(['note' => 'Only pending claims can receive a follow-up note.']);
            }
            $entry = '['.now()->setTimezone('Asia/Manila')->format('Y-m-d H:i').' · '.$actor->name.'] '.$note;
            $combined = ($locked->intake_notes === null || $locked->intake_notes === '')
                ? $entry : $locked->intake_notes."\n".$entry;
            if (mb_strlen($combined) > 20000) {
                throw ValidationException::withMessages(['note' => 'This claim has reached its note limit.']);
            }
            $locked->appendIntakeNote($combined);

            return $locked->fresh();
        });
    }

    private function replaySubmission(RmaClaim $existing, User $actor, string $payloadHash): RmaClaim
    {
        if ((int) $existing->created_by !== (int) $actor->id
            || ! hash_equals((string) $existing->submission_payload_hash, $payloadHash)) {
            throw new ConflictHttpException('This claim submission ID was already used for different details.');
        }

        return $existing;
    }

    private function rejectRetiredIntake(array $data): void
    {
        Validator::make($data, array_fill_keys(self::RETIRED_INTAKE_FIELDS, ['prohibited', 'nullable', 'string']), [
            'prohibited' => 'This field is no longer used for new claims. Reload the form and put relevant details in Issue and notes.',
        ])->validate();
    }

    private function createLegacy(array $data, User $actor): RmaClaim
    {
        return DB::connection('tenant')->transaction(function () use ($data, $actor): RmaClaim {
            $item = SaleItem::with('sale')->whereKey($data['sale_item_id'])->lockForUpdate()->firstOrFail();
            $quantity = (int) $data['quantity'];
            $claimed = RmaClaim::where('sale_item_id', $item->id)->where('status', '!=', 'rejected')->sum('quantity');
            if ($quantity < 1 || $quantity > (int) $item->quantity - (int) $claimed) {
                throw ValidationException::withMessages(['quantity' => 'The quantity exceeds the units still available for a warranty claim.']);
            }

            return RmaClaim::create([
                'sale_item_id' => $item->id, 'created_by' => $actor->id,
                'quantity' => $quantity, 'reason' => trim($data['reason']), 'status' => 'pending',
            ]);
        });
    }

    private static function optionalText(mixed $value): ?string
    {
        $text = trim((string) ($value ?? ''));

        return $text === '' ? null : $text;
    }

    public function maximumRefundCents(SaleItem $item, int $quantity): int
    {
        $sale = $item->sale;
        $subtotal = self::cents($sale->subtotal);
        if ($subtotal <= 0 || $item->quantity < 1) {
            return 0;
        }
        $recordedDiscount = (string) $sale->discount_amount;
        $discount = str_starts_with($recordedDiscount, '-')
            ? -self::cents(substr($recordedDiscount, 1))
            : self::cents($recordedDiscount);
        $goods = max(0, $subtotal - $discount);
        $labor = self::cents($sale->labor_amount);
        $vat = self::cents($sale->vat_amount);
        $taxBase = $goods + $labor;
        $goodsVat = $taxBase > 0 ? intdiv($vat * $goods, $taxBase) : 0;
        $goodsPaid = min($goods + $goodsVat, max(0, self::cents($sale->total_amount) - $labor - ($vat - $goodsVat)));
        $linePaid = intdiv(self::cents($item->line_total) * $goodsPaid, $subtotal);

        return intdiv($linePaid * $quantity, (int) $item->quantity);
    }

    public static function cents(string|int|float $value): int
    {
        $text = (string) $value;
        if (! preg_match('/\A(0|[1-9][0-9]{0,7})(?:\.([0-9]{1,2}))?\z/', $text, $parts)) {
            throw ValidationException::withMessages(['refund_amount' => 'Enter a non-negative amount with at most two decimal places.']);
        }

        return (int) $parts[1] * 100 + (int) str_pad($parts[2] ?? '', 2, '0');
    }

    public static function money(int $cents): string
    {
        return sprintf('%d.%02d', intdiv($cents, 100), $cents % 100);
    }
}
