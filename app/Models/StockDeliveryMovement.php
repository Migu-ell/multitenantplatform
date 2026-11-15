<?php

namespace App\Models;

use App\Models\Concerns\ImmutableLedger;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class StockDeliveryMovement extends TenantModel
{
    use ImmutableLedger;

    protected $fillable = ['stock_delivery_id', 'stock_log_id', 'quantity'];

    protected function casts(): array
    {
        return ['quantity' => 'integer'];
    }

    public function stockLog(): BelongsTo
    {
        return $this->belongsTo(StockLog::class);
    }
}
