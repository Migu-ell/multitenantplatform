<?php

namespace App\Actions\Sales;

use App\Models\Product;
use App\Models\RmaClaim;
use App\Models\SaleItem;
use App\Models\StockLog;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

final class ProcessRmaClaimAction
{
    public function create(array $data, User $actor): RmaClaim
    {
        Gate::forUser($actor)->authorize('create', RmaClaim::class);

        if (! in_array($data['warranty_verified'] ?? null, [true, 1, '1'], true)) {
            throw ValidationException::withMessages(['warranty_verified' => 'Confirm that the shop checked the purchase and supplier warranty before filing this claim.']);
        }

        if (! RmaClaim::intakeReady()) {
            return $this->createLegacy($data, $actor);
        }

        $verificationNotes = trim((string) ($data['warranty_verification_notes'] ?? ''));
        if ($verificationNotes === '') {
            throw ValidationException::withMessages(['warranty_verification_notes' => 'Describe the purchase and supplier warranty check.']);
        }
        $submissionUuid = Str::lower(trim((string) ($data['submission_uuid'] ?? '')));
        if (! Str::isUuid($submissionUuid)) {
            throw ValidationException::withMessages(['submission_uuid' => 'A valid claim submission ID is required.']);
        }
        $quantity = (int) ($data['quantity'] ?? 0);
        $serial = self::optionalText($data['serial_number'] ?? null);
        if ($serial !== null && $quantity !== 1) {
            throw ValidationException::withMessages(['quantity' => 'A serial number can be filed for one unit only.']);
        }
        $intake = [
            'sale_item_id' => (int) ($data['sale_item_id'] ?? 0),
            'quantity' => $quantity,
            'reason' => trim((string) ($data['reason'] ?? '')),
            'claimant_name' => self::optionalText($data['claimant_name'] ?? null),
            'claimant_contact' => self::optionalText($data['claimant_contact'] ?? null),
            'serial_number' => $serial,
            'intake_notes' => self::optionalText($data['intake_notes'] ?? null),
            'warranty_verification_notes' => $verificationNotes,
        ];
        if ($intake['reason'] === '') {
            throw ValidationException::withMessages(['reason' => 'Describe the reported issue.']);
        }
        $payloadHash = hash('sha256', json_encode(
            ['actor_id' => (int) $actor->id, ...$intake],
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
        ));

        if ($existing = RmaClaim::where('submission_uuid', $submissionUuid)->first()) {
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
                    'claimant_name' => $intake['claimant_name'], 'claimant_contact' => $intake['claimant_contact'],
                    'serial_number' => $intake['serial_number'], 'intake_notes' => $intake['intake_notes'],
                    'warranty_verification_notes' => $intake['warranty_verification_notes'], 'warranty_verified_at' => now(),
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
                $replacement = Product::whereKey($data['replacement_product_id'] ?? null)->lockForUpdate()->first();
                if ($replacement === null || ! $replacement->is_active || ! $replacement->tracks_stock || $replacement->stock < $locked->quantity) {
                    throw ValidationException::withMessages(['replacement_product_id' => 'Choose an active stocked product with enough units for the replacement.']);
                }
                $oldStock = (int) $replacement->stock;
                $replacement->update(['stock' => $oldStock - $locked->quantity]);
                StockLog::create([
                    'product_id' => $replacement->id, 'action_by' => $actor->id,
                    'old_stock' => $oldStock, 'new_stock' => $replacement->stock, 'qty_changed' => -$locked->quantity,
                    'action_type' => 'warranty_replacement', 'note' => 'RMA #'.$locked->id.' for receipt #'.$item->sale_id,
                ]);
                $changes += ['replacement_product_id' => $replacement->id, 'replacement_name' => $replacement->name];
            }
            $locked->update($changes);

            return $locked->fresh();
        });
    }

    public function recordManufacturerReview(RmaClaim $claim, array $data, User $actor): RmaClaim
    {
        Gate::forUser($actor)->authorize('update', $claim);

        return DB::connection('tenant')->transaction(function () use ($claim, $data): RmaClaim {
            $locked = RmaClaim::whereKey($claim->id)->lockForUpdate()->firstOrFail();
            $next = $data['manufacturer_status'];
            $allowed = match ($locked->manufacturer_status) {
                'not_sent' => ['awaiting_review'],
                'awaiting_review' => ['approved', 'rejected'],
                default => [],
            };
            if (! in_array($next, $allowed, true)) {
                throw ValidationException::withMessages([
                    'manufacturer_status' => 'This manufacturer review has already moved past that step.',
                ]);
            }

            $name = trim($data['manufacturer_name'] ?? '');
            if ($name === '') {
                throw ValidationException::withMessages(['manufacturer_name' => 'Enter the manufacturer or supplier name.']);
            }

            $changes = [
                'manufacturer_status' => $next,
                'manufacturer_name' => $name,
                'manufacturer_reference' => trim($data['manufacturer_reference'] ?? '') ?: null,
                'manufacturer_notes' => trim($data['manufacturer_notes'] ?? '') ?: null,
            ];
            if ($next === 'awaiting_review') {
                $changes['manufacturer_sent_at'] = now();
            } else {
                $changes['manufacturer_decided_at'] = now();
            }
            $locked->update($changes);

            return $locked->fresh();
        });
    }

    public function release(RmaClaim $claim, User $actor): RmaClaim
    {
        Gate::forUser($actor)->authorize('update', $claim);
        if (! RmaClaim::releaseReady()) {
            throw new ConflictHttpException('Replacement handover is unavailable until the shop schema is updated.');
        }

        return DB::connection('tenant')->transaction(function () use ($claim, $actor): RmaClaim {
            $locked = RmaClaim::whereKey($claim->id)->lockForUpdate()->firstOrFail();
            if ($locked->status !== 'replaced') {
                throw ValidationException::withMessages(['release' => 'Only a replacement can be released to the customer.']);
            }
            if ($locked->released_at === null) {
                $locked->update(['released_at' => now(), 'released_by' => $actor->id]);
            }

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
