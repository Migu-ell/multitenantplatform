<?php

namespace App\Models;

class HistoricalSale extends TenantModel
{
    protected function casts(): array
    {
        return ['financials' => 'array'];
    }
}
