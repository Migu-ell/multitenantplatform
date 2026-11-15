<?php

declare(strict_types=1);

namespace App\Observers;

use App\Models\Product;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

final class CaptureTenantActivityChanges
{
    private const FIELDS = [
        'stock', 'old_stock', 'new_stock', 'qty_changed', 'action_type', 'price', 'cost',
        'low_stock_threshold', 'is_active', 'tracks_stock', 'status', 'role',
        'total_amount', 'discount_amount', 'vat_amount', 'estimated_cost', 'final_cost',
        'quantity', 'refund_amount', 'manufacturer_status', 'converted_sale_id',
        'created_count', 'skipped_count', 'can_create_products', 'can_manage_pricing', 'is_draft', 'tracks_expiry',
        'received_on', 'expires_on', 'lot_code', 'initial_quantity', 'remaining_quantity', 'parent_delivery_id', 'verified_by', 'clearance_review',
    ];

    public function created(Model $model): void
    {
        $this->capture($model, 'created');
    }

    public function updated(Model $model): void
    {
        $this->capture($model, 'updated');
    }

    public function deleted(Model $model): void
    {
        $this->capture($model, 'deleted');
    }

    private function capture(Model $model, string $operation): void
    {
        $request = request();
        if (! $request->attributes->get('capture_tenant_activity')
            || ! tenancy()->initialized || $model->getConnectionName() !== 'tenant') {
            return;
        }
        $fields = [];
        $attributes = $operation === 'updated' ? $model->getChanges() : $model->getAttributes();
        $trackedFields = $model instanceof Product ? [...self::FIELDS, 'name', 'category_id'] : self::FIELDS;
        foreach ($trackedFields as $key) {
            if (! array_key_exists($key, $attributes)) {
                continue;
            }
            $fields[$key] = [
                'before' => $operation === 'created' ? null : $model->getRawOriginal($key),
                'after' => $operation === 'deleted' ? null : $attributes[$key],
            ];
        }
        $record = [
            'type' => class_basename($model), 'id' => (string) $model->getKey(),
            'operation' => $operation, 'fields' => $fields,
        ];
        $append = static function () use ($request, $record): void {
            $count = $request->attributes->get('tenant_activity_record_count', 0);
            $request->attributes->set('tenant_activity_record_count', $count + 1);
            $records = $request->attributes->get('tenant_activity_records', []);
            if (count($records) < 20) {
                $records[] = $record;
                $request->attributes->set('tenant_activity_records', $records);
            }
        };
        try {
            $connection = DB::connection('tenant');
            if ($connection->transactionLevel() > 0) {
                $connection->afterCommit($append);
            } else {
                $append();
            }
        } catch (Throwable) {
            Log::warning('Tenant activity change could not be captured.', [
                'tenant_id' => (string) tenant('id'), 'type' => class_basename($model),
            ]);
        }
    }
}
