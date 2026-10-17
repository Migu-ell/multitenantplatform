<?php

namespace App\Models;

use App\Models\Concerns\ImmutableLedger;
use App\Models\Concerns\InvalidatesForecasts;
use App\Support\Sales\OrderReference;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;

class Sale extends TenantModel
{
    use ImmutableLedger, InvalidatesForecasts;

    protected $fillable = [
        'cashier_id', 'customer_id', 'quotation_id', 'purchaser_name',
        'subtotal', 'discount_amount', 'labor_amount', 'vat_amount', 'total_amount',
        'amount_paid', 'change_amount', 'payment_method',
        'client_operation_id', 'client_payload_hash', 'occurred_at',
    ];

    protected $hidden = [
        'client_payload_hash',
    ];

    protected function casts(): array
    {
        return ['occurred_at' => 'immutable_datetime'];
    }

    public function setOccurredAtAttribute(CarbonInterface|string|null $value): void
    {
        $this->attributes['occurred_at'] = $value instanceof CarbonInterface
            ? $value->utc()->format('Y-m-d H:i:s.v')
            : $value;
    }

    public function saleTime(): ?CarbonImmutable
    {
        $time = $this->occurred_at ?? $this->created_at;

        return $time === null ? null : CarbonImmutable::instance($time);
    }

    public function getOrderReferenceAttribute(): string
    {
        return OrderReference::format((string) $this->getKey(), $this->saleTime());
    }

    public function scopeOccurredFrom(Builder $query, CarbonInterface $start): Builder
    {
        $occurredAt = $query->getModel()->qualifyColumn('occurred_at');
        $createdAt = $query->getModel()->qualifyColumn('created_at');

        return $query->where(static function (Builder $query) use ($occurredAt, $createdAt, $start): void {
            $query->where($occurredAt, '>=', $start)
                ->orWhere(static function (Builder $query) use ($occurredAt, $createdAt, $start): void {
                    $query->whereNull($occurredAt)->where($createdAt, '>=', $start);
                });
        });
    }

    public function scopeOccurredBetween(Builder $query, CarbonInterface $start, CarbonInterface $end): Builder
    {
        $occurredAt = $query->getModel()->qualifyColumn('occurred_at');
        $createdAt = $query->getModel()->qualifyColumn('created_at');

        return $query->where(static function (Builder $query) use ($occurredAt, $createdAt, $start, $end): void {
            $query->where($occurredAt, '>=', $start)
                ->where($occurredAt, '<', $end)
                ->orWhere(static function (Builder $query) use ($occurredAt, $createdAt, $start, $end): void {
                    $query->whereNull($occurredAt)
                        ->where($createdAt, '>=', $start)
                        ->where($createdAt, '<', $end);
                });
        });
    }

    public function scopeLatestOccurrence(Builder $query): Builder
    {
        $model = $query->getModel();

        return $query
            ->orderByRaw('COALESCE('.$model->qualifyColumn('occurred_at').', '.$model->qualifyColumn('created_at').') DESC')
            ->orderBy($model->qualifyColumn('id'), 'desc');
    }

    public function cashier()
    {
        return $this->belongsTo(User::class, 'cashier_id');
    }

    public function customer()
    {
        return $this->belongsTo(Customer::class);
    }

    public function items()
    {
        return $this->hasMany(SaleItem::class);
    }

    public function quotation()
    {
        return $this->belongsTo(Quotation::class);
    }

    public function historicalSale()
    {
        return $this->belongsTo(HistoricalSale::class);
    }
}
